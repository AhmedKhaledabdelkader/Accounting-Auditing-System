<?php

namespace Tests\Support;

use App\Models\ClassificationRun;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * ApiContractTest's part for what the tester's report asked of the API (2026-12-03): who is signed in (FE-18), a client's
 * requests and files (BK-12), the light status a page polls (BK-24), another trial balance for a report (BK-14). Every
 * endpoint's valid request and every documented error, against public/docs/openapi.yaml. Kernel only (a saved office).
 */
trait FrontendApiContract
{
    /** B3: the office's users, the invite, the permission table, the log and a file's team. */
    public function test_users_roles_teams_and_the_access_log(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->officeClient();
        $none = (string) Str::uuid();
        $auditor = \App\Models\Role::where('sign_level', 'prepared')->sole();
        $new = \App\Models\User::create(['office_id' => $user->office_id, 'name' => 'علي', 'username' => 'ali', 'password' => 'secret123',
            'requested_role_id' => $auditor->id, 'status' => \App\Models\User::PENDING]);

        $op = 'GET /api/v1/office/users';
        $this->assertSame(1, $this->expect($op, 200, 'GET', '/api/v1/office/users')['counts']['pending']);
        $this->expect($op, 422, 'GET', '/api/v1/office/users?status=gone');
        $op = 'PATCH /api/v1/office/users/{id}';
        $this->expect($op, 422, 'PATCH', "/api/v1/office/users/{$new->id}", ['status' => 'active']);
        $this->expect($op, 404, 'PATCH', '/api/v1/office/users/999999', ['status' => 'active']);
        $this->expect($op, 200, 'PATCH', "/api/v1/office/users/{$new->id}", ['status' => 'active', 'role_id' => $auditor->id]);
        $this->expect('GET /api/v1/office/invite', 200, 'GET', '/api/v1/office/invite');
        $roles = $this->expect('GET /api/v1/office/roles', 200, 'GET', '/api/v1/office/roles');
        $this->assertFalse($roles['can_edit']);

        $op = 'PUT /api/v1/office/roles/{id}';
        \App\Models\Office::whereKey($user->office_id)->update(['is_platform' => true]);
        $user->unsetRelation('office');
        $this->expect($op, 404, 'PUT', '/api/v1/office/roles/999999', ['permissions' => []]);
        $this->expect($op, 422, 'PUT', "/api/v1/office/roles/{$auditor->id}", ['permissions' => ['no.such']]);
        $this->expect($op, 200, 'PUT', "/api/v1/office/roles/{$auditor->id}", ['permissions' => ['reports.view'], 'sign_level' => 'prepared']);

        $op = 'GET /api/v1/clients/{id}/team';
        $this->assertFalse($this->expect($op, 200, 'GET', "/api/v1/clients/{$company->id}/team")['enforced']);
        $this->expect($op, 404, 'GET', "/api/v1/clients/{$none}/team");
        $op = 'PUT /api/v1/clients/{id}/team';
        $this->expect($op, 422, 'PUT', "/api/v1/clients/{$company->id}/team", ['members' => [['user_id' => $new->id, 'team_role' => 'partner']]]);
        $this->expect($op, 404, 'PUT', "/api/v1/clients/{$none}/team", ['members' => []]);
        $team = $this->expect($op, 200, 'PUT', "/api/v1/clients/{$company->id}/team", ['members' => [['user_id' => $new->id, 'team_role' => 'preparer'],
            ['user_id' => $user->id, 'team_role' => 'partner']]]);
        $this->assertTrue($team['enforced']);

        $op = 'GET /api/v1/office/access-log';
        $this->assertSame(['team_changed', 'role_changed', 'user_changed'], array_column($this->expect($op, 200, 'GET', '/api/v1/office/access-log')['data'], 'action'));
        $this->expect($op, 422, 'GET', '/api/v1/office/access-log?subject=other');
        $this->expect('GET /api/v1/clients', 200, 'GET', '/api/v1/clients?mine=1');
    }

    public function test_me_and_a_clients_requests(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company, $requests] = $this->officeClient();
        config(['portal.ai_review' => 'off']);
        $none = (string) Str::uuid();
        $base = "/api/v1/clients/{$company->id}/requests";

        $me = $this->expect('GET /api/v1/me', 200, 'GET', '/api/v1/me');
        $this->assertSame($user->id, $me['id']);

        $this->expect('GET /api/v1/clients/{id}/requests', 200, 'GET', "{$base}?year=2025");
        $this->expect('GET /api/v1/clients/{id}/requests', 404, 'GET', "/api/v1/clients/{$none}/requests");
        $this->expect('GET /api/v1/clients/{id}/requests', 422, 'GET', "{$base}?year=1990");

        $this->expect('POST /api/v1/clients/{id}/requests/checklist', 200, 'POST', "{$base}/checklist", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/requests/checklist', 404, 'POST', "/api/v1/clients/{$none}/requests/checklist", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/requests/checklist', 422, 'POST', "{$base}/checklist", []);

        $made = $this->expect('POST /api/v1/clients/{id}/requests', 201, 'POST', $base, ['year' => 2025, 'section' => 'طلبات أخرى', 'title' => 'عقد إيجار', 'format' => 'pdf']);
        $this->expect('POST /api/v1/clients/{id}/requests', 404, 'POST', "/api/v1/clients/{$none}/requests", ['year' => 2025, 'section' => 'x', 'title' => 'y']);
        $this->expect('POST /api/v1/clients/{id}/requests', 422, 'POST', $base, ['year' => 2025]);

        $pdf = fn () => UploadedFile::fake()->createWithContent('عقد.pdf', "%PDF-1.4\nlease");
        $up = $this->expect('POST /api/v1/clients/{id}/requests/{request}/files', 201, 'POST', "{$base}/{$made['id']}/files", null, ['files' => [$pdf()]]);
        $this->expect('POST /api/v1/clients/{id}/requests/{request}/files', 404, 'POST', "{$base}/999999/files", null, ['files' => [$pdf()]]);
        $this->expect('POST /api/v1/clients/{id}/requests/{request}/files', 422, 'POST', "{$base}/{$made['id']}/files", null,
            ['files' => [UploadedFile::fake()->createWithContent('عقد.pdf', 'not a pdf')]]);
        $file = $up['request']['files'][0]['id'];

        $this->expect('PUT /api/v1/clients/{id}/requests/{request}', 200, 'PUT', "{$base}/{$made['id']}", ['status' => 'accepted']);
        $this->expect('PUT /api/v1/clients/{id}/requests/{request}', 404, 'PUT', "{$base}/999999", ['status' => 'accepted']);
        $this->expect('PUT /api/v1/clients/{id}/requests/{request}', 422, 'PUT', "{$base}/{$made['id']}", ['status' => 'returned']);

        $r = $this->send('GET', "/api/v1/clients/{$company->id}/files/{$file}/download");
        $this->assertSame(200, $r['status']);
        \Tests\Support\OpenApiContract::$checked['GET /api/v1/clients/{id}/files/{file}/download']['200'] = true;
        $this->expect('GET /api/v1/clients/{id}/files/{file}/download', 404, 'GET', "/api/v1/clients/{$company->id}/files/999999/download");
        $this->expect('DELETE /api/v1/clients/{id}/files/{file}', 200, 'DELETE', "/api/v1/clients/{$company->id}/files/{$file}");
        $this->expect('DELETE /api/v1/clients/{id}/files/{file}', 404, 'DELETE', "/api/v1/clients/{$company->id}/files/{$file}");

        $this->expect('DELETE /api/v1/clients/{id}/requests/{request}', 200, 'DELETE', "{$base}/{$made['id']}");
        $this->expect('DELETE /api/v1/clients/{id}/requests/{request}', 404, 'DELETE', "{$base}/{$made['id']}");

        $this->expect('GET /api/v1/clients/{id}/program', 200, 'GET', "/api/v1/clients/{$company->id}/program?year=2025");
        $this->expect('GET /api/v1/clients/{id}/program', 404, 'GET', "/api/v1/clients/{$none}/program");
    }

    public function test_the_light_status_and_another_trial_balance(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs saved runs: kernel only.');
        }
        $run = fn (string $status = 'done', float $cash = 100) => ClassificationRun::forceCreate(['id' => (string) Str::uuid(), 'status' => $status, 'original_name' => 'tb.xlsx', 'progress_total' => 2,
            'result' => $this->runResult([$this->account(2, 'نقدية لدى البنوك', ['closing' => $cash]), $this->account(3, 'رأس المال', ['closing' => -$cash])], ['closing'])]);
        $first = $run();
        $id = $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $first->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])->assertCreated()->json('id');
        $none = (string) Str::uuid();

        $this->expect('GET /api/v1/classify/jobs/{id}/status', 200, 'GET', "/api/v1/classify/jobs/{$first->id}/status");
        $this->expect('GET /api/v1/classify/jobs/{id}/status', 404, 'GET', "/api/v1/classify/jobs/{$none}/status");
        $this->expect('GET /api/v1/financial-reports/{id}/status', 200, 'GET', "/api/v1/financial-reports/{$id}/status");
        $this->expect('GET /api/v1/financial-reports/{id}/status', 404, 'GET', "/api/v1/financial-reports/{$none}/status");

        $url = "/api/v1/financial-reports/{$id}/trial-balance";
        $replaced = $this->expect('PUT /api/v1/financial-reports/{id}/trial-balance', 200, 'PUT', $url, ['classification_run_id' => $run('done', 250)->id]);
        $this->assertNotEmpty($replaced['replaced']['changes']);
        $this->expect('PUT /api/v1/financial-reports/{id}/trial-balance', 404, 'PUT', "/api/v1/financial-reports/{$none}/trial-balance", ['classification_run_id' => $first->id]);
        $this->expect('PUT /api/v1/financial-reports/{id}/trial-balance', 409, 'PUT', $url, ['classification_run_id' => $run('running')->id]);
        $this->expect('PUT /api/v1/financial-reports/{id}/trial-balance', 422, 'PUT', $url, ['classification_run_id' => 'x']);
    }
}
