<?php

namespace Tests\Feature;

use App\Models\ClientFile;
use App\Models\ClientMessage;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The tester's report (2026-12-03): who is signed in (FE-18), and what the office asks a client for over the API (BK-12). */
class RequestsApiTest extends TestCase
{
    use RefreshDatabase;

    private function staff(array $permissions = ['clients.view', 'clients.manage']): array
    {
        Storage::fake('local');
        config(['portal.ai_review' => 'off']);
        $office = Office::create(['name_ar' => 'مكتب ألفا', 'code' => 'alpha']);
        $role = Role::create(['name_ar' => 'محاسب', 'is_admin' => false]);
        $role->syncPermissions($permissions);
        $user = User::create(['office_id' => $office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE, 'locale' => 'ar']);
        $this->actingAs($user);
        $company = Company::forceCreate(['office_id' => $office->id, 'name_ar' => 'شركة النور', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);

        return [$user, $company];
    }

    public function test_me_says_who_is_signed_in_and_what_they_may_do(): void
    {
        [$user] = $this->staff();

        $me = $this->getJson('/api/v1/me')->assertOk()->json();
        $this->assertSame([$user->id, 'sara', 'staff', 'alpha', 'محاسب'], [$me['id'], $me['username'], $me['kind'], $me['office']['code'], $me['role']['name']]);
        $this->assertSame(['clients.view', 'clients.manage'], $me['permissions']);
        $this->assertSame(['clients.view' => true, 'clients.manage' => true], $me['abilities']);
        $this->assertNull($me['company']);

        $this->signOut();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_the_office_asks_reviews_and_files_a_clients_documents_over_the_api(): void
    {
        [$user, $company] = $this->staff();
        $base = "/api/v1/clients/{$company->id}/requests";

        // The checklist for the year, then again: nothing added twice.
        $first = $this->postJson("{$base}/checklist", ['year' => 2025])->assertOk()->json();
        $this->assertGreaterThan(10, $first['added']);
        $this->assertSame(0, $this->postJson("{$base}/checklist", ['year' => 2025])->assertOk()->json('added'));
        $this->assertSame(['2025-01-01', '2025-12-31'], [$first['period']['start'], $first['period']['end']]);
        $this->assertSame(count($first['requests']), $first['progress']['total']);

        // A request of the office's own.
        $made = $this->postJson($base, ['year' => 2025, 'section' => 'طلبات أخرى', 'title' => 'عقد إيجار المستودع', 'format' => 'pdf'])->assertCreated()->json();
        $this->assertSame(['pending', 'عقد إيجار المستودع', []], [$made['status'], $made['title'], $made['files']]);

        // Files: checked by their bytes (a text named .pdf is refused); one taken, downloaded.
        $this->postJson("{$base}/{$made['id']}/files", ['files' => [UploadedFile::fake()->createWithContent('عقد.pdf', 'not a pdf')]])->assertStatus(422)->assertJsonValidationErrors('files.0');
        $up = $this->postJson("{$base}/{$made['id']}/files", ['files' => [UploadedFile::fake()->createWithContent('عقد.pdf', "%PDF-1.4\nlease")]])->assertCreated()->json();
        $this->assertSame([1, 'عقد.pdf', false], [$up['uploaded'], $up['request']['files'][0]['name'], $up['request']['files'][0]['from_client']]);
        $file = $up['request']['files'][0];
        $this->assertStringContainsString(rawurlencode('عقد.pdf'), (string) $this->get($file['download_url'])->assertOk()->headers->get('Content-Disposition'));

        // The review: sending back needs a note, which the client reads in the chat; uploaded is not the office's to set.
        $this->putJson("{$base}/{$made['id']}", ['status' => 'returned'])->assertStatus(422)->assertJsonValidationErrors('note');
        $this->putJson("{$base}/{$made['id']}", ['status' => 'uploaded'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->putJson("{$base}/{$made['id']}", ['status' => 'returned', 'note' => 'العقد غير موقّع'])->assertOk()->assertJsonPath('note', 'العقد غير موقّع');
        $this->assertTrue(ClientMessage::where('document_request_id', $made['id'])->where('body', 'like', '%العقد غير موقّع%')->exists());
        $this->putJson("{$base}/{$made['id']}", ['status' => 'accepted'])->assertOk()->assertJsonPath('status', 'accepted');

        // Another client's request or file is not found; deleting a file, then the request.
        $other = Company::forceCreate(['office_id' => $company->office_id, 'name_ar' => 'شركة الأمل']);
        $this->putJson("/api/v1/clients/{$other->id}/requests/{$made['id']}", ['status' => 'accepted'])->assertNotFound();
        $this->getJson("/api/v1/clients/{$other->id}/files/{$file['id']}/download")->assertNotFound();
        $this->deleteJson("/api/v1/clients/{$company->id}/files/{$file['id']}")->assertOk();
        $this->assertSame(0, ClientFile::count());
        $this->deleteJson("{$base}/{$made['id']}")->assertOk();
        $this->assertNull(DocumentRequest::find($made['id']));

        // The year's list; the audit program under the name the pages call it.
        $this->getJson("{$base}?year=2025")->assertOk()->assertJsonPath('year', 2025)->assertJsonPath('years', [2025]);
        $this->getJson("/api/v1/clients/{$company->id}/program?year=2025")->assertOk();
        $this->getJson('/api/v1/clients/'.\Illuminate\Support\Str::uuid().'/requests')->assertNotFound();
    }

    public function test_a_viewer_reads_the_requests_but_changes_nothing(): void
    {
        [, $company] = $this->staff(['clients.view']);

        $this->getJson("/api/v1/clients/{$company->id}/requests")->assertOk();
        $this->postJson("/api/v1/clients/{$company->id}/requests/checklist", ['year' => 2025])->assertForbidden();
        $this->postJson("/api/v1/clients/{$company->id}/requests", ['year' => 2025, 'section' => 'x', 'title' => 'y'])->assertForbidden();
    }
}
