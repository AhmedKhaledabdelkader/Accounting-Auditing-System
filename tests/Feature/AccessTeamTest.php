<?php

namespace Tests\Feature;

use App\Models\AccessChange;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClassifiedRows;
use Tests\TestCase;

/**
 * B3 (2026-12-04): users, roles and each file's team. The acceptance: two users on one file sign as preparer and as
 * reviewer, and the step is done; someone off the team, or above their role, is refused in words.
 */
class AccessTeamTest extends TestCase
{
    use ClassifiedRows;
    use RefreshDatabase;

    private Office $office;
    private User $admin;
    private User $auditor;
    private User $manager;
    private User $outsider;
    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['engagement.enforce_locks' => false]);
        $this->office = Office::create(['name_ar' => 'مكتب الأمل', 'code' => 'amal']);
        $admin = Role::create(['name_ar' => 'مدير', 'is_admin' => true]);
        $user = fn (string $name, Role $role, string $status = User::ACTIVE) => User::create(['office_id' => $this->office->id, 'name' => $name,
            'username' => Str::slug(Str::random(6)), 'password' => 'secret123', 'role_id' => $role->id, 'status' => $status]);
        $this->admin = $user('المدير', $admin);
        // The roles the migration made: المراجع (prepared), مدير المراجعة (reviewed).
        $this->auditor = $user('علي', Role::where('sign_level', 'prepared')->sole());
        $this->manager = $user('منى', Role::where('sign_level', 'reviewed')->sole());
        $this->outsider = $user('خالد', Role::where('sign_level', 'reviewed')->sole());
        $this->company = Company::forceCreate(['office_id' => $this->office->id, 'name_ar' => 'شركة النور', 'name_en' => 'Al Noor', 'client_name' => 'أحمد',
            'client_email' => 'a@example.test', 'cr_number' => '1010123456', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);
        $this->actingAs($this->admin);
        $run = ClassificationRun::forceCreate(['office_id' => $this->office->id, 'id' => (string) Str::uuid(), 'status' => 'done', 'original_name' => 'tb.xlsx',
            'company_id' => $this->company->id, 'result' => $this->runResult([
                $this->account(2, 'نقدية لدى البنوك', ['opening' => 100000, 'period' => [1000000, 400000]]),
                $this->account(3, 'رأس المال', ['opening' => -100000]),
                $this->account(5, 'إيرادات المبيعات', ['period' => [0, 1000000]]),
                $this->account(6, 'تكلفة المشتريات', ['period' => [400000, 0]]),
            ])]);
        $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $run->id, 'company_id' => $this->company->id, 'period_start' => '2025-01-01',
            'period_end' => '2025-12-31'])->assertCreated();
    }

    private function sign(User $user, string $role): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($user);

        return $this->postJson("/api/v1/clients/{$this->company->id}/engagement/steps/classification/sign", ['year' => 2025, 'role' => $role], ['Accept-Language' => 'ar']);
    }

    private function step(): array
    {
        $this->actingAs($this->admin);

        return collect($this->getJson("/api/v1/clients/{$this->company->id}/engagement?year=2025")->assertOk()->json('steps'))->firstWhere('step_key', 'classification');
    }

    public function test_two_members_of_the_files_team_prepare_and_review_and_the_step_is_done(): void
    {
        // The team: the auditor prepares, the manager reviews.
        $team = $this->putJson("/api/v1/clients/{$this->company->id}/team", ['members' => [
            ['user_id' => $this->auditor->id, 'team_role' => 'preparer'], ['user_id' => $this->manager->id, 'team_role' => 'reviewer'],
        ]])->assertOk()->assertJsonPath('enforced', true)->json('members');
        $this->assertSame([['علي', 'preparer'], ['منى', 'reviewer']], array_map(fn ($m) => [$m['name'], $m['team_role']], $team));

        // Off the team: refused, though the role may review.
        $this->sign($this->outsider, 'prepared')->assertStatus(422)->assertJsonPath('errors.role.0', __('engagement.sign_errors.not_on_team', [], 'ar'));
        // The auditor can't review (their role, and their place on the team).
        $this->sign($this->auditor, 'reviewed')->assertStatus(422)->assertJsonPath('errors.role.0', __('engagement.sign_errors.role_level', [], 'ar'));

        $this->sign($this->auditor, 'prepared')->assertOk();
        $this->assertSame('ready_for_review', $this->step()['status']);
        $this->sign($this->manager, 'reviewed')->assertOk();
        $step = $this->step();
        $this->assertSame(['approved', 'علي', 'منى'], [$step['status'], $step['prepared_by'], $step['reviewed_by']]);

        // «ملفاتي»: the auditor's files are this one; the outsider has none.
        $this->actingAs($this->auditor);
        $this->assertSame(1, $this->getJson('/api/v1/me')->assertOk()->json('my_files'));
        $this->assertCount(1, $this->getJson('/api/v1/engagements?mine=1')->assertOk()->json('engagements'));
        $this->actingAs($this->outsider);
        $this->assertCount(0, $this->getJson('/api/v1/engagements?mine=1')->assertOk()->json('engagements'));
        $this->assertCount(1, $this->getJson('/api/v1/engagements')->assertOk()->json('engagements'), 'all the office files without it');
    }

    public function test_a_file_without_a_team_is_signed_by_role_and_a_team_is_checked_against_each_role(): void
    {
        // No team: the auditor prepares, anyone whose role reviews may review.
        $this->sign($this->auditor, 'prepared')->assertOk();
        $this->sign($this->outsider, 'reviewed')->assertOk();

        $this->actingAs($this->admin);
        $url = "/api/v1/clients/{$this->company->id}/team";
        // An auditor can't be the file's partner; a stranger can't join; a team needs a preparer.
        $this->putJson($url, ['members' => [['user_id' => $this->auditor->id, 'team_role' => 'partner']]])->assertStatus(422)->assertJsonValidationErrors(['members.0.team_role', 'members']);
        $this->putJson($url, ['members' => [['user_id' => 99999, 'team_role' => 'preparer']]])->assertStatus(422)->assertJsonValidationErrors(['members.0.user_id']);
        // An empty team: back to signing by role.
        $this->putJson($url, ['members' => []])->assertOk()->assertJsonPath('enforced', false);
    }

    public function test_users_are_approved_roles_shown_as_a_table_and_every_change_logged(): void
    {
        $pending = User::create(['office_id' => $this->office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123',
            'requested_role_id' => $this->auditor->role_id, 'status' => User::PENDING]);

        $users = $this->getJson('/api/v1/office/users')->assertOk();
        $this->assertSame(1, $users->json('counts.pending'));
        $this->assertSame('sara', $users->json('users.0.username'), 'pending first');

        // Activating needs a role; then approved with the role asked for.
        $this->patchJson("/api/v1/office/users/{$pending->id}", ['status' => 'active'])->assertStatus(422)->assertJsonValidationErrors(['role_id']);
        $this->patchJson("/api/v1/office/users/{$pending->id}", ['status' => 'active', 'role_id' => $this->auditor->role_id])->assertOk()
            ->assertJsonPath('user.status', 'active')->assertJsonPath('user.role.sign_level', 'prepared');
        // The admin can't disable themself.
        $this->patchJson("/api/v1/office/users/{$this->admin->id}", ['status' => 'disabled'])->assertStatus(422);
        // Another office's user: not found.
        $other = Office::create(['name_ar' => 'مكتب آخر', 'code' => 'other']);
        $stranger = User::create(['office_id' => $other->id, 'name' => 'غريب', 'username' => 'stranger', 'password' => 'secret123', 'status' => User::ACTIVE]);
        $this->patchJson("/api/v1/office/users/{$stranger->id}", ['status' => 'disabled'])->assertNotFound();

        // The invite: the office code and the sign-up link.
        $invite = $this->getJson('/api/v1/office/invite')->assertOk();
        $this->assertSame('amal', $invite->json('office.code'));
        $this->assertStringContainsString('/register?office=amal', $invite->json('signup_url'));

        // The permission table: every role, every permission, the levels.
        $roles = $this->getJson('/api/v1/office/roles')->assertOk();
        $partner = collect($roles->json('roles'))->firstWhere('sign_level', 'approved');
        $this->assertContains('clients.team', $partner['permissions']);
        $this->assertSame(3, count($roles->json('levels')));
        // A role's permissions: the platform's (roles.manage). The test admin's office isn't the platform's: refused, in words.
        $this->putJson("/api/v1/office/roles/{$partner['id']}", ['permissions' => ['reports.view'], 'sign_level' => 'approved'], ['Accept-Language' => 'ar'])
            ->assertForbidden()->assertJsonPath('code', 'forbidden')->assertJsonPath('message', __('access.forbidden', [], 'ar'));
        $this->office->forceFill(['is_platform' => true])->save();
        $this->admin->setRelation('office', $this->office);
        $this->putJson("/api/v1/office/roles/{$partner['id']}", ['permissions' => ['reports.view', 'clients.view'], 'sign_level' => 'approved'])->assertOk()
            ->assertJsonPath('role.permissions', ['clients.view', 'reports.view']);   // in the catalogue's order

        // The log: the user approved and the role changed, newest first, with who did it.
        $log = $this->getJson('/api/v1/office/access-log')->assertOk()->json('data');
        $this->assertSame(['role_changed', 'user_changed'], array_column($log, 'action'));
        $this->assertSame('المدير', $log[0]['by']);
        $this->assertSame(['role' => null, 'status' => 'pending'], $log[1]['before']);
        $this->assertSame(2, AccessChange::count());

        // Without users.manage: no users page.
        $this->actingAs($this->auditor);
        $this->getJson('/api/v1/office/users')->assertForbidden()->assertJsonPath('code', 'forbidden');
    }
}
