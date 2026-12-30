<?php

namespace Tests\Feature;

use App\Models\AuditPlan;
use App\Models\ClassificationRun;
use App\Models\ClientFile;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\FinancialReport;
use App\Models\MaterialityVersion;
use App\Models\Office;
use App\Models\PreparedPaper;
use App\Models\Role;
use App\Models\User;
use App\Services\Engagement\Engagement;
use App\Services\Engagement\JournalTesting;
use App\Services\WorkingPapers\PaperMaker;
use App\Services\WorkingPapers\RecalcGuide;
use App\Support\Llm\ClassifierDriver;
use App\Support\Llm\ToolAnswer;
use App\Support\Llm\ToolCall;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The tester's report of 2026-12-30 (two companies worked from start to end): each defect as it happened. */
class TesterDefectsTest extends TestCase
{
    use RefreshDatabase;

    private Office $office;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['financial_statements.prior_pdf.cache' => sys_get_temp_dir().'/tester-'.uniqid()]);
        $this->office = Office::create(['name_ar' => 'مكتب', 'code' => 'alpha']);
        $role = Role::create(['name_ar' => 'محاسب', 'is_admin' => true]);
        $this->user = User::create(['office_id' => $this->office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $this->company = Company::forceCreate(['office_id' => $this->office->id, 'name_ar' => 'شركة الجسر', 'name_en' => 'Bridge', 'client_name' => 'أحمد', 'client_email' => 'a@example.test',
            'cr_number' => '1010123456', 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);
        $this->actingAs($this->user);
    }

    private function trialBalance(array $rows): void
    {
        $data = [];
        foreach ($rows as $i => [$number, $name, $debit, $credit]) {
            $data[] = ['row' => $i + 2, 'row_type' => 'account', 'account_number' => $number, 'account_name' => $name, 'main_class' => 'نقدية', 'sub_class' => null,
                'period_debit' => $debit, 'period_credit' => $credit, 'closing_debit' => max($debit - $credit, 0), 'closing_credit' => max($credit - $debit, 0)];
        }
        ClassificationRun::forceCreate(['office_id' => $this->office->id, 'id' => (string) Str::uuid(), 'status' => 'done', 'original_name' => 'tb.xlsx', 'company_id' => $this->company->id,
            'result' => ['data' => $data]]);
    }

    private function materiality(): void
    {
        MaterialityVersion::forceCreate(['office_id' => $this->office->id, 'company_id' => $this->company->id, 'year' => 2025, 'version' => 1, 'benchmark' => 'revenue', 'benchmark_amount' => 1000000,
            'pct' => 1, 'overall' => 10000, 'performance_pct' => 50, 'performance' => 5000, 'trivial_pct' => 5, 'trivial' => 500, 'rationale' => 'اختبار', 'approved_by' => $this->user->id, 'approved_at' => now()]);
    }

    private function request(string $title, string $section = 'طلبات المكتب', array $more = [], string $file = 'مستند.csv'): DocumentRequest
    {
        $request = DocumentRequest::create($more + ['office_id' => $this->office->id, 'company_id' => $this->company->id, 'year' => 2025, 'section' => $section, 'title' => $title, 'position' => 1, 'status' => 'accepted']);
        $path = 'client-files/'.Str::uuid().'.csv';
        Storage::disk('local')->put($path, "بيان,{$title}\n");
        ClientFile::create(['office_id' => $this->office->id, 'company_id' => $this->company->id, 'document_request_id' => $request->id, 'from_client' => true, 'original_name' => $file, 'path' => $path, 'size' => 10]);

        return $request;
    }

    private function names(string $paper): array
    {
        $this->app->forgetInstance(RecalcGuide::class);

        return array_map(fn ($f) => $f->original_name, app(PaperMaker::class)->sources($this->company, 2025, $paper));
    }

    /** Defect 4: a sample from the account's own statement, no sales list: shown and kept once; before, a TypeError and a copy each try. */
    public function test_a_sample_from_an_accounts_own_statement_is_shown_and_kept_once(): void
    {
        $this->trialBalance([['1101', 'البنك الأهلي', 90000, 10000]]);
        $this->materiality();
        $csv = "التاريخ,رقم القيد,البيان,مدين,دائن\n";
        for ($i = 1; $i <= 20; $i++) {
            $csv .= sprintf("2025-03-%02d,%d,إيداع %d,%d,0\n", $i, $i, $i, 1000 + $i * 100);
        }
        $draw = ['year' => 2025, 'account' => 'tb:2', 'method' => 'mus', 'assurance' => 'moderate', 'cap_decision' => 'full'];

        $this->post("/api/v1/clients/{$this->company->id}/sampling/samples", $draw + ['statement' => UploadedFile::fake()->createWithContent('كشف.csv', $csv)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('id', 's1');
        $this->getJson("/api/v1/clients/{$this->company->id}/sampling?year=2025")->assertOk()->assertJsonPath('sales', null)->assertJsonCount(1, 'samples');

        // With nothing to draw from: said, and nothing kept.
        $this->postJson("/api/v1/clients/{$this->company->id}/sampling/samples", $draw)->assertStatus(422)->assertJsonValidationErrors('account');
        $this->assertCount(1, AuditPlan::of($this->company, 2025)->sampling['samples']);
    }

    /** Defects 5 and 10: an entry of many lines names all its accounts, by number or by name; and the samples draw from the journal. */
    public function test_the_journal_names_every_account_and_serves_the_samples(): void
    {
        $tb = [];
        $lines = [];
        for ($i = 1; $i <= 120; $i++) {
            $tb[] = [(string) (1000 + $i), "حساب رقم {$i}", 100, 0];
            $number = $i % 3 === 0 ? null : ($i % 3 === 1 ? (1000 + $i).'.0' : (string) (1000 + $i));
            $lines[] = ['date' => '2025-06-01', 'number' => 'J1', 'user' => null, 'type' => null, 'account' => $number, 'account_name' => "حساب رقم {$i}", 'description' => 'قيد', 'debit' => 100.0, 'credit' => 0.0];
        }
        $tb[] = ['9999', 'رأس المال', 0, 12000];
        $tb[] = ['8888', 'حساب غائب', 0, 5];
        $lines[] = ['date' => '2025-06-01', 'number' => 'J1', 'user' => null, 'type' => null, 'account' => '9999 - رأس المال', 'account_name' => null, 'description' => 'قيد', 'debit' => 0.0, 'credit' => 12000.0];
        $this->trialBalance($tb);
        $this->materiality();

        $j = app(JournalTesting::class)->load($this->company, 2025, $lines, 'file', 'دفتر.xlsx', null, false, $this->user);

        $c = $j['completeness'];
        $this->assertSame([122, 121], [$c['tb_accounts_moved'], $c['tb_accounts_named']]);
        $this->assertSame([['number' => '8888', 'name' => 'حساب غائب']], $c['unmatched_accounts']);
        $this->assertTrue($c['complete']);
        $this->assertLessThanOrEqual(40, count(array_values($j['selected'])[0]['lines']));   // the plan stays small

        $this->postJson("/api/v1/clients/{$this->company->id}/sampling/samples", ['year' => 2025, 'account' => 'tb:120', 'method' => 'mus', 'assurance' => 'low', 'cap_decision' => 'full'])
            ->assertCreated()->assertJsonPath('source', 'دفتر.xlsx')->assertJsonPath('population.count', 1);
    }

    /** Defect 2: a request in the accountant's own words reaches its recalculation and its working paper; a checklist line keeps its section. */
    public function test_a_request_in_the_accountants_own_words_reaches_its_papers(): void
    {
        $this->request('كشف نهاية الخدمة للموظفين', file: 'خدمة.csv');
        $this->request('عقود وجداول القروض والتمويل', file: 'قروض.csv');

        $this->assertSame(['خدمة.csv'], $this->names('recalc.eosb'));
        $this->assertSame(['قروض.csv'], $this->names('paper.loans'));
        $this->assertSame([], $this->names('recalc.depreciation'));
        $this->assertSame('ready', app(RecalcGuide::class)->find($this->company, 2025, 'eosb')['readiness']);
    }

    public function test_the_accountant_links_a_request_to_a_paper_by_hand(): void
    {
        $r = $this->request('ملف رقم 7', file: 'سبعة.csv');
        $this->assertSame([], $this->names('recalc.depreciation'));

        $this->putJson("/api/v1/clients/{$this->company->id}/requests/{$r->id}/papers", ['papers' => ['recalc.depreciation']])->assertOk()->assertJsonPath('papers', ['recalc.depreciation']);
        $this->assertSame(['سبعة.csv'], $this->names('recalc.depreciation'));

        $this->putJson("/api/v1/clients/{$this->company->id}/requests/{$r->id}/papers", ['papers' => ['paper.nothing']])->assertStatus(422);
        $this->postJson("/api/v1/clients/{$this->company->id}/requests", ['year' => 2025, 'section' => 'عامة', 'title' => 'ملف', 'papers' => ['paper.loans']])
            ->assertCreated()->assertJsonPath('papers', ['paper.loans']);
    }

    /** Defect 2: the confirmations aren't the sales cut-off's, and a document with nothing for the paper doesn't make it «ready». */
    public function test_an_unsuitable_document_does_not_make_the_paper_ready(): void
    {
        $this->request('مصادقات العملاء', 'الذمم المدينة', file: 'مصادقات.csv');
        $this->assertSame([], $this->names('paper.sales-cutoff'));
        $this->assertSame(['مصادقات.csv'], $this->names('paper.customer-confirmations'));

        $this->request('قطع المبيعات', file: 'قطع.csv');
        $this->app->instance(ClassifierDriver::class, new class implements ClassifierDriver
        {
            public function classify(ToolCall $call): PromiseInterface
            {
                return Create::promiseFor(new ToolAnswer(['rows' => [], 'trial_balance_total' => null, 'notes' => ['لا يحتوي على بيانات قطع المبيعات']], null));
            }
        });
        $this->app->forgetInstance(\App\Services\Statements\PriorPdf\Llm::class);
        $paper = PaperMaker::queue($this->company, 2025, 'paper', 'sales-cutoff')->fresh();

        $this->assertSame(PreparedPaper::FAILED, $paper->status);
        $this->assertStringContainsString('غير مناسب', $paper->error);
        $this->assertSame(['قطع.csv: لا يحتوي على بيانات قطع المبيعات'], $paper->notes);
        $this->assertNull($paper->path);
    }

    /** Defects 3 and 9: the closing says the papers aren't done, and the program says how far it is. */
    public function test_the_closing_and_the_program_say_what_is_not_finished(): void
    {
        AuditPlan::create(['office_id' => $this->office->id, 'company_id' => $this->company->id, 'year' => 2025, 'procedures' => ['areas' => ['cash' => ['na' => true]]]]);
        $b = collect(app(Engagement::class)->status($this->company, 2025)['blockers']);

        foreach (['zakat', 'completion'] as $step) {
            $this->assertTrue($b->contains(fn ($x) => $x['step_key'] === $step && $x['soft'] && str_contains($x['message_ar'], 'أوراق العمل')), $step);
        }
        $this->assertNotNull($b->firstWhere('code', 'PROCEDURES_INCOMPLETE'));
        $this->assertStringNotContainsString(':done', $b->firstWhere('code', 'PROCEDURES_INCOMPLETE')['message_ar']);
    }

    /** Defect 2: a paper that doesn't apply, with its reason; «ready» only when it is filled. */
    public function test_a_paper_that_does_not_apply_is_said_with_its_reason_and_left_out(): void
    {
        $url = "/api/v1/clients/{$this->company->id}/prepared-papers";
        $this->putJson("{$url}/paper/loans/not-applicable", ['year' => 2025, 'not_applicable' => true])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson("{$url}/paper/loans/not-applicable", ['year' => 2025, 'not_applicable' => true, 'reason' => 'لا قروض على الشركة'])
            ->assertOk()->assertJsonPath('state', 'not_applicable')->assertJsonPath('status', 'none')->assertJsonPath('not_applicable.reason', 'لا قروض على الشركة');
        $this->postJson($url, ['year' => 2025, 'kind' => 'paper', 'key' => 'loans'])->assertStatus(422)->assertJsonValidationErrors('key');
        $this->assertDatabaseHas('audit_logs', ['action' => 'paper_not_applicable', 'target_id' => 'paper.loans']);
        $this->putJson("{$url}/paper/loans/not-applicable", ['year' => 2025, 'not_applicable' => false])->assertOk()->assertJsonPath('state', 'none');

        $step = fn () => collect(app(Engagement::class)->status($this->company, 2025)['steps'])->firstWhere('step_key', 'recalc')['complete'];
        foreach (['eosb', 'depreciation', 'prepaid', 'ecl', 'payroll', 'loans'] as $i => $key) {
            app(Engagement::class)->forget($this->company, 2025);
            $this->assertFalse($step(), "after {$i}");
            PaperMaker::setNotApplicable($this->company, 2025, 'recalc', $key, 'لا ينطبق على العميل', $this->user);
        }
        app(Engagement::class)->forget($this->company, 2025);
        $this->assertTrue($step());

        $p = new PreparedPaper(['kind' => 'paper', 'status' => PreparedPaper::DONE, 'analysis' => ['rows_used' => 0, 'conclusion_written' => false]]);
        $this->assertSame('awaiting_review', PreparedPaper::stateOf($p));
        $p->analysis = ['rows_used' => 3, 'conclusion_written' => true];
        $this->assertSame('ready', PreparedPaper::stateOf($p));
    }

    /** Defect 3: going on with a step not finished is recorded with its reason. */
    public function test_going_on_past_an_unfinished_step_keeps_the_reason(): void
    {
        $url = "/api/v1/clients/{$this->company->id}/engagement/steps";
        $this->postJson("{$url}/papers/continue", ['year' => 2025, 'reason' => ' '])->assertStatus(422)->assertJsonValidationErrors('reason');
        $b = collect($this->postJson("{$url}/papers/continue", ['year' => 2025, 'reason' => 'المستندات تصل الأسبوع القادم'])->assertOk()->json('blockers'))
            ->filter(fn ($b) => ($b['waits_on'] ?? null) === 'papers');
        $this->assertNotEmpty($b);
        $this->assertSame(['المستندات تصل الأسبوع القادم'], $b->pluck('acknowledged.reason')->unique()->values()->all());
        $this->postJson("{$url}/qawaem/continue", ['year' => 2025, 'reason' => 'سبب مكتوب'])->assertStatus(422)->assertJsonValidationErrors('step');
    }

    /** Defects 7 and 8: an unsorted file is moved to its request, the archive's counts follow, and each decision says why. */
    public function test_an_unsorted_file_is_moved_and_the_decisions_say_why(): void
    {
        $to = $this->request('كشف الأصول الثابتة', more: ['status' => 'pending']);
        $to->files()->delete();
        $this->travel(1)->minutes();
        $archive = \App\Models\ClientArchive::forceCreate(['office_id' => $this->office->id, 'company_id' => $this->company->id, 'year' => 2025, 'uploaded_by' => $this->user->id, 'from_client' => true,
            'original_name' => 'كل.zip', 'path' => 'x.zip', 'size' => 1, 'status' => 'done', 'summary' => ['total' => 1, 'placed' => 0, 'unsorted' => 1, 'skipped' => [], 'by_request' => [], 'unsorted_files' => ['مجلد/مستند.csv']]]);
        $holder = $this->request('بلا تصنيف', more: ['paper' => 'unsorted', 'status' => 'not_applicable']);
        $file = $holder->files()->first();
        $url = "/api/v1/clients/{$this->company->id}/requests";

        $list = collect($this->getJson("{$url}?year=2025")->assertOk()->json('requests'))->keyBy('id');
        $this->assertTrue($list[$holder->id]['unsorted']);
        $this->assertFalse($list[$holder->id]['decisions']['accept']['allowed']);
        $this->assertNotNull($list[$holder->id]['decisions']['accept']['reason']);
        $this->assertNotNull($list[$to->id]['decisions']['accept']['warning']);

        $this->putJson("{$url}/{$holder->id}/files/{$file->id}")->assertStatus(422);
        $this->putJson("{$url}/{$to->id}/files/{$file->id}")->assertOk()->assertJsonPath('request.status', 'uploaded')->assertJsonPath('request.files.0.id', $file->id)
            ->assertJsonPath('request.decisions.accept.allowed', true)->assertJsonPath('from.files', []);
        $this->assertSame([1, 0], [$archive->fresh()->summary['placed'], $archive->fresh()->summary['unsorted']]);

        $this->putJson("{$url}/{$to->id}", ['status' => 'accepted'])->assertOk()->assertJsonPath('decisions.accept.allowed', false);
        $this->assertNotNull($this->getJson("{$url}?year=2025")->json('requests.0.decisions.not_applicable.warning'));
        $log = \App\Models\AuditLog::where('action', 'request_reviewed')->firstOrFail();
        $this->assertSame(['uploaded', 'accepted', $this->user->id], [$log->before['status'], $log->after['status'], $log->user_id]);
    }

    /** Defect 9: every pending procedure marked done at once; what was answered stays, and the sign-off is still by hand. */
    public function test_the_pending_procedures_are_marked_done_at_once(): void
    {
        config(['engagement.enforce_locks' => false]);
        $code = (string) array_key_first(config('audit_procedures.areas.cash.procedures'));
        AuditPlan::create(['office_id' => $this->office->id, 'company_id' => $this->company->id, 'year' => 2025, 'procedures' => ['areas' => [
            'cash' => ['items' => [$code => ['status' => 'exception', 'ref' => 'A1', 'note' => 'فرق', 'request' => null, 'by' => 'منى', 'at' => '2025-12-01']]], 'inventory' => ['na' => true, 'na_reason' => 'لا مخزون']]]]);
        $url = "/api/v1/clients/{$this->company->id}/procedures/complete";

        $one = $this->postJson($url, ['year' => 2025, 'areas' => ['cash']])->assertOk();
        $this->assertSame(count(config('audit_procedures.areas.cash.procedures')) - 1, $one->json('marked'));
        $all = $this->postJson($url, ['year' => 2025])->assertOk();
        $this->assertSame([0, $all->json('totals.procedures')], [$all->json('totals.pending'), $all->json('totals.answered')]);

        $areas = AuditPlan::of($this->company, 2025)->procedures['areas'];
        $this->assertSame(['exception', 'A1', 'فرق', 'منى'], [$areas['cash']['items'][$code]['status'], $areas['cash']['items'][$code]['ref'], $areas['cash']['items'][$code]['note'], $areas['cash']['items'][$code]['by']]);
        $this->assertSame(['na' => true, 'na_reason' => 'لا مخزون'], $areas['inventory']);
        $this->assertArrayNotHasKey('prepared', $areas['cash']);
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'procedures_marked_done')->count());
        $this->postJson($url, ['year' => 2025])->assertOk()->assertJsonPath('marked', 0);
    }

    /** Defect 13: the same document on two requests is read once, and files of different sizes aren't opened to know it. */
    public function test_the_same_document_twice_is_one_source(): void
    {
        $a = $this->request('كشف نهاية الخدمة للموظفين', file: 'أ.csv');
        $b = $this->request('نهاية الخدمة', file: 'ب.csv');
        Storage::disk('local')->put($b->files()->first()->path, Storage::disk('local')->get($a->files()->first()->path));
        $this->assertSame(['أ.csv'], $this->names('recalc.eosb'));
        Storage::disk('local')->put($b->files()->first()->path, 'محتوى آخر أطول من الأول بكثير جدًا جدًا');
        $this->assertCount(2, $this->names('recalc.eosb'));
    }

    /** Defect 1: a review that hangs is cancelled, and another can start. */
    public function test_a_stuck_ai_review_is_cancelled(): void
    {
        $this->trialBalance([['1101', 'البنك', 10, 0]]);
        $report = new FinancialReport;
        $report->forceFill(['classification_run_id' => ClassificationRun::first()->id, 'template_version' => 'test', 'id' => (string) Str::uuid(), 'office_id' => $this->office->id, 'company_id' => $this->company->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31']);
        FinancialReport::withoutEvents(fn () => $report->save());
        Cache::put("ai-review-run:{$report->id}", ['status' => 'running', 'started' => now()->getTimestamp(), 'run' => 'x'], 3600);
        $url = "/api/v1/financial-reports/{$report->id}/ai-review";

        $this->getJson("{$url}/status")->assertOk()->assertJsonPath('status', 'running');
        $this->deleteJson("{$url}/run")->assertOk()->assertJsonPath('status', 'idle');
        $this->getJson("{$url}/status")->assertOk()->assertJsonPath('status', 'idle');
    }
}
