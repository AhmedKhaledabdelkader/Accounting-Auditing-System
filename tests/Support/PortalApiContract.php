<?php

namespace Tests\Support;

use App\Models\ClassificationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * ApiContractTest's part for what the React front end needed over the API (2026-12-04): the client portal (the overview,
 * a client's workspace, the portal login, compressed files, the chat, files by purpose, deleting a client), the password,
 * the classification tree, «apply to the group», and the sign-up page's roles. Every endpoint's valid request and every
 * documented error, against public/docs/openapi.yaml. Kernel only (a saved office).
 */
trait PortalApiContract
{
    private static function portalKernelOnly(string $operation): bool
    {
        return (bool) preg_match('#^\S+ /api/v1/clients(/\{id\}(/(access|archives|messages|files))?)?$|/account/password$|/taxonomy$|/classification-rules/code-groups|/signup/roles$|/api/v1/engagements$|/api/v1/office/(users|invite|roles|access-log)|/clients/\{id\}/team$#', $operation);
    }

    public function test_the_client_portal(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->officeClient();
        Queue::fake();   // the compressed file is sorted later; only its being kept and queued is the contract
        $none = (string) Str::uuid();
        $base = "/api/v1/clients/{$company->id}";

        $all = $this->expect('GET /api/v1/clients', 200, 'GET', '/api/v1/clients');
        $this->assertSame($company->id, $all['clients'][0]['id']);
        $this->assertSame(2, $all['totals']['open']);

        $this->expect('GET /api/v1/clients/{id}', 200, 'GET', "{$base}?year=2025");
        $this->expect('GET /api/v1/clients/{id}', 404, 'GET', "/api/v1/clients/{$none}");
        $this->expect('GET /api/v1/clients/{id}', 422, 'GET', "{$base}?year=1990");

        $made = $this->expect('PUT /api/v1/clients/{id}/access', 201, 'PUT', "{$base}/access", ['username' => 'noor', 'password' => 'Portal2025x']);
        $this->assertSame(['noor', true], [$made['login']['username'], $made['login']['active']]);
        $this->expect('PUT /api/v1/clients/{id}/access', 200, 'PUT', "{$base}/access", ['active' => false]);
        $this->expect('PUT /api/v1/clients/{id}/access', 404, 'PUT', "/api/v1/clients/{$none}/access", ['active' => true]);
        $this->expect('PUT /api/v1/clients/{id}/access', 422, 'PUT', "{$base}/access", ['password' => 'short']);

        $this->expect('GET /api/v1/clients/{id}/archives', 200, 'GET', "{$base}/archives");
        $this->expect('GET /api/v1/clients/{id}/archives', 404, 'GET', "/api/v1/clients/{$none}/archives");
        $queued = $this->expect('POST /api/v1/clients/{id}/archives', 202, 'POST', "{$base}/archives", null, ['archive' => $this->portalZip()], ['year' => '2025']);
        $this->assertSame('queued', $queued['archive']['status']);
        $this->expect('POST /api/v1/clients/{id}/archives', 404, 'POST', "/api/v1/clients/{$none}/archives", null, ['archive' => $this->portalZip()], ['year' => '2025']);
        $this->expect('POST /api/v1/clients/{id}/archives', 422, 'POST', "{$base}/archives", null, ['archive' => $this->portalZip()], ['year' => '2019']);

        $sent = $this->expect('POST /api/v1/clients/{id}/messages', 201, 'POST', "{$base}/messages", ['body' => 'أرسلوا كشف البنك من فضلكم']);
        $this->expect('POST /api/v1/clients/{id}/messages', 404, 'POST', "/api/v1/clients/{$none}/messages", ['body' => 'x']);
        $this->expect('POST /api/v1/clients/{id}/messages', 422, 'POST', "{$base}/messages", ['body' => '']);
        $thread = $this->expect('GET /api/v1/clients/{id}/messages', 200, 'GET', "{$base}/messages?after=0");
        $this->assertContains($sent['id'], array_column($thread['messages'], 'id'));
        $this->expect('GET /api/v1/clients/{id}/messages', 404, 'GET', "/api/v1/clients/{$none}/messages");
        $this->expect('GET /api/v1/clients/{id}/messages', 422, 'GET', "{$base}/messages?after=-1");

        $this->expect('GET /api/v1/clients/{id}/files', 200, 'GET', "{$base}/files?purpose=trial_balance&year=2025");
        $this->expect('GET /api/v1/clients/{id}/files', 404, 'GET', "/api/v1/clients/{$none}/files?purpose=trial_balance");
        $this->expect('GET /api/v1/clients/{id}/files', 422, 'GET', "{$base}/files?purpose=anything");

        $this->expect('DELETE /api/v1/clients/{id}', 422, 'DELETE', $base, ['confirm' => 'شركة أخرى']);
        $this->expect('DELETE /api/v1/clients/{id}', 404, 'DELETE', "/api/v1/clients/{$none}", ['confirm' => 'x']);
        $gone = $this->expect('DELETE /api/v1/clients/{id}', 200, 'DELETE', $base, ['confirm' => $all['clients'][0]['name']]);
        $this->assertArrayHasKey('files', $gone['deleted']);
    }

    public function test_the_password_the_tree_the_code_groups_and_the_signup_roles(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->officeClient();

        $this->expect('PUT /api/v1/account/password', 422, 'PUT', '/api/v1/account/password', ['current_password' => 'wrong', 'password' => 'NewPass2025', 'password_confirmation' => 'NewPass2025']);
        $this->expect('PUT /api/v1/account/password', 200, 'PUT', '/api/v1/account/password', ['current_password' => 'secret123', 'password' => 'NewPass2025', 'password_confirmation' => 'NewPass2025']);

        $tree = $this->expect('GET /api/v1/taxonomy', 200, 'GET', '/api/v1/taxonomy');
        $this->assertNotEmpty($tree);

        $rule = ClassificationRule::orderBy('id')->firstOrFail();
        $other = ClassificationRule::where('id', '!=', $rule->id)->orderBy('id')->firstOrFail();
        $url = '/api/v1/classification-rules/code-groups';
        $mark = $this->expect('POST /api/v1/classification-rules/code-groups', 201, 'POST', $url, ['company_id' => $company->id, 'prefix' => '1201', 'rule_id' => $rule->id]);
        $this->expect('POST /api/v1/classification-rules/code-groups', 200, 'POST', $url, ['company_id' => $company->id, 'prefix' => '1201', 'rule_id' => $rule->id]);
        $this->expect('POST /api/v1/classification-rules/code-groups', 422, 'POST', $url, ['company_id' => $company->id, 'prefix' => '1201', 'rule_id' => $other->id]);
        $this->expect('POST /api/v1/classification-rules/code-groups', 404, 'POST', $url, ['company_id' => (string) Str::uuid(), 'prefix' => '1201', 'rule_id' => $rule->id]);
        $this->expect('DELETE /api/v1/classification-rules/code-groups/{mark}', 200, 'DELETE', "{$url}/{$mark['code_group']['id']}");
        $this->expect('DELETE /api/v1/classification-rules/code-groups/{mark}', 404, 'DELETE', "{$url}/{$mark['code_group']['id']}");

        $this->expect('GET /api/v1/signup/roles', 200, 'GET', '/api/v1/signup/roles');
    }

    public function test_every_files_status_at_once(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->officeClient();

        $one = $this->expect('GET /api/v1/engagements', 200, 'GET', "/api/v1/engagements?files={$company->id}:2025");
        $this->assertSame([[$company->id, 2025]], array_map(fn ($e) => [$e['company_id'], $e['year']], $one['engagements']));
        $this->expect('GET /api/v1/engagements', 200, 'GET', '/api/v1/engagements');
        $this->expect('GET /api/v1/engagements', 422, 'GET', '/api/v1/engagements?files=not-a-file');
    }

    /** A real (tiny) zip with one PDF inside: its bytes must be a zip's (BK-28). */
    private function portalZip(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('كشف حساب البنك.pdf', "%PDF-1.4\nbank");
        $zip->close();

        return UploadedFile::fake()->createWithContent('مستندات.zip', file_get_contents($path));
    }
}
