<?php

namespace Tests\Support;

use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\Engagement\Engagement;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * ApiContractTest's part for the engagement file's steps (since 2026-11-23) and the office's letters (2026-12-03): every
 * endpoint's valid request and every documented error, against public/docs/openapi.yaml. Kernel only (a saved office).
 */
trait EngagementApiContract
{
    /** The operations of this part: checked through the kernel only. */
    private static function engagementKernelOnly(string $operation): bool
    {
        return (bool) preg_match('#/clients/\{id\}/(risks|materiality|procedures|program|files|sampling|adjustments|misstatements|completion|release|review-notes|letters|requests|engagement/steps|understanding|controls|planning-memo|acceptance-review|journals|partner-review|closure|audit-trail)|/office/|/api/v1/dashboard/|/api/v1/me$|/financial-reports/\{id\}/(status|trial-balance)|/classify/jobs/\{id\}/status#', $operation);
    }

    /** A client of the office with its 2025 trial balance, statements and a materiality saved (revenue 1,000,000 × 1%; performance 5,000). */
    private function engagementClient(): array
    {
        [$user, $company, $requests] = $this->officeClient();
        ClassificationRun::forceCreate(['office_id' => $company->office_id, 'id' => (string) Str::uuid(), 'status' => 'done', 'original_name' => 'tb.xlsx', 'company_id' => $company->id,
            'result' => $this->runResult([
                $this->account(2, 'نقدية لدى البنوك', ['opening' => 100000, 'period' => [1000000, 400000]]),
                $this->account(3, 'رأس المال', ['opening' => -100000]),
                $this->account(5, 'إيرادات المبيعات', ['period' => [0, 1000000]]),
                $this->account(6, 'تكلفة المشتريات', ['period' => [400000, 0]]),
            ])]);
        $run = ClassificationRun::where('company_id', $company->id)->first();
        $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $run->id, 'company_id' => $company->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])
            ->assertCreated();

        return [$user, $company, $requests];
    }

    private function materialityChoice(): array
    {
        return ['year' => 2025, 'percents' => ['total_assets' => 1, 'gross_profit' => 2, 'profit_before_zakat' => 10, 'net_profit' => 10, 'revenue' => 1, 'total_liabilities' => 1,
            'total_equity' => 2], 'bases' => ['total_assets', 'profit_before_zakat', 'revenue'], 'choice' => 'revenue', 'performance_percent' => 50, 'trivial_percent' => 5];
    }

    private function book(array $rows, string $name): UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'book').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, $name, null, null, true);
    }

    public function test_engagement_steps_are_locked_until_what_they_rest_on_is_done(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->officeClient();
        config(['engagement.enforce_locks' => true]);
        foreach (['risks', 'materiality', 'procedures', 'sampling', 'adjustments', 'completion', 'release'] as $step) {
            $locked = $this->expect("GET /api/v1/clients/{id}/{$step}", 423, 'GET', "/api/v1/clients/{$company->id}/{$step}?year=2025");
            $this->assertSame($step, $locked['step_key']);
            $this->assertNotEmpty($locked['blockers'], $step);
        }
    }

    public function test_risks_and_materiality(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->engagementClient();
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();

        // Materiality: the working paper, the choice, its approval.
        $this->expect('PUT /api/v1/clients/{id}/materiality', 422, 'PUT', "{$base}/materiality", ['year' => 2025, 'bases' => []]);
        $this->expect('PUT /api/v1/clients/{id}/materiality', 404, 'PUT', "{$unknown}/materiality", $this->materialityChoice());
        $paper = $this->expect('PUT /api/v1/clients/{id}/materiality', 200, 'PUT', "{$base}/materiality", $this->materialityChoice());
        $this->assertEquals(10000, $paper['materiality']['overall']);
        $this->assertEquals(5000, $paper['materiality']['performance']);
        $this->assertSame(10000.0, (float) $this->expect('GET /api/v1/clients/{id}/materiality', 200, 'GET', "{$base}/materiality?year=2025")['materiality']['overall_rounded']);
        $this->expect('GET /api/v1/clients/{id}/materiality', 404, 'GET', "{$unknown}/materiality");
        $this->expect('GET /api/v1/clients/{id}/materiality', 422, 'GET', "{$base}/materiality?source=guess");
        $refused = $this->expect('POST /api/v1/clients/{id}/materiality/approve', 422, 'POST', "{$base}/materiality/approve", ['year' => 2025]);
        $this->assertArrayHasKey('approve', $refused['errors']);   // the rationale is required
        $this->expect('POST /api/v1/clients/{id}/materiality/approve', 404, 'POST', "{$unknown}/materiality/approve", ['year' => 2025]);
        $v = $this->expect('POST /api/v1/clients/{id}/materiality/approve', 201, 'POST', "{$base}/materiality/approve", ['year' => 2025, 'rationale' => 'الإيرادات']);
        $this->assertSame([1, 10000.0, 5000.0], [$v['version'], (float) $v['overall'], (float) $v['performance']]);

        // Risks: suggested from the figures, typed, accepted, deleted.
        $suggested = $this->expect('POST /api/v1/clients/{id}/risks/suggest', 200, 'POST', "{$base}/risks/suggest", ['year' => 2025]);
        $this->assertSame($suggested['added'], count($suggested['risks']));
        $this->expect('POST /api/v1/clients/{id}/risks/suggest', 404, 'POST', "{$unknown}/risks/suggest", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/risks/suggest', 422, 'POST', "{$base}/risks/suggest", []);
        $risk = $this->expect('POST /api/v1/clients/{id}/risks', 201, 'POST', "{$base}/risks", ['year' => 2025, 'area' => 'revenue', 'description' => 'الاعتراف بالإيراد قبل استحقاقه',
            'assertions' => ['occurrence'], 'likelihood' => 2, 'magnitude' => 2, 'is_fraud' => true]);
        $this->assertSame(['medium', true, 'accepted'], [$risk['inherent_rating'], $risk['is_significant'], $risk['status']]);
        $this->expect('POST /api/v1/clients/{id}/risks', 404, 'POST', "{$unknown}/risks", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/risks', 422, 'POST', "{$base}/risks", ['year' => 2025, 'area' => 'nowhere']);
        $register = $this->expect('GET /api/v1/clients/{id}/risks', 200, 'GET', "{$base}/risks?year=2025");
        $this->assertContains($risk['id'], $register['unanswered']);   // significant, no test of details yet
        $this->expect('GET /api/v1/clients/{id}/risks', 404, 'GET', "{$unknown}/risks");
        $this->expect('GET /api/v1/clients/{id}/risks', 422, 'GET', "{$base}/risks?year=1900");
        $this->assertSame('dismissed', $this->expect('PUT /api/v1/clients/{id}/risks/{risk}', 200, 'PUT', "{$base}/risks/{$risk['id']}", ['status' => 'dismissed'])['status']);
        $this->expect('PUT /api/v1/clients/{id}/risks/{risk}', 404, 'PUT', "{$base}/risks/999999", ['status' => 'accepted']);
        $this->expect('PUT /api/v1/clients/{id}/risks/{risk}', 422, 'PUT', "{$base}/risks/{$risk['id']}", ['status' => 'maybe']);
        $this->send('DELETE', "{$base}/risks/{$risk['id']}");
        $r = $this->send('DELETE', "{$base}/risks/{$risk['id']}");
        $this->assertSame(404, $r['status']);
        $this->assertSame([], OpenApiContract::get()->problems('DELETE /api/v1/clients/{id}/risks/{risk}', 404, $r['type'], $r['body']));
        $made = $this->expect('POST /api/v1/clients/{id}/risks', 201, 'POST', "{$base}/risks", ['year' => 2025, 'area' => 'cash', 'description' => 'نقدية', 'likelihood' => 1, 'magnitude' => 1]);
        $r = $this->send('DELETE', "{$base}/risks/{$made['id']}");
        $this->assertSame(204, $r['status']);
        $this->assertSame([], OpenApiContract::get()->problems('DELETE /api/v1/clients/{id}/risks/{risk}', 204, $r['type'], $r['body']));
    }

    public function test_audit_program_and_samples(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->engagementClient();
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();
        $this->putJson("{$base}/materiality", $this->materialityChoice())->assertOk();
        $this->postJson("{$base}/materiality/approve", ['year' => 2025, 'rationale' => 'الإيرادات'])->assertCreated();

        // The audit program.
        $program = $this->expect('GET /api/v1/clients/{id}/procedures', 200, 'GET', "{$base}/procedures?year=2025");
        $cash = collect($program['areas'])->firstWhere('key', 'cash');
        $code = $cash['items'][0]['code'];
        $this->expect('GET /api/v1/clients/{id}/procedures', 404, 'GET', "{$unknown}/procedures");
        $this->expect('GET /api/v1/clients/{id}/procedures', 422, 'GET', "{$base}/procedures?year=1");
        $saved = $this->expect('PUT /api/v1/clients/{id}/procedures/{area}', 200, 'PUT', "{$base}/procedures/cash", ['year' => 2025, 'status' => [$code => 'done'], 'ref' => [$code => 'A-1']]);
        $this->assertSame([true, 'done'], [$saved['changed'], $saved['area']['items'][0]['status']]);
        $this->expect('PUT /api/v1/clients/{id}/procedures/{area}', 404, 'PUT', "{$base}/procedures/nowhere", ['year' => 2025]);
        $this->expect('PUT /api/v1/clients/{id}/procedures/{area}', 422, 'PUT', "{$base}/procedures/cash", ['status' => [$code => 'maybe']]);
        $added = $this->expect('POST /api/v1/clients/{id}/procedures/{area}/procedures', 201, 'POST', "{$base}/procedures/cash/procedures", ['year' => 2025, 'text' => 'مطابقة كشف البنك', 'type' => 'detail']);
        $this->assertSame($added['id'], collect($added['area']['items'])->last()['code']);
        $this->expect('POST /api/v1/clients/{id}/procedures/{area}/procedures', 404, 'POST', "{$base}/procedures/nowhere/procedures", ['year' => 2025, 'text' => 'x', 'type' => 'detail']);
        $this->expect('POST /api/v1/clients/{id}/procedures/{area}/procedures', 422, 'POST', "{$base}/procedures/cash/procedures", ['year' => 2025]);
        foreach ([[204, "{$base}/procedures/cash/procedures/{$added['id']}?year=2025"], [404, "{$base}/procedures/cash/procedures/{$added['id']}?year=2025"],
            [422, "{$base}/procedures/cash/procedures/{$added['id']}"]] as [$status, $uri]) {
            $r = $this->send('DELETE', $uri);
            $this->assertSame($status, $r['status'], $uri);
            $this->assertSame([], OpenApiContract::get()->problems('DELETE /api/v1/clients/{id}/procedures/{area}/procedures/{procedure}', $status, $r['type'], $r['body']));
        }
        $this->putJson("{$base}/procedures/acceptance", ['year' => 2025, 'na' => true, 'na_reason' => 'عميل مستمر'])->assertOk();
        $signed = $this->expect('POST /api/v1/clients/{id}/procedures/{area}/sign', 200, 'POST', "{$base}/procedures/acceptance/sign", ['year' => 2025, 'role' => 'prepared']);
        $this->assertSame('سارة', $signed['area']['prepared']['name']);
        $this->expect('POST /api/v1/clients/{id}/procedures/{area}/sign', 422, 'POST', "{$base}/procedures/acceptance/sign", ['year' => 2025, 'role' => 'reviewed']);   // the same person
        $this->expect('POST /api/v1/clients/{id}/procedures/{area}/sign', 404, 'POST', "{$base}/procedures/nowhere/sign", ['year' => 2025, 'role' => 'prepared']);
        $this->expect('GET /api/v1/clients/{id}/procedures/export', 200, 'GET', "{$base}/procedures/export?year=2025&area=cash");
        $this->expect('GET /api/v1/clients/{id}/procedures/export', 404, 'GET', "{$unknown}/procedures/export");
        $this->expect('GET /api/v1/clients/{id}/procedures/export', 422, 'GET', "{$base}/procedures/export?area=nowhere");

        // The samples: the sales list, a sample, its results, its working paper.
        $rows = [['تقرير المبيعات'], ['رقم الفاتورة', 'التاريخ', 'العميل', 'المبلغ قبل الضريبة']];
        foreach (range(1, 100) as $i) {
            $rows[] = ["INV-{$i}", '10/03/2025', "عميل {$i}", $i === 1 ? 60000 : 1000 + ($i % 7) * 100];
        }
        $this->expect('POST /api/v1/clients/{id}/sampling/sales', 422, 'POST', "{$base}/sampling/sales", null, [], ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/sampling/sales', 404, 'POST', "{$unknown}/sampling/sales", null, ['file' => $this->book($rows, 'مبيعات.xlsx')], ['year' => 2025]);
        $read = $this->expect('POST /api/v1/clients/{id}/sampling/sales', 200, 'POST', "{$base}/sampling/sales", null, ['file' => $this->book($rows, 'مبيعات.xlsx')], ['year' => 2025]);
        $this->assertSame(100, $read['read']);
        $state = $this->expect('GET /api/v1/clients/{id}/sampling', 200, 'GET', "{$base}/sampling?year=2025");
        $this->assertSame(100, $state['sales']['rows']);
        $this->expect('GET /api/v1/clients/{id}/sampling', 404, 'GET', "{$unknown}/sampling");
        $this->expect('GET /api/v1/clients/{id}/sampling', 422, 'GET', "{$base}/sampling?year=1");
        $draw = ['year' => 2025, 'account' => $state['accounts'][0]['key'], 'method' => 'mus', 'assurance' => 'moderate', 'cap_decision' => 'full'];
        $sample = $this->expect('POST /api/v1/clients/{id}/sampling/samples', 201, 'POST', "{$base}/sampling/samples", $draw);
        $this->assertSame('s1', $sample['id']);
        $this->expect('POST /api/v1/clients/{id}/sampling/samples', 404, 'POST', "{$unknown}/sampling/samples", $draw);
        $this->expect('POST /api/v1/clients/{id}/sampling/samples', 422, 'POST', "{$base}/sampling/samples", ['method' => 'guess'] + $draw);
        // Targeted testing, the rest left untested: refused without a justification, kept with it.
        $targeted = ['year' => 2025, 'account' => $state['accounts'][0]['key'], 'method' => 'targeted', 'assurance' => 'moderate',
            'threshold_type' => 'amount', 'threshold_value' => 1500, 'remainder' => 'none'];
        $this->expect('POST /api/v1/clients/{id}/sampling/samples', 422, 'POST', "{$base}/sampling/samples", $targeted);
        $t = $this->expect('POST /api/v1/clients/{id}/sampling/samples', 201, 'POST', "{$base}/sampling/samples", $targeted + ['remainder_justification' => 'الباقي بنود صغيرة متجانسة ومخاطرها منخفضة']);
        $this->assertSame(['none', 'الباقي بنود صغيرة متجانسة ومخاطرها منخفضة'], [$t['targeted']['remainder'], $t['targeted']['justification']]);
        $this->deleteJson("{$base}/sampling/samples/{$t['id']}?year=2025")->assertNoContent();
        $index = (string) $sample['selected'][0]['index'];
        $done = $this->expect('PUT /api/v1/clients/{id}/sampling/samples/{sample}/results', 200, 'PUT', "{$base}/sampling/samples/s1/results", ['year' => 2025, 'audited' => [$index => 0], 'note' => [$index => 'لا فاتورة']]);
        $this->assertArrayHasKey($index, $done['results']);
        $this->expect('PUT /api/v1/clients/{id}/sampling/samples/{sample}/results', 404, 'PUT', "{$base}/sampling/samples/s9/results", ['year' => 2025]);
        $this->expect('PUT /api/v1/clients/{id}/sampling/samples/{sample}/results', 422, 'PUT', "{$base}/sampling/samples/s1/results", ['audited' => [$index => 'x']]);
        $this->expect('GET /api/v1/clients/{id}/sampling/samples/{sample}/export', 200, 'GET', "{$base}/sampling/samples/s1/export?year=2025");
        $this->expect('GET /api/v1/clients/{id}/sampling/samples/{sample}/export', 404, 'GET', "{$base}/sampling/samples/s9/export?year=2025");
        $this->expect('GET /api/v1/clients/{id}/sampling/samples/{sample}/export', 422, 'GET', "{$base}/sampling/samples/s1/export?year=1");
        foreach ([[422, "{$base}/sampling/samples/s1"], [204, "{$base}/sampling/samples/s1?year=2025"], [404, "{$base}/sampling/samples/s1?year=2025"]] as [$status, $uri]) {
            $r = $this->send('DELETE', $uri);
            $this->assertSame($status, $r['status'], $uri);
            $this->assertSame([], OpenApiContract::get()->problems('DELETE /api/v1/clients/{id}/sampling/samples/{sample}', $status, $r['type'], $r['body']));
        }
    }

    public function test_adjustments_and_misstatements(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->engagementClient();
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();

        $entry = ['year' => 2025, 'description' => 'تسوية', 'type' => 'adjusting', 'lines' => [['row' => 6, 'debit' => 500], ['row' => 2, 'credit' => 500]]];
        $made = $this->expect('POST /api/v1/clients/{id}/adjustments/entries', 201, 'POST', "{$base}/adjustments/entries", $entry);
        $this->assertSame([1, 'proposed', 500.0], [$made['number'], $made['status'], (float) $made['total']]);
        $this->expect('POST /api/v1/clients/{id}/adjustments/entries', 404, 'POST', "{$unknown}/adjustments/entries", $entry);
        $unbalanced = $this->expect('POST /api/v1/clients/{id}/adjustments/entries', 422, 'POST', "{$base}/adjustments/entries", ['lines' => [['row' => 6, 'debit' => 500], ['row' => 2, 'credit' => 400]]] + $entry);
        $this->assertArrayHasKey('lines', $unbalanced['errors']);
        $this->assertSame('accepted', $this->expect('POST /api/v1/clients/{id}/adjustments/entries/{entry}/move', 200, 'POST', "{$base}/adjustments/entries/{$made['id']}/move", ['action' => 'accept'])['status']);
        $this->expect('POST /api/v1/clients/{id}/adjustments/entries/{entry}/move', 422, 'POST', "{$base}/adjustments/entries/{$made['id']}/move", ['action' => 'reopen']);
        $this->expect('POST /api/v1/clients/{id}/adjustments/entries/{entry}/move', 404, 'POST', "{$base}/adjustments/entries/999999/move", ['action' => 'accept']);

        $names = array_column($this->getJson("{$base}/adjustments?year=2025")->json('accounts'), 'name', 'row');
        $file = $this->book([['رقم القيد', 'اسم الحساب', 'مدين', 'دائن', 'البيان'], [7, $names[6], 100, 0, 'قيد مستورد'], [7, $names[2], 0, 100, 'قيد مستورد']], 'قيود.xlsx');
        $imported = $this->expect('POST /api/v1/clients/{id}/adjustments/entries/import', 200, 'POST', "{$base}/adjustments/entries/import", null, ['file' => $file], ['year' => 2025]);
        $this->assertCount(1, $imported['saved'], json_encode($imported['refused'], JSON_UNESCAPED_UNICODE));
        $this->expect('POST /api/v1/clients/{id}/adjustments/entries/import', 404, 'POST', "{$unknown}/adjustments/entries/import", null, ['file' => $file], ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/adjustments/entries/import', 422, 'POST', "{$base}/adjustments/entries/import", null, [], ['year' => 2025]);

        $m = ['year' => 2025, 'kind' => 'judgmental', 'description' => 'مخصص أقل من اللازم', 'amount' => 12000, 'effect_assets' => -12000, 'effect_pl' => -12000];
        $row = $this->expect('POST /api/v1/clients/{id}/misstatements', 201, 'POST', "{$base}/misstatements", $m);
        $this->assertSame([true, false], [$row['editable'], $row['corrected']]);
        $this->expect('POST /api/v1/clients/{id}/misstatements', 404, 'POST', "{$unknown}/misstatements", $m);
        $this->expect('POST /api/v1/clients/{id}/misstatements', 422, 'POST', "{$base}/misstatements", ['kind' => 'guess'] + $m);
        $this->assertTrue($this->expect('PUT /api/v1/clients/{id}/misstatements/{misstatement}', 200, 'PUT', "{$base}/misstatements/{$row['id']}", ['corrected' => true])['corrected']);
        $this->expect('PUT /api/v1/clients/{id}/misstatements/{misstatement}', 404, 'PUT', "{$base}/misstatements/999999", ['corrected' => true]);
        $this->expect('PUT /api/v1/clients/{id}/misstatements/{misstatement}', 422, 'PUT', "{$base}/misstatements/{$row['id']}", ['amount' => 'x'] + $m);

        $all = $this->expect('GET /api/v1/clients/{id}/adjustments', 200, 'GET', "{$base}/adjustments?year=2025");
        $this->assertSame([2, 1], [count($all['entries']), count($all['misstatements'])]);
        $this->expect('GET /api/v1/clients/{id}/adjustments', 404, 'GET', "{$unknown}/adjustments");
        $this->expect('GET /api/v1/clients/{id}/adjustments', 422, 'GET', "{$base}/adjustments?year=1");
        foreach ([204, 404] as $status) {
            $r = $this->send('DELETE', "{$base}/misstatements/{$row['id']}");
            $this->assertSame($status, $r['status']);
            $this->assertSame([], OpenApiContract::get()->problems('DELETE /api/v1/clients/{id}/misstatements/{misstatement}', $status, $r['type'], $r['body']));
        }
    }

    /** 2026-12-07: the planning papers and the manager's and partner's home. */
    public function test_planning_papers_and_dashboards(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [, $company] = $this->engagementClient();
        config(['engagement.enforce_locks' => true]);
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();

        $u = $this->expect('GET /api/v1/clients/{id}/understanding', 200, 'GET', "{$base}/understanding?year=2025");
        $this->expect('GET /api/v1/clients/{id}/understanding', 404, 'GET', "{$unknown}/understanding");
        $this->expect('GET /api/v1/clients/{id}/understanding', 422, 'GET', "{$base}/understanding?year=1");
        $body = ['year' => 2025, 'nature' => $u['fields']['nature']['value'], 'policies_assessment' => 'appropriate'];
        $this->assertTrue($this->expect('PUT /api/v1/clients/{id}/understanding', 200, 'PUT', "{$base}/understanding", $body)['fields']['nature']['saved']);
        $this->expect('PUT /api/v1/clients/{id}/understanding', 404, 'PUT', "{$unknown}/understanding", $body);
        $this->expect('PUT /api/v1/clients/{id}/understanding', 422, 'PUT', "{$base}/understanding", ['policies_assessment' => 'maybe'] + $body);

        $c = $this->expect('GET /api/v1/clients/{id}/controls', 200, 'GET', "{$base}/controls?year=2025");
        $this->expect('GET /api/v1/clients/{id}/controls', 404, 'GET', "{$unknown}/controls");
        $this->expect('GET /api/v1/clients/{id}/controls', 422, 'GET', "{$base}/controls?year=1");
        $controls = ['year' => 2025, 'answers' => ['E1' => ['answer' => 'no', 'how' => 'استفسار']], 'approach' => 'substantive',
            'weaknesses' => [['source' => 'E1', 'component' => 'environment', 'text' => $c['components'][0]['questions'][0]['weakness'], 'severity' => 'other', 'in_letter' => true]]];
        $this->assertSame('w1', $this->expect('PUT /api/v1/clients/{id}/controls', 200, 'PUT', "{$base}/controls", $controls)['weaknesses'][0]['id']);
        $this->expect('PUT /api/v1/clients/{id}/controls', 404, 'PUT', "{$unknown}/controls", $controls);
        $this->expect('PUT /api/v1/clients/{id}/controls', 422, 'PUT', "{$base}/controls", ['approach' => 'trust'] + $controls);
        $this->expect('GET /api/v1/clients/{id}/controls/letter', 200, 'GET', "{$base}/controls/letter?year=2025");
        $this->expect('GET /api/v1/clients/{id}/controls/letter', 404, 'GET', "{$unknown}/controls/letter");

        // The memo waits for the materiality approved.
        $memo = ['year' => 2025, 'strategy' => 'منهج أساسي.', 'dates' => ['fieldwork_start' => '2026-02-01', 'fieldwork_end' => '2026-03-15', 'report_deadline' => '2026-04-30']];
        $this->expect('GET /api/v1/clients/{id}/planning-memo', 423, 'GET', "{$base}/planning-memo?year=2025");
        $this->expect('PUT /api/v1/clients/{id}/planning-memo', 423, 'PUT', "{$base}/planning-memo", $memo);
        $this->expect('GET /api/v1/clients/{id}/planning-memo/export', 423, 'GET', "{$base}/planning-memo/export?year=2025");
        $this->expect('PUT /api/v1/clients/{id}/materiality', 200, 'PUT', "{$base}/materiality", $this->materialityChoice());
        $this->expect('POST /api/v1/clients/{id}/materiality/approve', 201, 'POST', "{$base}/materiality/approve", ['year' => 2025, 'rationale' => 'الإيرادات']);
        $this->assertEquals(10000, $this->expect('GET /api/v1/clients/{id}/planning-memo', 200, 'GET', "{$base}/planning-memo?year=2025")['materiality']['overall']);
        $this->expect('GET /api/v1/clients/{id}/planning-memo', 404, 'GET', "{$unknown}/planning-memo");
        $this->expect('GET /api/v1/clients/{id}/planning-memo', 422, 'GET', "{$base}/planning-memo?year=1");
        $this->assertTrue($this->expect('PUT /api/v1/clients/{id}/planning-memo', 200, 'PUT', "{$base}/planning-memo", $memo)['complete']);
        $this->expect('PUT /api/v1/clients/{id}/planning-memo', 404, 'PUT', "{$unknown}/planning-memo", $memo);
        $this->expect('PUT /api/v1/clients/{id}/planning-memo', 422, 'PUT', "{$base}/planning-memo", ['dates' => ['fieldwork_start' => '1 Feb']] + $memo);
        $this->expect('GET /api/v1/clients/{id}/planning-memo/export', 200, 'GET', "{$base}/planning-memo/export?year=2025");
        $this->expect('GET /api/v1/clients/{id}/planning-memo/export', 404, 'GET', "{$unknown}/planning-memo/export");

        $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/sign', 200, 'POST', "{$base}/engagement/steps/planning_memo/sign", ['year' => 2025, 'role' => 'prepared']);
        $this->assertSame('planning_memo', $this->expect('GET /api/v1/dashboard/{view}', 200, 'GET', '/api/v1/dashboard/manager')['to_review'][0]['steps'][0]['step_key']);
        $this->assertSame(1, array_sum(array_column($this->expect('GET /api/v1/dashboard/{view}', 200, 'GET', '/api/v1/dashboard/partner?mine=0')['by_phase'], 'files')));
        $this->expect('GET /api/v1/dashboard/{view}', 404, 'GET', '/api/v1/dashboard/boss');
    }

    /** 2026-12-08: the acceptance and independence, the journal entries, the partner's review, the closure and the audit trail. */
    public function test_closing_papers(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->engagementClient();
        config(['engagement.enforce_locks' => true]);
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();
        $level = fn (string $l) => tap(\App\Models\Role::where('sign_level', $l)->sole(), fn ($r) => $r->syncPermissions(\App\Models\Role::catalogue()));
        $auditor = \App\Models\User::create(['office_id' => $company->office_id, 'name' => 'علي', 'username' => 'ali', 'password' => 'secret123',
            'role_id' => $level('prepared')->id, 'status' => \App\Models\User::ACTIVE]);

        // The acceptance: the declaration is the team's (none yet), then the signed-in user's own.
        $this->expect('GET /api/v1/clients/{id}/acceptance-review', 200, 'GET', "{$base}/acceptance-review?year=2025");
        $this->expect('GET /api/v1/clients/{id}/acceptance-review', 404, 'GET', "{$unknown}/acceptance-review");
        $this->expect('GET /api/v1/clients/{id}/acceptance-review', 422, 'GET', "{$base}/acceptance-review?year=1");
        $acc = ['year' => 2025, 'answers' => ['Q1' => ['answer' => 'no']], 'decision' => 'accept', 'eqr' => ['required' => false]];
        $this->assertSame('low', $this->expect('PUT /api/v1/clients/{id}/acceptance-review', 200, 'PUT', "{$base}/acceptance-review", $acc)['risk']);
        $this->expect('PUT /api/v1/clients/{id}/acceptance-review', 404, 'PUT', "{$unknown}/acceptance-review", $acc);
        $this->expect('PUT /api/v1/clients/{id}/acceptance-review', 422, 'PUT', "{$base}/acceptance-review", ['decision' => 'maybe'] + $acc);
        $this->expect('POST /api/v1/clients/{id}/acceptance-review/declaration', 422, 'POST', "{$base}/acceptance-review/declaration", ['year' => 2025, 'independent' => true]);
        $this->expect('PUT /api/v1/clients/{id}/team', 200, 'PUT', "{$base}/team", ['members' => [['user_id' => $user->id, 'team_role' => 'preparer']]]);
        $this->assertTrue($this->expect('POST /api/v1/clients/{id}/acceptance-review/declaration', 200, 'POST', "{$base}/acceptance-review/declaration",
            ['year' => 2025, 'independent' => true])['declarations'][0]['declared']);
        $this->expect('POST /api/v1/clients/{id}/acceptance-review/declaration', 404, 'POST', "{$unknown}/acceptance-review/declaration", ['year' => 2025, 'independent' => true]);

        // The journal entries.
        $this->expect('GET /api/v1/clients/{id}/journals', 200, 'GET', "{$base}/journals?year=2025");
        $this->expect('GET /api/v1/clients/{id}/journals', 404, 'GET', "{$unknown}/journals");
        $this->expect('GET /api/v1/clients/{id}/journals', 422, 'GET', "{$base}/journals?year=1");
        $this->expect('POST /api/v1/clients/{id}/journals', 422, 'POST', "{$base}/journals", null, [], ['year' => 2025, 'source' => 'statements']);
        $journal = $this->book([['التاريخ', 'رقم القيد', 'رقم الحساب', 'البيان', 'مدين', 'دائن'], ['2025-12-31', '7', '2', 'تسوية', 50000, 0], ['2025-12-31', '7', '5', 'تسوية', 0, 50000]], 'journal.xlsx');
        $j = $this->expect('POST /api/v1/clients/{id}/journals', 201, 'POST', "{$base}/journals", null, ['file' => $journal], ['year' => 2025, 'source' => 'file']);
        $this->expect('POST /api/v1/clients/{id}/journals', 404, 'POST', "{$unknown}/journals", null, ['file' => $journal], ['year' => 2025, 'source' => 'file']);
        $key = $j['selected'][0]['key'];
        $save = ['year' => 2025, 'results' => [$key => ['result' => 'ok', 'note' => 'مؤيد']], 'conclusion' => 'لا مؤشرات.'];
        $this->assertTrue($this->expect('PUT /api/v1/clients/{id}/journals', 200, 'PUT', "{$base}/journals", $save)['status']['complete']);
        $this->expect('PUT /api/v1/clients/{id}/journals', 404, 'PUT', "{$unknown}/journals", $save);
        $this->expect('PUT /api/v1/clients/{id}/journals', 422, 'PUT', "{$base}/journals", ['results' => [$key => ['result' => 'maybe']]] + $save);
        $this->assertCount(1, $this->expect('GET /api/v1/clients/{id}/journals/search', 200, 'GET', "{$base}/journals/search?year=2025&q=7")['entries']);
        $this->expect('GET /api/v1/clients/{id}/journals/search', 404, 'GET', "{$unknown}/journals/search?q=7");
        $this->expect('GET /api/v1/clients/{id}/journals/search', 422, 'GET', "{$base}/journals/search?year=2025");

        // The partner's review: locked until the completion is done.
        $this->expect('GET /api/v1/clients/{id}/partner-review', 423, 'GET', "{$base}/partner-review?year=2025");
        $this->expect('POST /api/v1/clients/{id}/partner-review/conclude', 423, 'POST', "{$base}/partner-review/conclude", ['year' => 2025]);
        config(['engagement.enforce_locks' => false]);
        $p = $this->expect('GET /api/v1/clients/{id}/partner-review', 200, 'GET', "{$base}/partner-review?year=2025");
        $this->expect('GET /api/v1/clients/{id}/partner-review', 404, 'GET', "{$unknown}/partner-review");
        $this->expect('GET /api/v1/clients/{id}/partner-review', 422, 'GET', "{$base}/partner-review?year=1");
        $seen = ['year' => 2025, 'matters' => array_fill_keys(array_column($p['matters'], 'key'), ['seen' => true])];
        $this->expect('PUT /api/v1/clients/{id}/partner-review', 200, 'PUT', "{$base}/partner-review", $seen);
        $this->expect('PUT /api/v1/clients/{id}/partner-review', 404, 'PUT', "{$unknown}/partner-review", $seen);
        $this->expect('PUT /api/v1/clients/{id}/partner-review', 422, 'PUT', "{$base}/partner-review", ['year' => 2025]);
        $ask = ['year' => 2025, 'text' => 'هل تم تأكيد رصيد البنك؟'];
        $qid = $this->expect('POST /api/v1/clients/{id}/partner-review/questions', 201, 'POST', "{$base}/partner-review/questions", $ask)['questions'][0]['id'];
        $this->expect('POST /api/v1/clients/{id}/partner-review/questions', 404, 'POST', "{$unknown}/partner-review/questions", $ask);
        $this->expect('POST /api/v1/clients/{id}/partner-review/questions', 422, 'POST', "{$base}/partner-review/questions", ['year' => 2025]);
        $this->expect('PUT /api/v1/clients/{id}/partner-review/questions/{question}', 422, 'PUT', "{$base}/partner-review/questions/{$qid}", ['year' => 2025, 'status' => 'closed']);
        $this->expect('PUT /api/v1/clients/{id}/partner-review/questions/{question}', 200, 'PUT', "{$base}/partner-review/questions/{$qid}", ['year' => 2025, 'answer' => 'نعم']);
        $this->expect('PUT /api/v1/clients/{id}/partner-review/questions/{question}', 404, 'PUT', "{$base}/partner-review/questions/99", ['year' => 2025, 'answer' => 'نعم']);
        $this->expect('POST /api/v1/clients/{id}/partner-review/conclude', 422, 'POST', "{$base}/partner-review/conclude", ['year' => 2025]);
        $this->expect('PUT /api/v1/clients/{id}/partner-review/questions/{question}', 200, 'PUT', "{$base}/partner-review/questions/{$qid}", ['year' => 2025, 'status' => 'closed']);
        $this->assertTrue($this->expect('POST /api/v1/clients/{id}/partner-review/conclude', 200, 'POST', "{$base}/partner-review/conclude", ['year' => 2025])['status']['complete']);
        $this->expect('POST /api/v1/clients/{id}/partner-review/conclude', 404, 'POST', "{$unknown}/partner-review/conclude", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/partner-review/eqr', 403, 'POST', "{$base}/partner-review/eqr", ['year' => 2025, 'cleared' => true]);   // no quality review on this file
        $this->expect('POST /api/v1/clients/{id}/partner-review/eqr', 404, 'POST', "{$unknown}/partner-review/eqr", ['year' => 2025, 'cleared' => true]);
        $this->expect('POST /api/v1/clients/{id}/partner-review/eqr', 422, 'POST', "{$base}/partner-review/eqr", ['year' => 2025]);
        // With a quality reviewer: the administrator may clear it.
        $partner = \App\Models\User::create(['office_id' => $company->office_id, 'name' => 'عمر', 'username' => 'omar', 'password' => 'secret123',
            'role_id' => $level('approved')->id, 'status' => \App\Models\User::ACTIVE]);
        $this->expect('PUT /api/v1/clients/{id}/acceptance-review', 200, 'PUT', "{$base}/acceptance-review", ['eqr' => ['required' => true, 'user_id' => $partner->id]] + $acc);
        $this->expect('POST /api/v1/clients/{id}/partner-review/eqr', 200, 'POST', "{$base}/partner-review/eqr", ['year' => 2025, 'cleared' => true]);

        // The closure, and the audit trail.
        $c = $this->expect('GET /api/v1/clients/{id}/closure', 200, 'GET', "{$base}/closure?year=2025");
        $this->assertFalse($c['ready']);
        $this->expect('GET /api/v1/clients/{id}/closure', 404, 'GET', "{$unknown}/closure");
        $this->expect('GET /api/v1/clients/{id}/closure', 422, 'GET', "{$base}/closure?year=1");
        $this->expect('POST /api/v1/clients/{id}/closure', 422, 'POST', "{$base}/closure", ['year' => 2025]);
        $this->expect('POST /api/v1/clients/{id}/closure', 404, 'POST', "{$unknown}/closure", ['year' => 2025]);
        $amend = ['year' => 2025, 'reason' => 'مستند لاحق', 'description' => 'مصادقة البنك'];
        $this->expect('POST /api/v1/clients/{id}/closure/amendments', 422, 'POST', "{$base}/closure/amendments", $amend);   // not closed
        $this->expect('POST /api/v1/clients/{id}/closure/amendments', 404, 'POST', "{$unknown}/closure/amendments", $amend);
        $this->actingAs($auditor);
        $this->expect('PUT /api/v1/clients/{id}/partner-review', 403, 'PUT', "{$base}/partner-review", $seen);
        $this->expect('POST /api/v1/clients/{id}/partner-review/questions', 403, 'POST', "{$base}/partner-review/questions", $ask);
        $this->expect('POST /api/v1/clients/{id}/closure', 403, 'POST', "{$base}/closure", ['year' => 2025]);
        $this->actingAs($user);
        $plan = \App\Models\AuditPlan::of($company, 2025);
        $plan->closure = ['closed_at' => now()->toIso8601String(), 'closed_name' => 'سارة', 'amendments' => []];
        $plan->save();
        $this->expect('POST /api/v1/clients/{id}/closure', 200, 'POST', "{$base}/closure", ['year' => 2025]);   // closed already: answered as it is
        $this->assertCount(1, $this->expect('POST /api/v1/clients/{id}/closure/amendments', 201, 'POST', "{$base}/closure/amendments", $amend)['amendments']);
        $this->assertNotEmpty($this->expect('GET /api/v1/clients/{id}/audit-trail', 200, 'GET', "{$base}/audit-trail?year=2025")['data']);
        $this->expect('GET /api/v1/clients/{id}/audit-trail', 404, 'GET', "{$unknown}/audit-trail");
        $this->expect('GET /api/v1/clients/{id}/audit-trail', 422, 'GET', "{$base}/audit-trail?year=1");
        $this->expect('GET /api/v1/clients/{id}/audit-trail/export', 200, 'GET', "{$base}/audit-trail/export?year=2025");
        $this->expect('GET /api/v1/clients/{id}/audit-trail/export', 404, 'GET', "{$unknown}/audit-trail/export");

        // Not the file's partner: refused (after the closure, only the amendments are open).
        $this->actingAs($auditor);
        $this->expect('POST /api/v1/clients/{id}/closure/amendments', 403, 'POST', "{$base}/closure/amendments", $amend);
        $this->actingAs($user);
    }

    public function test_completion_release_sign_offs_and_review_notes(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->engagementClient();
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();

        // The reviewer's notes and the sign-offs.
        $note = $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/notes', 201, 'POST', "{$base}/engagement/steps/materiality/notes", ['year' => 2025, 'text' => 'وثّق المبرر']);
        $this->assertSame(['open', 'سارة'], [$note['status'], $note['raised_name']]);
        $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/notes', 404, 'POST', "{$base}/engagement/steps/nowhere/notes", ['year' => 2025, 'text' => 'x']);
        $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/notes', 422, 'POST', "{$base}/engagement/steps/materiality/notes", ['year' => 2025]);
        $this->assertSame('answered', $this->expect('POST /api/v1/clients/{id}/review-notes/{note}/{action}', 200, 'POST', "{$base}/review-notes/{$note['id']}/answer", ['response' => 'تم'])['status']);
        $this->expect('POST /api/v1/clients/{id}/review-notes/{note}/{action}', 404, 'POST', "{$base}/review-notes/999999/close");
        $this->expect('POST /api/v1/clients/{id}/review-notes/{note}/{action}', 422, 'POST', "{$base}/review-notes/{$note['id']}/answer", []);
        $this->assertCount(1, $this->expect('GET /api/v1/clients/{id}/review-notes', 200, 'GET', "{$base}/review-notes?year=2025&status=answered")['notes']);
        $this->expect('GET /api/v1/clients/{id}/review-notes', 404, 'GET', "{$unknown}/review-notes");
        $this->expect('GET /api/v1/clients/{id}/review-notes', 422, 'GET', "{$base}/review-notes?status=maybe");
        $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/sign', 422, 'POST', "{$base}/engagement/steps/risks/sign", ['year' => 2025, 'role' => 'reviewed']);   // not prepared
        $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/sign', 404, 'POST', "{$base}/engagement/steps/nowhere/sign", ['year' => 2025, 'role' => 'prepared']);
        $status = $this->expect('POST /api/v1/clients/{id}/engagement/steps/{step}/sign', 200, 'POST', "{$base}/engagement/steps/risks/sign", ['year' => 2025, 'role' => 'prepared', 'off' => true]);
        $this->assertSame('acceptance', $status['steps'][0]['step_key']);

        // The completion memo.
        $memo = ['year' => 2025, 'subsequent_events' => 'none', 'going_concern' => 'no_doubt', 'representations' => 'received', 'representations_date' => '2026-03-01'];
        $this->assertSame('no_doubt', $this->expect('PUT /api/v1/clients/{id}/completion', 200, 'PUT', "{$base}/completion", $memo)['completion']['going_concern']);
        $this->expect('PUT /api/v1/clients/{id}/completion', 404, 'PUT', "{$unknown}/completion", $memo);
        $this->expect('PUT /api/v1/clients/{id}/completion', 422, 'PUT', "{$base}/completion", ['going_concern' => 'maybe'] + $memo);
        $this->assertSame('received', $this->expect('GET /api/v1/clients/{id}/completion', 200, 'GET', "{$base}/completion?year=2025")['completion']['representations']);
        $this->expect('GET /api/v1/clients/{id}/completion', 404, 'GET', "{$unknown}/completion");
        $this->expect('GET /api/v1/clients/{id}/completion', 422, 'GET', "{$base}/completion?year=1");

        // The release, the auditor's report, the issue.
        $this->expect('PUT /api/v1/clients/{id}/release', 422, 'PUT', "{$base}/release", ['year' => 2025, 'opinion' => 'qualified']);   // no basis
        $this->expect('PUT /api/v1/clients/{id}/release', 404, 'PUT', "{$unknown}/release", ['year' => 2025, 'opinion' => 'unmodified']);
        $release = $this->expect('PUT /api/v1/clients/{id}/release', 200, 'PUT', "{$base}/release", ['year' => 2025, 'opinion' => 'qualified', 'basis' => 'لم نحضر الجرد.',
            'violations' => ['late_filing'], 'report_date' => '2026-03-15']);
        $this->assertSame(['qualified', ['late_filing'], null], [$release['report']['opinion'], $release['report']['violations'], $release['issued']]);
        $this->expect('GET /api/v1/clients/{id}/release', 200, 'GET', "{$base}/release?year=2025");
        $this->expect('GET /api/v1/clients/{id}/release', 404, 'GET', "{$unknown}/release");
        $this->expect('GET /api/v1/clients/{id}/release', 422, 'GET', "{$base}/release?year=1");
        $this->expect('GET /api/v1/clients/{id}/release/report', 200, 'GET', "{$base}/release/report?year=2025");
        $this->expect('GET /api/v1/clients/{id}/release/report', 404, 'GET', "{$unknown}/release/report");
        $this->expect('GET /api/v1/clients/{id}/release/report', 422, 'GET', "{$base}/release/report?year=1");
        $this->expect('POST /api/v1/clients/{id}/release/issue', 422, 'POST', "{$base}/release/issue", ['year' => 2025]);   // no partner's approval
        $this->expect('POST /api/v1/clients/{id}/release/issue', 404, 'POST', "{$unknown}/release/issue", ['year' => 2025]);
        // The partner approved and nothing blocks (the engagement's own rules are EngagementTest's): issued, then refused.
        $engagement = \Mockery::mock(app(Engagement::class));   // final: a proxy of the real one
        $engagement->shouldReceive('step')->andReturn(['signoffs' => ['approved' => ['valid' => true]], 'locked' => false]);
        $engagement->shouldReceive('blockersOf')->andReturn([]);
        $this->instance(Engagement::class, $engagement);
        $issued = $this->expect('POST /api/v1/clients/{id}/release/issue', 200, 'POST', "{$base}/release/issue", ['year' => 2025]);
        $this->assertSame('سارة', $issued['issued']['by']);
        $this->assertArrayHasKey('release', $this->expect('POST /api/v1/clients/{id}/release/issue', 422, 'POST', "{$base}/release/issue", ['year' => 2025])['errors']);
        $this->assertSame(422, $this->send('PUT', "{$base}/release", ['year' => 2025, 'opinion' => 'unmodified'])['status']);   // issued: kept as it was
    }

    public function test_letters_and_the_office_profile(): void
    {
        if ($this->live) {
            $this->markTestSkipped('Needs a saved office: kernel only.');
        }
        [$user, $company] = $this->engagementClient();
        $base = "/api/v1/clients/{$company->id}";
        $unknown = '/api/v1/clients/'.Str::uuid();

        // The office's details.
        $this->expect('PUT /api/v1/office/profile', 422, 'PUT', '/api/v1/office/profile', ['email' => 'not-an-email']);
        $p = $this->expect('PUT /api/v1/office/profile', 200, 'PUT', '/api/v1/office/profile', ['firm_name' => 'شركة المراجعون', 'license' => '1192', 'city' => 'الرياض',
            'address' => 'الرياض', 'partners' => [['name' => 'أحمد علي', 'license' => '866'], ['name' => '', 'license' => '1']]]);
        $this->assertSame([[['name' => 'أحمد علي', 'license' => '866']], 'محاسبون ومراجعون قانونيون'], [$p['profile']['partners'], $p['document']['firm_title']]);
        $this->assertSame('1192', $this->expect('GET /api/v1/office/profile', 200, 'GET', '/api/v1/office/profile')['profile']['license']);

        // The letters.
        $letters = $this->expect('GET /api/v1/clients/{id}/letters', 200, 'GET', "{$base}/letters?year=2025&date=2026-01-15");
        $this->assertSame([false, '2026-01-15'], [$letters['profile_missing'], $letters['date']]);
        $this->assertCount(count(config('letters.letters')), $letters['letters']);
        $this->expect('GET /api/v1/clients/{id}/letters', 404, 'GET', "{$unknown}/letters");
        $this->expect('GET /api/v1/clients/{id}/letters', 422, 'GET', "{$base}/letters?date=15/01/2026");
        $this->expect('GET /api/v1/clients/{id}/letters/{letter}/download', 200, 'GET', "{$base}/letters/engagement_terms/download?year=2025");
        $this->expect('GET /api/v1/clients/{id}/letters/{letter}/download', 404, 'GET', "{$base}/letters/nothing/download");
        $this->expect('GET /api/v1/clients/{id}/letters/{letter}/download', 422, 'GET', "{$base}/letters/engagement_terms/download?year=1");
        $this->expect('GET /api/v1/clients/{id}/letters/download', 200, 'GET', "{$base}/letters/download?year=2025");
        $this->expect('GET /api/v1/clients/{id}/letters/download', 404, 'GET', "{$unknown}/letters/download");
        $this->expect('GET /api/v1/clients/{id}/letters/download', 422, 'GET', "{$base}/letters/download?date=tomorrow");
        $request = DocumentRequest::create(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => 2025, 'section' => config('letters.section'), 'number' => 9,
            'title' => 'قرار التعيين', 'position' => 9, 'letter' => 'appointment']);
        $this->expect('GET /api/v1/clients/{id}/requests/{request}/letter', 200, 'GET', "{$base}/requests/{$request->id}/letter");
        $plain = DocumentRequest::where('company_id', $company->id)->whereNull('letter')->first();
        $this->expect('GET /api/v1/clients/{id}/requests/{request}/letter', 404, 'GET', "{$base}/requests/{$plain->id}/letter");

        // An administrator of no office.
        $admin = User::create(['office_id' => null, 'name' => 'مدير', 'username' => 'root', 'password' => 'secret123', 'role_id' => Role::where('is_admin', true)->value('id'), 'status' => User::ACTIVE]);
        $this->actingAs($admin);
        $this->expect('GET /api/v1/office/profile', 404, 'GET', '/api/v1/office/profile');
        $this->expect('PUT /api/v1/office/profile', 404, 'PUT', '/api/v1/office/profile', []);
    }
}
