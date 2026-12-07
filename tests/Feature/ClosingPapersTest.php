<?php

namespace Tests\Feature;

use App\Models\AuditPlan;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\Misstatement;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\Engagement\Engagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClassifiedRows;
use Tests\TestCase;

/**
 * The tabs that were «قريبًا» (2026-12-08): the acceptance and the team's independence, the journal entries test, the
 * partner's final review, the release's gates, the file's closure (read only after) and its audit trail.
 */
class ClosingPapersTest extends TestCase
{
    use ClassifiedRows, RefreshDatabase;

    private User $sara;   // preparer
    private User $mona;   // reviewer
    private User $layla;  // partner
    private User $omar;   // quality reviewer (not on the team)
    private User $ali;    // not on the file

    private function client(): Company
    {
        Storage::fake('local');
        $office = Office::create(['name_ar' => 'مكتب', 'code' => 'alpha']);
        // The roles the migration made, each with every permission (the sign-off levels are what is tested here).
        $role = fn (string $level) => tap(Role::where('sign_level', $level)->sole(), fn (Role $r) => $r->syncPermissions(Role::catalogue()));
        [$prepared, $reviewed, $approved] = [$role('prepared'), $role('reviewed'), $role('approved')];
        $u = fn (string $name, string $username, Role $r) => User::create(['office_id' => $office->id, 'name' => $name, 'username' => $username, 'password' => 'secret123',
            'role_id' => $r->id, 'status' => User::ACTIVE]);
        [$this->sara, $this->mona, $this->layla, $this->omar, $this->ali] = [$u('سارة', 'sara', $prepared), $u('منى', 'mona', $reviewed), $u('ليلى', 'layla', $approved),
            $u('عمر', 'omar', $approved), $u('علي', 'ali', $prepared)];
        $company = Company::forceCreate(['office_id' => $office->id, 'name_ar' => 'شركة النور', 'name_en' => 'Al Noor', 'client_name' => 'أحمد', 'client_email' => 'a@example.test',
            'cr_number' => '1010123456', 'activity' => 'تجارة الجملة', 'legal_form' => 'llc', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31',
            'profile' => ['registration' => ['file' => 'registration/x.pdf'], 'articles' => ['file' => 'articles/x.pdf', 'capital' => 100000, 'partners' => [
                ['name' => 'خالد', 'nationality' => 'سعودي', 'percentage' => 100]]]]]);
        $this->actingAs($this->sara);
        $run = ClassificationRun::forceCreate(['office_id' => $office->id, 'id' => (string) Str::uuid(), 'status' => 'done', 'original_name' => 'tb.xlsx', 'company_id' => $company->id,
            'result' => $this->runResult([
                $this->account(2, 'نقدية لدى البنوك', ['opening' => 100000, 'period' => [1000000, 400000]]),
                $this->account(3, 'رأس المال', ['opening' => -100000]),
                $this->account(5, 'إيرادات المبيعات', ['period' => [0, 1000000]]),
                $this->account(6, 'تكلفة المشتريات', ['period' => [400000, 0]]),
            ])]);
        $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $run->id, 'company_id' => $company->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])
            ->assertCreated();
        $this->post("/clients/{$company->id}/materiality", ['year' => 2025, 'percents' => ['total_assets' => 1, 'gross_profit' => 2, 'profit_before_zakat' => 10, 'net_profit' => 10,
            'revenue' => 1, 'total_liabilities' => 1, 'total_equity' => 2], 'bases' => ['total_assets', 'profit_before_zakat', 'revenue'],
            'choice' => 'revenue', 'performance_percent' => 50, 'trivial_percent' => 5])->assertSessionHasNoErrors();
        $this->post("/clients/{$company->id}/materiality/approve", ['year' => 2025, 'rationale' => 'الإيرادات'])->assertSessionHasNoErrors();

        return $company;
    }

    private function team(Company $company): void
    {
        $this->putJson("/api/v1/clients/{$company->id}/team", ['members' => [
            ['user_id' => $this->sara->id, 'team_role' => 'preparer'], ['user_id' => $this->mona->id, 'team_role' => 'reviewer'], ['user_id' => $this->layla->id, 'team_role' => 'partner'],
        ]])->assertOk();
    }

    private function step(Company $company, string $key): array
    {
        app(Engagement::class)->forget($company, 2025);

        return app(Engagement::class)->step($company, 2025, $key);
    }

    private function acceptAll(Company $company): void
    {
        $answers = [];
        foreach (array_keys(config('acceptance.questions')) as $code) {
            $answers[$code] = ['answer' => config("acceptance.questions.{$code}.risk_if") === 'yes' ? 'no' : 'yes'];
        }
        $this->putJson("/api/v1/clients/{$company->id}/acceptance-review", ['year' => 2025, 'answers' => $answers, 'decision' => 'accept',
            'predecessor' => ['name' => 'مكتب سابق', 'date' => '2025-02-01'], 'eqr' => ['required' => true, 'reason' => 'شركة كبيرة', 'user_id' => $this->omar->id]])->assertOk();
        foreach ([$this->sara, $this->mona, $this->layla, $this->omar] as $u) {
            $this->actingAs($u)->postJson("/api/v1/clients/{$company->id}/acceptance-review/declaration", ['year' => 2025, 'independent' => true])->assertOk();
        }
        $this->actingAs($this->sara);
    }

    public function test_acceptance_is_suggested_from_the_file_and_done_with_every_members_declaration(): void
    {
        $company = $this->client();
        $a = $this->getJson("/api/v1/clients/{$company->id}/acceptance-review?year=2025")->assertOk()->json();
        $q = collect($a['questions'])->keyBy('code');
        $this->assertSame('yes', $q['Q2']['suggested'], 'the registration uploaded with its number');
        $this->assertSame('registration', $q['Q2']['source']);
        $this->assertSame('no', $q['Q3']['suggested'], 'no losses in the trial balance');
        $this->assertSame('no', $q['Q6']['suggested'], 'no team yet');
        $this->assertTrue($a['first_year']);
        $this->assertContains('team', $a['status']['missing']);

        $this->team($company);
        $this->assertSame('yes', collect($this->getJson("/api/v1/clients/{$company->id}/acceptance-review?year=2025")->json('questions'))->firstWhere('code', 'Q6')['suggested']);

        // The quality reviewer can't sit on the team.
        $this->putJson("/api/v1/clients/{$company->id}/acceptance-review", ['year' => 2025, 'eqr' => ['required' => true, 'user_id' => $this->mona->id]])
            ->assertStatus(422)->assertJsonValidationErrors('eqr.user_id');

        // An integrity doubt: high risk; accepted needs safeguards.
        $this->putJson("/api/v1/clients/{$company->id}/acceptance-review", ['year' => 2025, 'answers' => ['Q1' => ['answer' => 'yes']], 'decision' => 'accept'])
            ->assertOk()->assertJsonPath('risk', 'high')->assertJsonPath('eqr.suggested', true);
        $this->assertContains('safeguards', $this->getJson("/api/v1/clients/{$company->id}/acceptance-review?year=2025")->json('status.missing'));

        $this->acceptAll($company);
        $s = $this->getJson("/api/v1/clients/{$company->id}/acceptance-review?year=2025")->assertOk()->json();
        $this->assertSame('low', $s['risk']);
        $this->assertTrue($s['status']['complete'], json_encode($s['status']));
        $this->assertCount(4, $s['declarations'], 'three members and the quality reviewer');

        // Someone not on the file can't declare; a member not independent without safeguards stops it.
        $this->actingAs($this->ali)->postJson("/api/v1/clients/{$company->id}/acceptance-review/declaration", ['year' => 2025, 'independent' => true])
            ->assertStatus(422);
        $this->actingAs($this->mona)->postJson("/api/v1/clients/{$company->id}/acceptance-review/declaration", ['year' => 2025, 'independent' => false, 'threats' => 'قريب للمدير المالي'])
            ->assertOk();
        $this->assertContains('MEMBER_NOT_INDEPENDENT', array_column(app(Engagement::class)->blockersOf($company, 2025, 'independence'), 'code'));
        $this->actingAs($this->mona)->postJson("/api/v1/clients/{$company->id}/acceptance-review/declaration", ['year' => 2025, 'independent' => false,
            'threats' => 'قريب للمدير المالي', 'safeguards' => 'لا تراجع حسابات الرواتب'])->assertOk();

        $this->actingAs($this->sara)->postJson("/api/v1/clients/{$company->id}/engagement/steps/independence/sign", ['year' => 2025, 'role' => 'prepared'])->assertOk();
        $this->assertSame('ready_for_review', $this->step($company, 'independence')['status']);
    }

    public function test_journal_entries_are_read_scored_tested_and_exceptions_become_misstatements(): void
    {
        $company = $this->client();
        $csv = "التاريخ,رقم القيد,رقم الحساب,البيان,مدين,دائن,المستخدم\n"
            ."2025-03-10,1,2,تحصيل من عميل,1234.50,0,أحمد\n2025-03-10,1,5,تحصيل من عميل,0,1234.50,أحمد\n"
            ."2025-06-11,2,6,شراء بضاعة,800.25,0,أحمد\n2025-06-11,2,2,شراء بضاعة,0,800.25,أحمد\n"
            ."2025-12-30,3,6,تسوية نهاية السنة,50000,0,مدير\n2025-12-30,3,2,تسوية نهاية السنة,0,50000,مدير\n"
            ."2026-01-05,4,2,قيد بعد الإقفال,700,0,أحمد\n2026-01-05,4,5,قيد بعد الإقفال,0,700,أحمد\n";
        $this->getJson("/api/v1/clients/{$company->id}/journals?year=2025")->assertOk()->assertJsonPath('source', null)->assertJsonPath('status.missing.0', 'journal');

        $j = $this->post("/api/v1/clients/{$company->id}/journals", ['year' => 2025, 'source' => 'file',
            'file' => UploadedFile::fake()->createWithContent('journal.csv', $csv)], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->assertSame(4, $j['source']['entries']);
        $this->assertSame(1, $j['source']['period']['outside'], 'one entry after the year');
        $sel = collect($j['selected'])->keyBy('number');
        $this->assertContains('after_period', $sel['4']['reasons']);
        $this->assertEqualsCanonicalizing(['period_end', 'round', 'keywords'], array_values(array_diff($sel['3']['reasons'], ['large'])));
        $this->assertFalse($j['completeness']['complete'], 'far less than the trial balance moved');
        $this->assertContains('JOURNAL_NOT_COMPLETE', array_column(app(Engagement::class)->blockersOf($company, 2025, 'journals'), 'code'));

        $results = [];
        foreach ($j['selected'] as $e) {
            $results[$e['key']] = $e['number'] === '4' ? ['result' => 'exception', 'note' => 'قيد سنة لاحقة سُجل في السنة', 'amount' => 700, 'effect' => 'pl'] : ['result' => 'ok', 'note' => 'مؤيد'];
        }
        $this->putJson("/api/v1/clients/{$company->id}/journals", ['year' => 2025, 'results' => $results])->assertOk()->assertJsonPath('exceptions', 1)
            ->assertJsonPath('status.missing', ['conclusion']);
        $m = Misstatement::where('company_id', $company->id)->where('source', 'journal')->sole();
        $this->assertSame(700.0, $m->amount);
        $this->assertSame(-700.0, $m->effect_pl);

        // The exception cleared: its misstatement goes.
        $key = $sel['4']['key'];
        $this->putJson("/api/v1/clients/{$company->id}/journals", ['year' => 2025, 'results' => [$key => ['result' => 'ok', 'note' => 'تبين أنه يخص 2025']],
            'conclusion' => 'لا مؤشرات على تجاوز الإدارة للرقابة.'])->assertOk()->assertJsonPath('status.complete', true);
        $this->assertSame(0, Misstatement::where('source', 'journal')->count());

        // Search and add an entry by hand; one with a result can't be taken off.
        $found = $this->getJson("/api/v1/clients/{$company->id}/journals/search?year=2025&q=".urlencode('شراء'))->assertOk()->json('entries');
        $this->assertSame('2', $found[0]['number']);
        $this->putJson("/api/v1/clients/{$company->id}/journals", ['year' => 2025, 'remove' => [$key]])->assertStatus(422);

        $this->postJson("/api/v1/clients/{$company->id}/engagement/steps/journals/sign", ['year' => 2025, 'role' => 'prepared'])->assertOk();
        $this->assertSame('ready_for_review', $this->step($company, 'journals')['status']);
    }

    public function test_partner_review_matters_questions_quality_review_and_conclusion(): void
    {
        $company = $this->client();
        $this->team($company);
        $this->acceptAll($company);
        config(['engagement.enforce_locks' => false]);

        $this->actingAs($this->layla);
        $p = $this->getJson("/api/v1/clients/{$company->id}/partner-review?year=2025")->assertOk()->json();
        $keys = array_column($p['matters'], 'key');
        $this->assertContains('materiality', $keys);
        $this->assertContains('journals', $keys);
        $this->assertTrue($p['eqr']['required']);
        $this->assertFalse($p['eqr']['can_clear'], 'the partner is not the quality reviewer');

        $this->putJson("/api/v1/clients/{$company->id}/partner-review", ['year' => 2025, 'matters' => array_fill_keys($keys, ['seen' => true])])->assertOk();
        $qid = $this->postJson("/api/v1/clients/{$company->id}/partner-review/questions", ['year' => 2025, 'text' => 'هل تم تأكيد رصيد البنك؟', 'step_key' => 'papers'])
            ->assertCreated()->json('questions.0.id');
        $this->postJson("/api/v1/clients/{$company->id}/partner-review/conclude", ['year' => 2025])->assertStatus(422);
        $this->assertContains('PARTNER_QUESTIONS_OPEN', array_column(app(Engagement::class)->blockersOf($company, 2025, 'partner_review'), 'code'));

        // Closed only after an answer.
        $this->putJson("/api/v1/clients/{$company->id}/partner-review/questions/{$qid}", ['year' => 2025, 'status' => 'closed'])->assertStatus(422);
        $this->actingAs($this->sara)->putJson("/api/v1/clients/{$company->id}/partner-review/questions/{$qid}", ['year' => 2025, 'answer' => 'نعم، مصادقة مستلمة'])
            ->assertOk()->assertJsonPath('questions.0.status', 'answered');
        $this->actingAs($this->layla)->putJson("/api/v1/clients/{$company->id}/partner-review/questions/{$qid}", ['year' => 2025, 'status' => 'closed'])->assertOk();

        // The quality review: its reviewer only.
        $this->postJson("/api/v1/clients/{$company->id}/partner-review/eqr", ['year' => 2025, 'cleared' => true])->assertForbidden();
        $this->actingAs($this->omar)->postJson("/api/v1/clients/{$company->id}/partner-review/eqr", ['year' => 2025, 'cleared' => true, 'comment' => 'لا ملاحظات'])->assertOk();

        $this->actingAs($this->layla)->postJson("/api/v1/clients/{$company->id}/partner-review/conclude", ['year' => 2025, 'comment' => 'موافق'])
            ->assertOk()->assertJsonPath('status.complete', true);
        $this->assertTrue($this->step($company, 'partner_review')['complete']);

        // The release waits on the gates (on in production): the journals not done yet.
        config(['engagement.release_gates' => true]);
        $codes = array_filter(app(Engagement::class)->blockersOf($company, 2025, 'release'), fn ($b) => $b['code'] === 'RELEASE_NEEDS_STEP');
        $this->assertSame(['independence', 'journals'], array_values(array_map(fn ($b) => str_contains($b['message_en'], 'independence') ? 'independence' : 'journals', $codes)));
    }

    public function test_a_closed_file_is_read_only_with_amendments_and_its_audit_trail(): void
    {
        $company = $this->client();
        $this->team($company);
        $this->actingAs($this->layla);
        $c = $this->getJson("/api/v1/clients/{$company->id}/closure?year=2025")->assertOk()->json();
        $this->assertFalse($c['ready']);
        $this->assertFalse(collect($c['checklist'])->firstWhere('key', 'report_issued')['ok']);
        $this->postJson("/api/v1/clients/{$company->id}/closure", ['year' => 2025])->assertStatus(422);
        $this->actingAs($this->sara)->postJson("/api/v1/clients/{$company->id}/closure", ['year' => 2025])->assertForbidden();

        // Closed (as the partner would once every check passes).
        $plan = AuditPlan::of($company, 2025);
        $plan->closure = ['closed_at' => now()->toIso8601String(), 'closed_by' => $this->layla->id, 'closed_name' => 'ليلى', 'amendments' => []];
        $plan->save();

        $this->putJson("/api/v1/clients/{$company->id}/understanding", ['year' => 2025, 'nature' => 'x'])->assertStatus(423)->assertJsonPath('code', 'FILE_CLOSED');
        $this->getJson("/api/v1/clients/{$company->id}/understanding?year=2025")->assertOk();
        $this->putJson("/api/v1/clients/{$company->id}/understanding", ['year' => 2026, 'nature' => 'x'])->assertOk();   // another year
        $this->actingAs($this->layla)->postJson("/api/v1/clients/{$company->id}/closure/amendments", ['year' => 2025, 'reason' => 'مستند وصل بعد الإقفال', 'description' => 'إضافة مصادقة البنك'])
            ->assertCreated()->assertJsonPath('amendments.0.reason', 'مستند وصل بعد الإقفال');
        $this->assertTrue($this->step($company, 'archive')['complete']);

        $trail = $this->getJson("/api/v1/clients/{$company->id}/audit-trail?year=2025")->assertOk()->json();
        $this->assertContains('amend', array_column($trail['data'], 'action'));
        $this->get("/api/v1/clients/{$company->id}/audit-trail/export?year=2025")->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
    }
}
