<?php

namespace Tests\Feature;

use App\Models\ClassificationRule;
use App\Models\Company;
use App\Models\CompanyCodeGroup;
use App\Models\DocumentRequest;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * What the React front end needed over the API (2026-12-04), beyond the shapes ApiContractTest checks: the company's
 * contact and period are kept (they were dropped before), each office sees only its own clients and marks, the sign-up
 * page gets only the roles open for it, a wrong current password is refused in Arabic.
 */
class FrontendApisTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Company} */
    private function office(string $code): array
    {
        $office = Office::create(['name_ar' => 'مكتب '.$code, 'code' => $code]);
        $role = Role::create(['name_ar' => 'مدير '.$code, 'is_admin' => true]);
        $user = User::create(['office_id' => $office->id, 'name' => 'سارة', 'username' => 'sara.'.$code, 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $company = Company::forceCreate(['office_id' => $office->id, 'name_ar' => 'شركة '.$code, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);

        return [$user, $company];
    }

    public function test_the_company_keeps_its_contact_and_period(): void
    {
        $made = $this->postJson('/api/v1/companies', ['name_ar' => 'شركة النخبة', 'client_name' => 'خالد', 'client_email' => 'Khaled@Client.TEST',
            'period_start' => '2025-04-01', 'period_end' => '2026-03-31'])->assertCreated()->json();
        $this->assertSame(['خالد', 'khaled@client.test', 'خالد', '2025-04-01', '2026-03-31', 3, 31],
            [$made['client_name'], $made['client_email'], $made['display_name'], $made['period_start'], $made['period_end'], $made['fiscal_year_end_month'], $made['fiscal_year_end_day']]);

        $url = '/api/v1/companies/'.$made['id'];
        $this->patchJson($url, ['period_start' => '2025-01-01'])->assertStatus(422)->assertJsonValidationErrors('period_end');
        $this->patchJson($url, ['period_start' => '2025-12-31', 'period_end' => '2025-01-01'])->assertStatus(422)->assertJsonValidationErrors('period_end');
        $this->patchJson($url, ['period_start' => '2024-01-01', 'period_end' => '2025-12-31'])->assertStatus(422)->assertJsonValidationErrors('period_end');   // over 400 days
        $this->patchJson($url, ['client_email' => 'not an email'])->assertStatus(422)->assertJsonValidationErrors('client_email');
        $this->assertSame('خالد', $this->getJson($url)->assertOk()->json('client_name'));
    }

    public function test_each_office_sees_only_its_own_clients_and_marks(): void
    {
        [$sara, $mine] = $this->office('alpha');
        [, $theirs] = $this->office('beta');
        DocumentRequest::create(['office_id' => $theirs->office_id, 'company_id' => $theirs->id, 'year' => 2025, 'section' => 'س', 'number' => 1, 'title' => 'ط', 'position' => 1]);
        $rule = ClassificationRule::orderBy('id')->firstOrFail();
        $foreign = CompanyCodeGroup::create(['company_id' => $theirs->id, 'prefix' => '12', 'rule_id' => $rule->id]);
        $this->actingAs($sara);

        $this->assertSame([$mine->id], array_column($this->getJson('/api/v1/clients')->assertOk()->json('clients'), 'id'));
        $this->getJson("/api/v1/clients/{$theirs->id}")->assertNotFound();
        $this->getJson("/api/v1/clients/{$theirs->id}/messages")->assertNotFound();
        $this->deleteJson("/api/v1/clients/{$theirs->id}", ['confirm' => 'شركة beta'])->assertNotFound();
        $this->assertNotNull(Company::withoutGlobalScopes()->find($theirs->id));

        // «Apply to the group» on another office's client, or removing its mark: as if it did not exist.
        $this->postJson('/api/v1/classification-rules/code-groups', ['company_id' => $theirs->id, 'prefix' => '13', 'rule_id' => $rule->id], ['Accept-Language' => 'ar'])
            ->assertNotFound()->assertJson(['message' => 'الشركة غير موجودة.']);
        $this->deleteJson("/api/v1/classification-rules/code-groups/{$foreign->id}")->assertNotFound();
        $this->assertNotNull(CompanyCodeGroup::find($foreign->id));
    }

    public function test_signup_roles_are_only_the_open_ones_signed_in_or_not(): void
    {
        $open = Role::create(['name_ar' => 'محاسب', 'name_en' => 'Accountant', 'open_for_signup' => true]);
        Role::create(['name_ar' => 'مدقق داخلي', 'open_for_signup' => false]);
        Role::create(['name_ar' => 'مشرف عام', 'is_admin' => true, 'open_for_signup' => true]);
        Role::create(['name_ar' => 'عميل', 'is_client' => true, 'open_for_signup' => true]);

        $member = Role::where('name_ar', 'عضو')->value('id');   // the migrations' own role, open for sign-up
        // B3: and the three of the sign-off ladder (المراجع، مدير المراجعة، الشريك), open for sign-up too.
        $ladder = Role::whereNotNull('sign_level')->pluck('id')->all();
        $this->assertCount(3, $ladder);
        $ids = fn () => array_column($this->getJson('/api/v1/signup/roles')->assertOk()->json('roles'), 'id');
        $this->assertEqualsCanonicalizing([$member, $open->id, ...$ladder], $ids());
        $this->signOut();
        $this->assertEqualsCanonicalizing([$member, $open->id, ...$ladder], $ids());   // the sign-up page: no one is signed in
        $roles = collect($this->getJson('/api/v1/signup/roles', ['Accept-Language' => 'en'])->json('roles'))->keyBy('id');
        $this->assertSame(['id' => $open->id, 'name' => 'Accountant', 'name_ar' => 'محاسب', 'name_en' => 'Accountant'], $roles[$open->id]);
    }

    public function test_the_apis_step_links_open_the_front_ends_tab_and_the_pages_keep_theirs(): void
    {
        [$sara, $company] = $this->office('alpha');
        $this->actingAs($sara);
        config(['app.frontend_url' => 'https://smartauditor.online/app']);

        $e = $this->getJson("/api/v1/clients/{$company->id}/engagement?year=2025")->assertOk()->json();
        $risks = collect($e['steps'])->firstWhere('step_key', 'risks');
        $this->assertSame("https://smartauditor.online/app/files/{$company->id}?year=2025&phase=planning&tab=risks", $risks['link']);   // B6
        foreach ($e['blockers'] as $b) {
            $this->assertStringStartsWith("https://smartauditor.online/app/files/{$company->id}?year=2025", $b['link']);
        }
        // The Blade pages still link to theirs (a page's request, not the API's).
        $this->app->instance('request', \Illuminate\Http\Request::create("/clients/{$company->id}/engagement"));
        $this->assertStringContainsString("/clients/{$company->id}/risks", app(\App\Services\Engagement\Engagement::class)->step($company, 2025, 'risks')['link']);
    }

    public function test_every_files_status_in_one_request_the_offices_own_only(): void
    {
        [$sara, $mine] = $this->office('alpha');
        [, $theirs] = $this->office('beta');
        $this->actingAs($sara);
        foreach ([$mine, $theirs] as $c) {
            $run = \App\Models\ClassificationRun::forceCreate(['id' => (string) \Illuminate\Support\Str::uuid(), 'office_id' => $c->office_id, 'company_id' => $c->id, 'status' => 'done', 'original_name' => 'tb.xlsx', 'result' => ['accounts' => []]]);
            \App\Models\FinancialReport::withoutGlobalScopes()->forceCreate(['id' => (string) \Illuminate\Support\Str::uuid(), 'office_id' => $c->office_id, 'company_id' => $c->id,
                'classification_run_id' => $run->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31', 'template_version' => 'sa-ifrs-smes-3']);
        }

        $all = $this->getJson('/api/v1/engagements')->assertOk()->json('engagements');
        $this->assertSame([[$mine->id, 2025]], array_map(fn ($e) => [$e['company_id'], $e['year']], $all));
        $asked = $this->getJson("/api/v1/engagements?files={$theirs->id}:2025,{$mine->id}:2024")->assertOk()->json('engagements');
        $this->assertSame([[$mine->id, 2024]], array_map(fn ($e) => [$e['company_id'], $e['year']], $asked));   // the other office's left out
    }

    public function test_changing_the_password(): void
    {
        [$sara] = $this->office('alpha');
        $this->actingAs($sara);
        $url = '/api/v1/account/password';

        $this->putJson($url, ['current_password' => 'wrong123', 'password' => 'NewPass2025', 'password_confirmation' => 'NewPass2025'], ['Accept-Language' => 'ar'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->putJson($url, ['current_password' => 'secret123', 'password' => 'NewPass2025', 'password_confirmation' => 'Other2025'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->putJson($url, ['current_password' => 'secret123', 'password' => 'NewPass2025', 'password_confirmation' => 'NewPass2025'])->assertOk();
        $this->assertTrue(Hash::check('NewPass2025', $sara->fresh()->password));
    }
}
