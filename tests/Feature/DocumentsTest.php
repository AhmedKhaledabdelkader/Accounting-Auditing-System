<?php

namespace Tests\Feature;

use App\Models\AuditPlan;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\Documents\AuditorReport;
use App\Services\Documents\Docx;
use App\Services\Documents\EngagementFacts;
use App\Services\Documents\Letters;
use App\Services\Portal\Workspace;
use App\Support\Hijri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ClassifiedRows;
use Tests\TestCase;
use ZipArchive;

/**
 * The office's documents: the statutory letters filled for a client's year (a confirmation page per party, from the
 * classified trial balance) and sent with the requests, the office's profile they carry, and the auditor's report in its
 * four opinions (config/letters.php, config/auditor_report.php).
 */
class DocumentsTest extends TestCase
{
    use ClassifiedRows, RefreshDatabase;

    private Office $office;
    private User $sara;

    private function client(string $form = 'llc', array $articles = ['capital' => 100000, 'partners' => [['name' => 'أحمد علي', 'percentage' => 60], ['name' => 'سالم محمد', 'percentage' => 40]]]): Company
    {
        $this->office = Office::create(['name_ar' => 'مكتب المراجعة', 'code' => 'alpha', 'profile' => ['firm_name' => 'شركة المدققين', 'firm_title' => 'محاسبون ومراجعون قانونيون',
            'license' => '323/11/555', 'city' => 'الرياض', 'address' => 'ص.ب 1000 الرياض', 'email' => 'info@example.test', 'partners' => [['name' => 'فهد الشهري', 'license' => '1192']]]]);
        $role = Role::create(['name_ar' => 'مدير', 'is_admin' => true]);
        $this->sara = User::create(['office_id' => $this->office->id, 'name' => 'سارة', 'username' => 'sara', 'password' => 'secret123', 'role_id' => $role->id, 'status' => User::ACTIVE]);
        $company = Company::forceCreate(['office_id' => $this->office->id, 'name_ar' => 'شركة النور', 'name_en' => 'Al Noor', 'client_name' => 'أحمد', 'client_email' => 'a@example.test',
            'cr_number' => '1010123456', 'city' => 'جدة', 'legal_form' => $form, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31',
            'profile' => ['legal_form_source' => 'user', 'articles' => $articles]]);
        $this->actingAs($this->sara);
        $run = ClassificationRun::forceCreate(['office_id' => $this->office->id, 'id' => (string) Str::uuid(), 'status' => 'done', 'original_name' => 'tb.xlsx', 'company_id' => $company->id,
            'result' => $this->runResult([
                $this->account(2, 'نقدية لدى البنوك', ['opening' => 50000, 'period' => [300000, 280000]], ['account_name' => 'بنك الراجحي']),
                $this->account(3, 'نقدية بالصندوق', ['opening' => 1000, 'period' => [0, 500]], ['account_name' => 'الصندوق']),
                $this->account(4, 'عملاء', ['opening' => 20000, 'period' => [90000, 70000]], ['account_name' => 'مؤسسة الفجر']),
                $this->account(5, 'عملاء', ['opening' => 0, 'period' => [15000, 0]], ['account_name' => 'شركة الضياء']),
                $this->account(6, 'موردون', ['opening' => -10000, 'period' => [30000, 45000]], ['account_name' => 'مصنع الشرق']),
                $this->account(7, 'اطراف ذات علاقة مدينة', ['opening' => 0, 'period' => [8000, 0]], ['account_name' => 'الشريك أحمد علي']),
                $this->account(8, 'سلف العاملين', ['opening' => 0, 'period' => [2500, 0]], ['account_name' => 'سلفة خالد']),
                $this->account(9, 'رأس المال', ['opening' => -100000]),
                $this->account(10, 'أرباح محتجزة', ['opening' => 39000]),
                $this->account(11, 'إيرادات المبيعات', ['period' => [0, 200000]]),
                $this->account(12, 'تكلفة المشتريات', ['period' => [190000, 0]]),
            ])]);
        $this->postJson('/api/v1/financial-reports', ['classification_run_id' => $run->id, 'company_id' => $company->id, 'period_start' => '2025-01-01', 'period_end' => '2025-12-31'])->assertCreated();

        return $company;
    }

    /** The paragraphs' text of a Word file's body, page breaks as '---'. */
    private function paragraphs(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        file_put_contents($path, $bytes);
        $doc = Docx::open($path);
        @unlink($path);
        $out = [];
        foreach ($doc->xp->query('//w:body//w:p') as $p) {
            if ($doc->xp->query('.//w:br[@w:type="page"]', $p)->length > 0) {
                $out[] = '---';
            }
            $t = trim(Docx::text($p, $doc->xp));
            if ($t !== '') {
                $out[] = $t;
            }
        }

        return $out;
    }

    public function test_hijri_and_arabic_dates(): void
    {
        $this->assertSame([1446, 10, 28], Hijri::fromGregorian(2025, 4, 27));
        $this->assertSame([1447, 1, 1], Hijri::fromGregorian(2025, 6, 27));
        $this->assertSame('31 ديسمبر 2025م', Hijri::gregorian(new \DateTimeImmutable('2025-12-31')));
        $this->assertSame('28 شوال 1446هـ', Hijri::text(new \DateTimeImmutable('2025-04-27')));
    }

    public function test_the_facts_of_the_year_come_from_the_statements_and_the_trial_balance(): void
    {
        $facts = new EngagementFacts($this->client(), 2025);
        $v = $facts->values(new \DateTimeImmutable('2026-03-15'));
        $this->assertSame(['شركة المدققين محاسبون ومراجعون قانونيون', 'شركة النور', 'شركة ذات مسؤولية محدودة', 'جدة', '31/12/2025', '31 ديسمبر 2025م', '31 ديسمبر 2025', '1 يناير 2025م', '15 مارس 2026م'],
            [$v['office_name'], $v['company_name'], $v['legal_form'], $v['city'], $v['period_end'], $v['period_end_text'], $v['period_end_text_plain'], $v['period_start_text'], $v['date_text']]);

        // Each kind of party, largest first; the cash box isn't a bank.
        $this->assertSame(['بنك الراجحي'], array_column($facts->parties('banks'), 'name'));
        $this->assertSame([['مؤسسة الفجر', '40,000.00', 'مدين'], ['شركة الضياء', '15,000.00', 'مدين']],
            array_map(fn ($p) => [$p['name'], $p['balance'], $p['side']], $facts->parties('customers')));
        $this->assertSame([['مصنع الشرق', '25,000.00', 'دائن']], array_map(fn ($p) => [$p['name'], $p['balance'], $p['side']], $facts->parties('suppliers')));
        $this->assertSame(['الشريك أحمد علي'], array_column($facts->parties('related_parties'), 'name'));
        $this->assertSame(['سلفة خالد'], array_column($facts->parties('employees'), 'name'));
        $this->assertSame([['name' => 'أحمد علي', 'capital' => '60,000'], ['name' => 'سالم محمد', 'capital' => '40,000']], $facts->partners());

        // Losses brought forward 39,000 less the year's profit of 10,000, on a capital of 100,000: under half.
        $gc = $facts->goingConcern();
        $this->assertSame([29000.0, false], [$gc['accumulated_losses'], $gc['losses_half_capital']]);
        $this->assertGreaterThan(5, $facts->lastNote());
    }

    public function test_a_confirmation_is_a_page_per_party_with_its_balance(): void
    {
        $facts = new EngagementFacts($this->client(), 2025);
        $p = $this->paragraphs(app(Letters::class)->build($facts, 'customer_confirmation', new \DateTimeImmutable('2026-02-01')));
        $this->assertSame(1, count(array_keys($p, '---')), 'two customers: two pages');
        $text = implode("\n", $p);
        $this->assertStringContainsString('السادة / مؤسسة الفجر', $text);
        $this->assertStringContainsString('(40,000.00) مدين', $text);
        $this->assertStringContainsString('السادة / شركة الضياء', $text);
        $this->assertStringContainsString('شركة المدققين محاسبون ومراجعون قانونيون', $text);
        $this->assertStringContainsString('31/12/2025', $text);
        $this->assertStringNotContainsString('${', $text);

        // A table filled per partner; a letter with no party comes blank (dotted) for the client to fill.
        $capital = implode("\n", $this->paragraphs(app(Letters::class)->build($facts, 'capital_confirmation')));
        $this->assertStringContainsString('أحمد علي', $capital);
        $this->assertStringContainsString('40,000', $capital);
        $engagement = implode("\n", $this->paragraphs(app(Letters::class)->build($facts, 'engagement_smes')));
        $this->assertStringNotContainsString('${', $engagement);
        $this->assertStringContainsString(Letters::BLANK, $engagement, 'no unified number: dotted');
    }

    public function test_the_letters_page_and_the_zip(): void
    {
        $company = $this->client();
        $this->get("/clients/{$company->id}/letters?year=2025")->assertOk()->assertSee('data-letter="bank_confirmation"', false)
            ->assertSee('data-letter="dormant_declaration"', false)->assertSee('مصادقات العملاء');
        $this->get("/clients/{$company->id}/letters/supplier_confirmation?year=2025")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $this->get("/clients/{$company->id}/letters/nothing?year=2025")->assertNotFound();

        $zip = $this->get("/clients/{$company->id}/letters/all?year=2025")->assertOk()->assertHeader('Content-Type', 'application/zip')->getContent();
        $path = tempnam(sys_get_temp_dir(), 'zip');
        file_put_contents($path, $zip);
        $z = new ZipArchive;
        $z->open($path);
        $names = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $names[] = $z->getNameIndex($i);
        }
        $z->close();
        @unlink($path);
        // The letters that apply, by group; not the dormant declaration (there is revenue), nor the disclaimer letter.
        $this->assertContains('2 - المصادقات والإقرارات المرسلة مع الطلبات/طلب مصادقة البنك - 2025.docx', $names);
        $this->assertCount(count(config('letters.letters')) - 3, $names, 'all but the dormant, disclaimer and partners-support letters');
    }

    public function test_the_letters_go_with_the_requests_and_the_client_downloads_them_filled(): void
    {
        $company = $this->client();
        app(Workspace::class)->applyChecklist($company, 2025, $this->sara);
        $request = DocumentRequest::where('company_id', $company->id)->where('letter', 'bank_confirmation')->firstOrFail();
        $this->assertSame(config('letters.section'), $request->section);

        $this->get(route('clients.show', $company))->assertOk()->assertSee('data-request-letter="bank_confirmation"', false);
        $this->get("/clients/{$company->id}/requests/{$request->id}/letter")->assertOk();

        // The client, from their portal: their own company's request only.
        $clientRole = Role::create(['name_ar' => 'عميل', 'is_client' => true]);
        $clientRole->syncPermissions(['portal.use']);
        $client = User::create(['office_id' => $this->office->id, 'company_id' => $company->id, 'name' => 'أحمد', 'username' => 'ahmad', 'password' => 'secret123', 'role_id' => $clientRole->id, 'status' => User::ACTIVE]);
        $this->actingAs($client);
        $this->get('/portal')->assertOk()->assertSee('data-request-letter="bank_confirmation"', false);
        $this->get("/portal/requests/{$request->id}/letter")->assertOk();
        $other = DocumentRequest::where('company_id', $company->id)->whereNull('letter')->firstOrFail();
        $this->get("/portal/requests/{$other->id}/letter")->assertNotFound();
    }

    public function test_the_office_keeps_its_profile(): void
    {
        $this->client();
        $this->get('/admin/office-profile')->assertOk()->assertSee('323/11/555');
        $this->put('/admin/office-profile', ['firm_name' => 'شركة المدققين العرب', 'firm_title' => 'محاسبون ومراجعون قانونيون', 'license' => '999', 'city' => 'الرياض',
            'address' => 'الرياض', 'email' => 'x@example.test', 'phone' => '', 'partners' => [['name' => 'فهد', 'license' => '1192'], ['name' => '', 'license' => '']]])
            ->assertRedirect('/admin/office-profile');
        $p = $this->office->fresh()->documentProfile();
        $this->assertSame(['شركة المدققين العرب', '999', [['name' => 'فهد', 'license' => '1192']]], [$p['firm_name'], $p['license'], $p['partners']]);
    }

    public function test_the_auditors_report_in_its_four_opinions(): void
    {
        $company = $this->client();
        $facts = new EngagementFacts($company, 2025);
        $report = fn (array $release, array $completion = []) => implode("\n", $this->paragraphs(app(AuditorReport::class)->build($facts, $release + ['report_date' => '2026-04-27'], $completion)));
        $lib = AuditorReport::library($facts, AuditorReport::options($facts, []));

        $clean = $report(['opinion' => 'unmodified']);
        $this->assertStringContainsString('تقرير المراجع المستقل', $clean);
        $this->assertStringContainsString('إلى السادة/ الشركاء في', $clean);
        $this->assertStringContainsString('لقد راجعنا القوائم المالية لـشركة النور - ذات مسؤولية محدودة', $clean);
        $this->assertStringContainsString('الرأي:', $clean);
        $this->assertStringContainsString('وفقاً للمعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة', $clean);
        $this->assertStringContainsString('والمكلفون بالحوكمة', $clean, 'two partners: governance');
        $this->assertStringContainsString('لم يتبين لنا وقوع شركة النور', $clean);
        $this->assertStringContainsString('فهد الشهري', $clean);
        $this->assertStringContainsString('ترخيص رقم (1192)', $clean);
        $this->assertStringContainsString('الرياض في: 10 ذو القعدة 1447هـ', $clean);
        $this->assertStringContainsString('الـــــمـوافــق: 27 أبريل 2026م', $clean);
        $this->assertStringNotContainsString('عدم تأكد جوهري متعلق بالاستمرارية:', $clean);
        $this->assertStringNotContainsString(':entity', $clean);
        $this->assertStringNotContainsString('${', $clean);
        $this->assertMatchesRegularExpression('/من \(1\) إلى \(\d+\)/u', $clean);

        // Going concern from the completion memo, with the statements' figures; the violations ticked.
        $gc = $report(['opinion' => 'unmodified', 'violations' => ['late_filing', 'articles_not_amended']], ['going_concern' => 'uncertainty_disclosed']);
        $this->assertStringContainsString('عدم تأكد جوهري متعلق بالاستمرارية:', $gc);
        $this->assertStringContainsString('خسائر متراكمة كما في 31 ديسمبر 2025م بمبلغ (29,000) ريال سعودي', $gc);
        $this->assertStringNotContainsString('بما يتجاوز 50%', $gc);
        $this->assertStringContainsString('تبين لنا وقوع شركة النور - ذات مسؤولية محدودة في المخالفات التالية', $gc);
        $this->assertStringContainsString('18 يناير 2025م', $gc);

        $qualified = $report(['opinion' => 'qualified', 'basis' => $lib['basis']['inventory_nrv']['text']]);
        $this->assertStringContainsString('الرأي المتحفظ:', $qualified);
        $this->assertStringContainsString('وباستثناء تأثيرات الأمر الموضح في قسم "أساس الرأي المتحفظ"', $qualified);
        $this->assertStringContainsString('لتوفير أساس رأينا المتحفظ', $qualified);

        // Adverse: ISA 705's «ونظراً لأهمية», not the qualified wording; two matters, the plural.
        $adverse = $report(['opinion' => 'adverse', 'basis' => $lib['basis']['no_depreciation']['text']."\n".$lib['basis']['inventory_nrv']['text']]);
        $this->assertStringContainsString('ونظراً لأهمية الأمور الموضحة في قسم "أساس الرأي المعارض"', $adverse);
        $this->assertStringContainsString('لا تعرض بشكل عادل', $adverse);
        $this->assertStringNotContainsString('وباستثناء', $adverse);
        $this->assertStringContainsString('بالإضافة إلى المخالفات التي كان لها تأثير جوهري', $adverse);

        // Disclaimer: «were engaged», its own responsibilities paragraphs, no going-concern section.
        $disclaimer = $report(['opinion' => 'disclaimer', 'basis' => $lib['basis']['inventory_count']['text']], ['going_concern' => 'uncertainty_disclosed']);
        $this->assertStringContainsString('لقد تم تكليفنا بمراجعة القوائم المالية', $disclaimer);
        $this->assertStringContainsString('ونحن لا نبدي رأياً', $disclaimer);
        $this->assertStringContainsString('ونتيجة للأمور المذكورة أعلاه', $disclaimer);
        $this->assertStringContainsString('تتمثل مسؤوليتنا في القيام بمراجعة', $disclaimer);
        $this->assertStringNotContainsString('عدم تأكد جوهري متعلق بالاستمرارية:', $disclaimer);
        $this->assertStringNotContainsString('التعرف على مخاطر التحريف الجوهري', $disclaimer);
    }

    public function test_a_sole_proprietorship_has_no_companies_law_section_nor_governance(): void
    {
        $company = $this->client('sole_proprietorship', []);
        $facts = new EngagementFacts($company, 2025);
        $text = implode("\n", $this->paragraphs(app(AuditorReport::class)->build($facts, ['opinion' => 'unmodified'])));
        $this->assertStringContainsString('إلى السيد/ مالك', $text);
        $this->assertStringContainsString('مؤسسة شركة النور', $text);
        $this->assertStringContainsString('للمؤسسة', $text);
        $this->assertStringNotContainsString('المادة (20)', $text);
        $this->assertStringNotContainsString('المكلفين بالحوكمة', $text);
        $this->assertStringNotContainsString('نظام الشركات ونظام الشركة الأساس', $text);
    }

    public function test_the_release_page_keeps_the_reports_details_and_downloads_it(): void
    {
        $company = $this->client();
        config(['engagement.enforce_locks' => false]);
        $this->get("/clients/{$company->id}/release?year=2025")->assertOk()->assertSee('data-violations', false)->assertSee('data-insert="basis"', false);
        $this->post("/clients/{$company->id}/release", ['year' => 2025, 'opinion' => 'qualified', 'basis' => 'أمر التحفظ', 'violations' => ['late_filing'],
            'partner' => 0, 'report_date' => '2026-04-27', 'report_date_hijri' => '29 شوال 1447هـ', 'framework' => 'smes', 'governance' => 'no'])->assertSessionHasNoErrors();
        $r = AuditPlan::of($company, 2025)->release;
        $this->assertSame(['qualified', ['late_filing'], '29 شوال 1447هـ', 'no'], [$r['opinion'], $r['violations'], $r['report_date_hijri'], $r['governance']]);
        $this->post("/clients/{$company->id}/release", ['year' => 2025, 'opinion' => 'qualified', 'violations' => ['nonsense']])->assertSessionHasErrors('violations.0');

        $bytes = $this->get("/clients/{$company->id}/release/report?year=2025")->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')->getContent();
        $text = implode("\n", $this->paragraphs($bytes));
        $this->assertStringContainsString('أمر التحفظ', $text);
        $this->assertStringContainsString('الرياض في: 29 شوال 1447هـ', $text);
        $this->assertStringNotContainsString('والمكلفون بالحوكمة', $text);
    }
}
