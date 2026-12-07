<?php

namespace Tests\Feature;

use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\Engagement\Engagement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ClassifiedRows;
use Tests\TestCase;

/**
 * The planning papers that were «قريبًا» (2026-12-07): understanding the entity (read from the registration, the articles and
 * the trial balance), the internal control and its management letter, the planning memo; and the manager's and partner's home.
 */
class PlanningPapersTest extends TestCase
{
    use ClassifiedRows, RefreshDatabase;

    private User $sara;
    private User $mona;

    protected function setUp(): void
    {
        parent::setUp();
        config(['engagement.enforce_locks' => true]);
    }

    private function client(): Company
    {
        Storage::fake('local');
        $office = Office::create(['name_ar' => 'مكتب', 'code' => 'alpha']);
        $role = Role::create(['name_ar' => 'محاسب', 'is_admin' => true]);
        $this->sara = User::create(['office_id' => $office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $this->mona = User::create(['office_id' => $office->id, 'name' => 'منى', 'username' => 'mona', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $company = Company::forceCreate(['office_id' => $office->id, 'name_ar' => 'شركة النور', 'name_en' => 'Al Noor', 'client_name' => 'أحمد', 'client_email' => 'a@example.test',
            'cr_number' => '1010123456', 'activity' => 'تجارة الجملة في مواد البناء', 'legal_form' => 'llc', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31',
            'profile' => ['articles' => ['file' => 'articles/x.pdf', 'capital' => 100000, 'partners' => [
                ['name' => 'خالد العمري', 'nationality' => 'سعودي', 'percentage' => 60], ['name' => 'سعد العمري', 'nationality' => 'سعودي', 'percentage' => 40]]]]]);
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

        return $company;
    }

    private function step(Company $company, string $key): array
    {
        app(Engagement::class)->forget($company, 2025);

        return app(Engagement::class)->step($company, 2025, $key);
    }

    public function test_understanding_is_read_from_the_documents_and_the_trial_balance_and_done_once_saved(): void
    {
        $company = $this->client();
        $u = $this->getJson("/api/v1/clients/{$company->id}/understanding?year=2025")->assertOk()->json();

        // What the registration, the articles and the trial balance say, suggested and not yet counted.
        $this->assertStringContainsString('تجارة الجملة في مواد البناء', $u['fields']['nature']['value']);
        $this->assertStringContainsString('1010123456', $u['fields']['nature']['value']);
        $this->assertStringContainsString('إيرادات السنة 1,000,000', $u['fields']['nature']['value']);
        $this->assertStringContainsString('خالد العمري (سعودي) بنسبة 60%', $u['fields']['ownership']['value']);
        $this->assertStringContainsString('للزكاة بالكامل', $u['fields']['regulatory']['value'], 'all the partners Saudi: zakat');
        $this->assertSame(['articles'], $u['fields']['ownership']['sources']);
        $this->assertFalse($u['fields']['nature']['saved']);
        $this->assertFalse($u['complete']);
        $this->assertContains('field:nature', $u['missing']);
        $this->assertNotEmpty($u['analytics']['rows']);
        $this->assertNotNull($u['analytics']['threshold']);
        $this->assertSame('not_started', $this->step($company, 'understanding')['status']);

        // The trial balance's opening balances are last year's: cash 100,000 → 700,000 asks for an explanation.
        $significant = collect($u['analytics']['rows'])->where('significant', true);
        $this->assertContains('sofp.cash', $significant->pluck('key')->all());
        $this->assertSame($significant->count(), $u['unexplained']);
        $body = ['year' => 2025, 'policies_assessment' => 'appropriate', 'analytics_conclusion' => $u['analytics_conclusion_suggested'],
            'explanations' => $significant->mapWithKeys(fn ($r) => [$r['key'] => 'زيادة المبيعات النقدية خلال السنة'])->all() + ['not.a.line' => 'x']];
        foreach ($u['fields'] as $k => $f) {
            $body[$k] = $f['value'];
        }
        $saved = $this->putJson("/api/v1/clients/{$company->id}/understanding", $body)->assertOk()->json();
        $this->assertTrue($saved['complete'], json_encode($saved['missing']));
        $this->assertTrue($saved['fields']['nature']['saved']);
        $this->assertSame('ready_for_review', $this->step($company, 'understanding')['status']);

        // A policy to change needs its comment.
        $this->putJson("/api/v1/clients/{$company->id}/understanding", ['policies_assessment' => 'changes_needed'] + $body)->assertOk()->assertJsonPath('complete', false)
            ->assertJsonPath('missing', ['policies_comment']);
        $this->putJson("/api/v1/clients/{$company->id}/understanding", ['policies_assessment' => 'maybe'] + $body)->assertStatus(422)->assertJsonValidationErrors('policies_assessment');
    }

    public function test_a_significant_change_from_last_year_asks_for_an_explanation(): void
    {
        $company = $this->client();
        $papers = app(\App\Services\Engagement\PlanningPapers::class);
        $m = ['performance' => 5000.0, 'lines' => [
            'is.revenue' => ['label' => 'الإيرادات', 'amount' => 1000000.0, 'prior' => 600000.0, 'total' => false],
            'sofp.cash' => ['label' => 'النقد', 'amount' => 101000.0, 'prior' => 100000.0, 'total' => false],
            'sofp.total_assets' => ['label' => 'إجمالي الأصول', 'amount' => 900000.0, 'prior' => 100000.0, 'total' => true]]];
        $a = $papers->analytics($m, null, ['is.revenue' => '']);
        $rows = collect($a['rows'])->keyBy('key');
        $this->assertTrue($rows['is.revenue']['significant'], '400,000 and 66.7%');
        $this->assertFalse($rows['sofp.cash']['significant'], 'under the performance materiality');
        $this->assertFalse($rows['sofp.total_assets']['significant'], 'a total is not explained');
        $this->assertSame(66.7, $rows['is.revenue']['pct']);
        $this->assertSame(['is.revenue'], \App\Services\Engagement\PlanningPapers::significantKeys($a));

        $done = \App\Services\Engagement\PlanningPapers::understandingDone(['nature' => 'x', 'revenue' => 'x', 'ownership' => 'x', 'governance' => 'x', 'regulatory' => 'x',
            'policies_assessment' => 'appropriate', 'analytics_conclusion' => 'x', 'significant' => ['is.revenue']]);
        $this->assertSame(['explanations'], $done['missing']);
        $this->assertSame(1, $done['unexplained']);
    }

    public function test_the_internal_control_is_answered_its_weaknesses_go_to_the_management_letter(): void
    {
        $company = $this->client();
        $c = $this->getJson("/api/v1/clients/{$company->id}/controls?year=2025")->assertOk()->json();
        $this->assertSame(['environment', 'risk_assessment', 'information', 'activities', 'monitoring', 'it'], array_column($c['components'], 'key'));
        $codes = array_merge(...array_map(fn ($x) => array_column($x['questions'], 'code'), $c['components']));
        $this->assertSame(count($codes), $c['unanswered']);
        $this->assertFalse($c['complete']);

        $answers = array_fill_keys($codes, ['answer' => 'yes', 'how' => 'استفسار من المدير المالي']);
        $answers['E3'] = ['answer' => 'no', 'how' => 'المحاسب يعتمد ويسجل ويستلم النقد'];
        $after = $this->putJson("/api/v1/clients/{$company->id}/controls", ['year' => 2025, 'answers' => $answers, 'approach' => 'substantive'])->assertOk()->json();
        $this->assertTrue($after['complete'], json_encode($after['missing']));
        $this->assertSame('partly', collect($after['components'])->firstWhere('key', 'environment')['conclusion']);
        $suggested = collect($after['suggested_weaknesses'])->firstWhere('source', 'E3');
        $this->assertNotNull($suggested, 'a «no» suggests its weakness');
        $this->assertSame('ready_for_review', $this->step($company, 'controls')['status']);

        // The weakness kept (with an id), then the letter.
        $kept = $this->putJson("/api/v1/clients/{$company->id}/controls", ['year' => 2025, 'answers' => $answers, 'approach' => 'substantive',
            'weaknesses' => [$suggested + ['in_letter' => true, 'response' => 'سيتم تعيين محاسب ثانٍ']]])->assertOk()->json();
        $this->assertSame('w1', $kept['weaknesses'][0]['id']);
        $this->assertSame(1, $kept['in_letter']);
        $this->assertNull(collect($kept['suggested_weaknesses'])->firstWhere('source', 'E3'), 'recorded: not suggested again');

        $res = $this->get("/api/v1/clients/{$company->id}/controls/letter?year=2025")->assertOk();
        $this->assertStringContainsString('wordprocessingml', $res->headers->get('Content-Type'));
        $xml = $this->documentXml($res->getContent());
        $this->assertStringContainsString('لا يوجد فصل كافٍ بين مهام الاعتماد', $xml);
        $this->assertStringContainsString('سيتم تعيين محاسب ثانٍ', $xml);

        // The combined approach names the controls relied on; a weakness needs its text.
        $this->putJson("/api/v1/clients/{$company->id}/controls", ['year' => 2025, 'answers' => $answers, 'approach' => 'combined'])->assertOk()->assertJsonPath('missing', ['reliance']);
        $this->putJson("/api/v1/clients/{$company->id}/controls", ['year' => 2025, 'weaknesses' => [['severity' => 'other']]])->assertStatus(422)->assertJsonValidationErrors('weaknesses.0.text');
    }

    public function test_the_planning_memo_waits_for_the_materiality_then_is_signed_and_reviewed(): void
    {
        $company = $this->client();
        $this->getJson("/api/v1/clients/{$company->id}/planning-memo?year=2025")->assertStatus(423)->assertJsonPath('step_key', 'planning_memo');
        $this->post("/clients/{$company->id}/materiality/approve", ['year' => 2025, 'rationale' => 'الإيرادات'])->assertSessionHasNoErrors();

        $m = $this->getJson("/api/v1/clients/{$company->id}/planning-memo?year=2025")->assertOk()->json();
        $this->assertEquals(10000, $m['materiality']['overall']);
        $this->assertSame('2026-04-30', $m['dates']['report_deadline']['suggested']);
        $this->assertStringContainsString('الأهمية النسبية الكلية 10,000', $m['texts']['strategy']['value']);
        $this->assertContains('date:fieldwork_start', $m['missing']);

        $dates = ['fieldwork_start' => '2026-02-01', 'fieldwork_end' => '2026-03-15', 'report_deadline' => '2026-04-30'];
        $this->putJson("/api/v1/clients/{$company->id}/planning-memo", ['year' => 2025, 'strategy' => $m['texts']['strategy']['value'],
            'dates' => ['fieldwork_end' => '2026-01-01'] + $dates])->assertOk()->assertJsonPath('missing', ['dates_order']);
        $this->assertContains('MEMO_DATES_ORDER', array_column(app(Engagement::class)->status($company, 2025)['blockers'], 'code'));

        $this->putJson("/api/v1/clients/{$company->id}/planning-memo", ['year' => 2025, 'strategy' => $m['texts']['strategy']['value'], 'dates' => $dates, 'experts' => 'لا يوجد'])
            ->assertOk()->assertJsonPath('complete', true);
        $this->assertSame('in_progress', $this->step($company, 'planning_memo')['status'], 'a signed step: done once its preparer signs');
        $this->postJson("/api/v1/clients/{$company->id}/engagement/steps/planning_memo/sign", ['year' => 2025, 'role' => 'prepared'])->assertOk();
        $this->assertSame('ready_for_review', $this->step($company, 'planning_memo')['status']);

        $doc = $this->get("/api/v1/clients/{$company->id}/planning-memo/export?year=2025")->assertOk();
        $this->assertStringContainsString('(مسودة)', rawurldecode((string) $doc->headers->get('Content-Disposition')));
        $xml = $this->documentXml($doc->getContent());
        $this->assertStringContainsString('مذكرة تخطيط المراجعة', $xml);
        $this->assertStringContainsString('بداية العمل الميداني: 2026-02-01', $xml);

        // The manager's home: the memo waits for her review; the partner's: the portfolio by phase.
        $this->actingAs($this->mona);
        $this->postJson("/api/v1/clients/{$company->id}/engagement/steps/understanding/notes", ['year' => 2025, 'text' => 'وضّح العملاء الرئيسيين'])->assertCreated();
        $mgr = $this->getJson('/api/v1/dashboard/manager')->assertOk()->json();
        $this->assertSame(1, $mgr['files']);
        $this->assertSame(['planning_memo'], array_column($mgr['to_review'][0]['steps'], 'step_key'));
        $this->assertSame('late', $mgr['to_review'][0]['due'], 'the deadline 2026-04-30 is past');
        $this->assertSame('وضّح العملاء الرئيسيين', $mgr['my_notes'][0]['text']);
        $this->assertSame(1, $mgr['counts']['my_open_notes']);
        $this->assertCount(1, $mgr['unassigned'], 'no team on the file');

        $partner = $this->getJson('/api/v1/dashboard/partner')->assertOk()->json();
        $this->assertSame(1, array_sum(array_column($partner['by_phase'], 'files')));
        $this->assertSame([], $partner['to_approve']);
        $this->assertEquals(10000, $partner['misstatements'][0]['overall']);
        $this->getJson('/api/v1/dashboard/boss')->assertNotFound();

        $this->postJson("/api/v1/clients/{$company->id}/engagement/steps/planning_memo/sign", ['year' => 2025, 'role' => 'reviewed'])->assertOk();
        $this->assertSame('approved', $this->step($company, 'planning_memo')['status']);
        $this->assertSame([], $this->getJson('/api/v1/dashboard/manager')->json('to_review'));
    }

    private function documentXml(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive;
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($path);

        return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
