<?php

namespace App\Demo;

use App\Demo\DemoBook as B;
use App\Demo\DemoFiles as F;

/**
 * The documents the made-up company sends for the office's requests (demo:full-cycle, stage requirements), by the
 * request's number in the checklist: each one agrees with the book (DemoBook), and some carry what the auditor is meant to
 * find (the medical insurance policy runs from 1 May 2025: a third of it is prepaid, not two thirds; the company's own end-of-service
 * study leaves out the service past five years at a full month). Made up: no real company, bank or person.
 */
final class DemoEvidence
{
    public function __construct(private readonly F $files) {}

    /** @return array<int, list<string>> request number => paths */
    public function all(): array
    {
        $b = B::balances(2025);
        $out = [];
        $out[2] = [$this->cashCount()];
        $out[3] = [$this->cashStatement()];
        $out[4] = [$out[24][] = $this->committee()];
        $out[5] = [$this->bankStatements($b)];
        $out[15] = [$this->prepaidContracts()];
        $out[18] = [$this->advances()];
        $out[19] = [$count = $this->inventoryCount()];
        $out[20] = [$this->inventoryStatement()];
        $out[21] = [$count];
        $out[23] = [$count];
        $out[30] = [$this->vehicles()];
        $out[31] = [$this->additions()];
        $out[51] = [$this->legalCases()];
        $out[53] = [$accruals = $this->accruals()];
        $out[54] = [$accruals];
        $out[56] = [$provisions = $this->provisions()];
        $out[57] = [$this->eosbStudy()];
        $out[59] = [$provisions];
        $out[62] = [$this->costOfSales()];
        $out[63] = [$this->supplyContract()];
        $out[64] = [$this->expenses()];
        $out[69] = [$this->partnerIds()];
        $out[70] = [$this->vatReturns()];
        $out[71] = [$this->zakatCertificate()];
        $out[72] = [$this->gosi()];
        $out[94] = [$this->files->wageProtection()];
        $out[74] = [$policies = $this->policies()];
        $out[75] = [$policies];
        ksort($out);

        return $out;
    }

    /**
     * An office letter as the client sends it back: the Word file the portal gave, printed, signed by the manager and
     * stamped (its text, page for page, with the signature and the stamp at its foot), scanned to PDF.
     */
    public function signedLetter(string $docx, string $title): string
    {
        $zip = new \ZipArchive();
        $zip->open($docx);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $paragraphs = [];
        foreach (preg_split('#</w:p>#', $xml) as $p) {
            $text = trim(html_entity_decode(strip_tags(preg_replace('#<w:tab/>#', ' ', $p)), ENT_QUOTES | ENT_XML1, 'UTF-8'));
            $text !== '' && $paragraphs[] = '<p>'.htmlspecialchars($text).'</p>';
        }
        $body = implode('', $paragraphs).F::companySign('20 يناير 2026م');

        return $this->files->document('signed-'.pathinfo($docx, PATHINFO_FILENAME).'.pdf', $title, 'نسخة موقعة ومختومة', $body);
    }

    /** The bank's own reply to the office's confirmation (request 7): the balances at the year end. */
    public function bankReply(): string
    {
        $b = B::balances(2025);
        $body = '<p>السادة/ مكتب المراجع الافتراضي — محاسبون ومراجعون قانونيون&nbsp;&nbsp;&nbsp;المحترمين</p><p>إشارة إلى طلب المصادقة الوارد من عميلنا '.B::NAME_AR.' (س.ت '.B::CR.')، نفيدكم بأن أرصدة حسابات العميل لدينا في 31 ديسمبر 2025م كما يلي:</p>'
            .'<table class="grid"><tr><th>البنك</th><th>رقم الحساب</th><th>نوع الحساب</th><th class="n">الرصيد (ريال سعودي)</th></tr>'
            .'<tr><td>البنك الأهلي السعودي (افتراضي)</td><td>SA00 1000 0000 0000 1102</td><td>جاري</td><td class="n">'.F::amount($b['1102']).' دائن لصالح العميل</td></tr>'
            .'<tr><td>بنك الرياض (افتراضي)</td><td>SA00 2000 0000 0000 1103</td><td>جاري مدين (سحب على المكشوف)</td><td class="n">'.F::amount(-$b['1103']).' مدين على العميل</td></tr></table>'
            .'<p>لا توجد لدى العميل قروض أو تسهيلات أخرى أو خطابات ضمان أو اعتمادات مستندية قائمة في ذلك التاريخ، ولا توجد أرصدة محجوزة. التسهيل الممنوح على الحساب الجاري لدى بنك الرياض هو حد سحب على المكشوف بمبلغ 100,000 ريال قابل للتجديد سنوياً.</p>'
            .'<p>مع التحية،</p><p>إدارة العمليات المصرفية</p><p style="font-size:18pt;color:#1a3c8f;font-style:italic">توقيع معتمد</p>';

        return $this->files->document('bank-confirmation-reply.pdf', 'رد البنك على طلب المصادقة', 'الأرصدة في 31 ديسمبر 2025م', $body);
    }

    private function cashCount(): string
    {
        $notes = [[500, 8], [100, 15], [50, 10], [10, 45], [5, 10]];
        $rows = '';
        $total = 0;
        foreach ($notes as [$v, $n]) {
            $rows .= '<tr><td>فئة '.$v.' ريال</td><td class="n">'.$n.'</td><td class="n">'.F::amount($v * $n).'</td></tr>';
            $total += $v * $n;
        }
        $body = '<p>إنه في يوم الأربعاء الموافق 31 ديسمبر 2025م في تمام الساعة الخامسة مساءً، قامت لجنة الجرد المشكلة بقرار المدير بجرد الصندوق الرئيسي بمقر الشركة بالرياض بحضور أمين الصندوق، وكانت النتيجة:</p>'
            .'<table class="grid"><tr><th>الفئة</th><th class="n">العدد</th><th class="n">المبلغ</th></tr>'.$rows.'<tr class="t"><td>الإجمالي</td><td></td><td class="n">'.F::amount($total).'</td></tr></table>'
            .'<p>الرصيد الدفتري للصندوق (حساب 1101): '.F::amount(B::balances(2025)['1101']).' ريال — الفرق: لا يوجد.</p>'
            .'<p>أعضاء اللجنة: خالد عبدالله الحربي (رئيساً)، سارة محمد الشهري (عضواً)، أحمد فتحي عبدالرحمن (عضواً) — أمين الصندوق: عمر يوسف المالكي.</p>'.F::companySign('31 ديسمبر 2025م');

        return $this->files->document('cash-count-2025.pdf', 'محضر جرد الصندوق', 'في 31 ديسمبر 2025م', $body);
    }

    private function cashStatement(): string
    {
        $rows = [['الرصيد في 1 يناير 2025م', 5000], ['المقبوضات النقدية خلال السنة (مبيعات نقدية)', 186000], ['المودع في البنك الأهلي خلال السنة', -172000], ['مصروفات نثرية مدفوعة', -12500]];
        $body = '<table class="grid"><tr><th>البيان</th><th class="n">ريال سعودي</th></tr>';
        foreach ($rows as [$l, $v]) {
            $body .= '<tr><td>'.$l.'</td><td class="n">'.F::amount($v).'</td></tr>';
        }
        $body .= '<tr class="t"><td>الرصيد في 31 ديسمبر 2025م</td><td class="n">'.F::amount(B::balances(2025)['1101']).'</td></tr></table>'.F::companySign();

        return $this->files->document('cash-statement-2025.pdf', 'كشف حساب الصندوق (حساب 1101)', 'للسنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function committee(): string
    {
        $body = '<p>بناءً على الصلاحيات المخولة للمدير بموجب عقد التأسيس، تقرر تشكيل لجنة جرد الصندوق والمخزون في نهاية السنة المالية المنتهية في 31 ديسمبر 2025م على النحو التالي:</p>'
            .'<ol><li>خالد عبدالله الحربي — رئيساً</li><li>سارة محمد الشهري — عضواً</li><li>أحمد فتحي عبدالرحمن — عضواً</li></ol>'
            .'<p>وتتولى اللجنة جرد النقدية بالصندوق وجرد المخزون بالمستودعات في 31 ديسمبر 2025م وإعداد محاضر الجرد ومطابقتها مع الأرصدة الدفترية ورفعها للمدير، ويحضر الجرد مندوب عن مكتب المراجع.</p>'.F::companySign('20 ديسمبر 2025م');

        return $this->files->document('stocktake-committee-2025.pdf', 'قرار تشكيل لجنة الجرد', 'رقم (12) لسنة 2025م', $body);
    }

    private function bankStatements(array $b): string
    {
        $body = '<h3>البنك الأهلي السعودي (افتراضي) — الحساب الجاري رقم SA00 1000 0000 0000 1102</h3>'
            .'<table class="grid"><tr><th>البيان</th><th class="n">حسب كشف البنك</th><th class="n">حسب الدفاتر</th></tr>'
            .'<tr><td>الرصيد في 31 ديسمبر 2025م</td><td class="n">'.F::amount($b['1102']).'</td><td class="n">'.F::amount($b['1102']).'</td></tr>'
            .'<tr><td>شيكات مسحوبة ولم تقدم للصرف</td><td class="n">-</td><td class="n">-</td></tr><tr><td>إيداعات بالطريق</td><td class="n">-</td><td class="n">-</td></tr></table>'
            .'<h3>بنك الرياض (افتراضي) — الحساب الجاري رقم SA00 2000 0000 0000 1103</h3>'
            .'<table class="grid"><tr><th>البيان</th><th class="n">حسب كشف البنك</th><th class="n">حسب الدفاتر</th></tr>'
            .'<tr><td>الرصيد في 31 ديسمبر 2025م (مدين — سحب على المكشوف)</td><td class="n">'.F::amount($b['1103']).'</td><td class="n">'.F::amount($b['1103']).'</td></tr></table>'
            .'<p>الحساب لدى بنك الرياض فتح في نوفمبر 2025م بحد سحب على المكشوف 100,000 ريال، والرصيد المدين يسدد من متحصلات العملاء خلال يناير 2026م.</p>'.F::companySign();

        return $this->files->document('bank-statements-2025.pdf', 'كشوف حسابات البنوك ومذكرة التسوية', 'في 31 ديسمبر 2025م', $body);
    }

    private function prepaidContracts(): string
    {
        $body = '<h3>أولاً: عقد إيجار المعرض والمستودع — الرياض</h3><p>المؤجر: مؤسسة العقار الافتراضية. مدة العقد سنة تبدأ من 1 يوليو 2025م وتنتهي في 30 يونيو 2026م، بإيجار سنوي 132,000 ريال يدفع مقدماً دفعة واحدة، وقد سدد بتاريخ 1 يوليو 2025م (العقد السابق انتهى في 30 يونيو 2025م بإيجار سنوي 120,000 ريال).</p>'
            .'<h3>ثانياً: وثيقة التأمين الطبي للموظفين</h3><p>شركة التأمين: شركة التأمين التعاوني الافتراضية. الوثيقة رقم MED-2025-0071 تغطي الموظفين وعددهم 12 موظفاً لمدة سنة من 1 مايو 2025م إلى 30 أبريل 2026م بقسط إجمالي 36,000 ريال، سدد بالكامل في 1 مايو 2025م وقيد في حساب التأمين الطبي المدفوع مقدماً (1404).</p>'
            .'<table class="grid"><tr><th>العقد</th><th>من</th><th>إلى</th><th class="n">القيمة</th><th class="n">الرصيد المدفوع مقدماً بالدفاتر في 31/12/2025</th></tr>'
            .'<tr><td>إيجار المعرض والمستودع</td><td>01/07/2025</td><td>30/06/2026</td><td class="n">132,000</td><td class="n">66,000</td></tr>'
            .'<tr><td>التأمين الطبي</td><td>01/05/2025</td><td>30/04/2026</td><td class="n">36,000</td><td class="n">24,000</td></tr></table>'.F::companySign();

        return $this->files->document('prepaid-contracts-2025.pdf', 'عقود المصروفات المدفوعة مقدماً', 'السارية في 31 ديسمبر 2025م', $body);
    }

    private function advances(): string
    {
        $rows = [['ياسر حسن الزهراني', 'سلفة شخصية', 8000, 'تخصم 1,000 ريال شهرياً من الراتب'], ['جون باترك', 'سلفة إجازة', 4000, 'تخصم بعد العودة على 4 أشهر'], ['محمد إقبال', 'سلفة شخصية', 6000, 'تخصم 1,000 ريال شهرياً من الراتب']];
        $body = '<table class="grid"><tr><th>الموظف</th><th>طبيعة السلفة</th><th class="n">الرصيد</th><th>ترتيب السداد</th></tr>';
        foreach ($rows as [$n, $k, $v, $how]) {
            $body .= '<tr><td>'.$n.'</td><td>'.$k.'</td><td class="n">'.F::amount($v).'</td><td>'.$how.'</td></tr>';
        }
        $body .= '<tr class="t"><td>الإجمالي (حساب 1402)</td><td></td><td class="n">'.F::amount(B::balances(2025)['1402']).'</td><td></td></tr></table>'.F::companySign();

        return $this->files->document('employee-advances-2025.pdf', 'بيان سلف العاملين', 'في 31 ديسمبر 2025م', $body);
    }

    private function inventoryCount(): string
    {
        $items = [['أجهزة كهربائية منزلية', 'وحدة', 420, 450], ['أدوات مطبخ', 'كرتون', 900, 110], ['مستلزمات تغليف للبيع', 'كرتون', 1500, 26], ['قطع غيار وملحقات', 'قطعة', 2000, 41.5]];
        $body = '<p>تم جرد المخزون بمستودع الشركة بالرياض في 31 ديسمبر 2025م بمعرفة لجنة الجرد وبحضور مندوب المراجع، وقيّم بالتكلفة على أساس المتوسط المرجح:</p><table class="grid"><tr><th>الصنف</th><th>الوحدة</th><th class="n">الكمية</th><th class="n">التكلفة للوحدة</th><th class="n">القيمة</th></tr>';
        $total = 0;
        foreach ($items as [$n, $u, $q, $c]) {
            $body .= '<tr><td>'.$n.'</td><td>'.$u.'</td><td class="n">'.number_format($q).'</td><td class="n">'.number_format($c, $c == floor($c) ? 0 : 2).'</td><td class="n">'.F::amount($q * $c).'</td></tr>';
            $total += $q * $c;
        }
        $body .= '<tr class="t"><td>الإجمالي</td><td></td><td></td><td></td><td class="n">'.F::amount($total).'</td></tr></table>'
            .'<p>الرصيد الدفتري (حساب 1301): '.F::amount(B::balances(2025)['1301']).' ريال — الفرق: لا يوجد. لا توجد أصناف تالفة أو راكدة، وصافي القيمة البيعية لكل الأصناف أعلى من تكلفتها.</p>'.F::companySign('31 ديسمبر 2025م');

        return $this->files->document('inventory-count-2025.pdf', 'محضر وقوائم جرد المخزون', 'في 31 ديسمبر 2025م', $body);
    }

    private function inventoryStatement(): string
    {
        $cost = B::pl2025()['5101'];
        [$open, $close] = [B::balances(2024)['1301'], B::balances(2025)['1301']];
        $body = '<table class="grid"><tr><th>البيان</th><th class="n">ريال سعودي</th></tr><tr><td>رصيد المخزون في 1 يناير 2025م</td><td class="n">'.F::amount($open).'</td></tr>'
            .'<tr><td>المشتريات خلال السنة</td><td class="n">'.F::amount($cost + $close - $open).'</td></tr><tr><td>تكلفة البضاعة المباعة (المنصرف)</td><td class="n">('.number_format($cost).')</td></tr>'
            .'<tr class="t"><td>رصيد المخزون في 31 ديسمبر 2025م</td><td class="n">'.F::amount($close).'</td></tr></table>'.F::companySign();

        return $this->files->document('inventory-statement-2025.pdf', 'كشف حساب المخزون', 'للسنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function vehicles(): string
    {
        $body = '<table class="grid"><tr><th>الرمز</th><th>المركبة</th><th>رقم اللوحة</th><th>المالك المسجل</th><th>حالة التسجيل</th></tr>';
        foreach (B::REGISTER as $i => $r) {
            if ($r[2] === 'vehicles' && $r[6] === null) {
                $body .= '<tr><td>'.$r[0].'</td><td>'.$r[1].'</td><td>أ ب ج '.(1000 + $i * 7).'</td><td>'.B::NAME_AR.'</td><td>سارية حتى '.(2027 + $i % 2).'م</td></tr>';
            }
        }
        $body .= '</table><p>السيارة الصالون للإدارة (V2) بيعت في 30 يونيو 2025م بمبلغ 15,000 ريال ونقلت ملكيتها للمشتري.</p>'.F::companySign();

        return $this->files->document('vehicles-ownership-2025.pdf', 'بيان ملكية السيارات (تقرير تم)', 'في 31 ديسمبر 2025م', $body);
    }

    private function additions(): string
    {
        $body = '<table class="grid"><tr><th>الأصل</th><th>المورد</th><th>رقم الفاتورة</th><th>تاريخ الفاتورة وبدء الاستخدام</th><th class="n">القيمة قبل الضريبة</th></tr>'
            .'<tr><td>أرفف المستودع (F5)</td><td>مؤسسة الحديد الافتراضية</td><td>INV-25-0013</td><td>01/01/2025</td><td class="n">15,000</td></tr>'
            .'<tr><td>نقاط بيع (P4)</td><td>شركة الأنظمة الافتراضية</td><td>INV-25-0042</td><td>01/01/2025</td><td class="n">12,000</td></tr></table>'
            .'<p>مرفق صور الفواتير وسندات الصرف من البنك الأهلي، وقد استلمت الأصول وبدأ استخدامها في تاريخ الفاتورة.</p>'.F::companySign();

        return $this->files->document('ppe-additions-2025.pdf', 'أكبر إضافات الأصول الثابتة', 'خلال السنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function legalCases(): string
    {
        $body = '<p>نقر نحن إدارة '.B::NAME_AR.' بأنه لا توجد في 31 ديسمبر 2025م ولا حتى تاريخ هذا الإقرار أي قضايا أو دعاوى قضائية مرفوعة من الغير ضد الشركة أو منها ضد الغير، ولا مطالبات أو نزاعات قائمة يتوقع أن ينشأ عنها التزام على الشركة.</p>'.F::companySign();

        return $this->files->document('legal-cases-2025.pdf', 'بيان بالقضايا المرفوعة ضد الشركة', 'في 31 ديسمبر 2025م', $body);
    }

    private function accruals(): string
    {
        $rows = [['أتعاب المراجعة والاستشارات المستحقة', 25000], ['عمولات مندوبي المبيعات المستحقة عن ديسمبر', 15000], ['كهرباء ومياه مستحقة', 4000], ['مصروفات مستحقة أخرى', 8000]];
        $body = '<table class="grid"><tr><th>البيان (حساب 2102)</th><th class="n">ريال سعودي</th></tr>';
        foreach ($rows as [$l, $v]) {
            $body .= '<tr><td>'.$l.'</td><td class="n">'.F::amount($v).'</td></tr>';
        }
        $b = B::balances(2025);
        $body .= '<tr class="t"><td>إجمالي المصروفات المستحقة</td><td class="n">'.F::amount(-$b['2102']).'</td></tr><tr><td>ضريبة القيمة المضافة المستحقة (2103) — إقرار الربع الرابع</td><td class="n">'.F::amount(-$b['2103']).'</td></tr>'
            .'<tr><td>دفعات مقدمة من العملاء (2104) — طلبيات لم تسلم بعد</td><td class="n">'.F::amount(-$b['2104']).'</td></tr></table>'
            .'<p>المكوّن المتعلق بمزايا العاملين بخلاف مكافأة نهاية الخدمة: عمولات المندوبين المستحقة 15,000 ريال فقط، ولا توجد رواتب أو إجازات مستحقة غير مدفوعة في نهاية السنة.</p>'.F::companySign();

        return $this->files->document('accruals-2025.pdf', 'تحليل المصروفات المستحقة والأرصدة الدائنة الأخرى', 'في 31 ديسمبر 2025م', $body);
    }

    private function provisions(): string
    {
        $open = B::eosbAt(2024);
        $paid = B::EOSB_MOVES[2025][1];
        $close = B::eosbBooked();
        $body = '<table class="grid"><tr><th>المخصص</th><th class="n">أول السنة</th><th class="n">المكوّن</th><th class="n">المستخدم</th><th class="n">آخر السنة</th></tr>'
            .'<tr><td>مكافأة نهاية الخدمة (2301)</td><td class="n">'.F::amount($open).'</td><td class="n">'.F::amount($close - $open + $paid).'</td><td class="n">'.F::amount($paid).'</td><td class="n">'.F::amount($close).'</td></tr>'
            .'<tr><td>الديون المشكوك في تحصيلها (1209)</td><td class="n">60,000</td><td class="n">-</td><td class="n">-</td><td class="n">60,000</td></tr>'
            .'<tr><td>الزكاة الشرعية (2201)</td><td class="n">28,000</td><td class="n">لم يكوّن بعد</td><td class="n">28,000</td><td class="n">-</td></tr>'
            .'<tr><td>ضريبة الدخل (2202)</td><td class="n">6,000</td><td class="n">لم يكوّن بعد</td><td class="n">6,000</td><td class="n">-</td></tr></table>'
            .'<p>السياسة: يكوّن مخصص نهاية الخدمة وفق نظام العمل السعودي على أساس آخر راتب أساسي وبدل سكن، ومخصص الديون وفق سياسة الخسائر المتوقعة المعتمدة، وتكوّن الزكاة وضريبة الدخل عند إعداد الإقرار بعد إقفال السنة.</p>'.F::companySign();

        return $this->files->document('provisions-2025.pdf', 'بيان تفصيلي بالمخصصات وسياسة تكوينها', 'للسنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function eosbStudy(): string
    {
        $body = '<p>تحتسب الإدارة المكافأة بنصف شهر عن كل سنة من سنوات الخدمة على أساس الراتب الأساسي وبدل السكن:</p><table class="grid"><tr><th>الموظف</th><th>تاريخ التعيين</th><th class="n">الأجر</th><th class="n">المكافأة</th></tr>';
        $rows = [];
        foreach (B::EMPLOYEES as $e) {
            $rows[] = [$e, B::eosbOf($e)];
        }
        $short = B::eosbRecalculated() - B::eosbBooked();   // what the study leaves out, on the longest-serving employees
        usort($rows, fn ($a, $b) => strcmp($a[0][2], $b[0][2]));
        foreach ($rows as $i => [$e, $v]) {
            $cut = $i === 0 ? min($short, $v * 0.4) : ($i === 1 ? $short - min($short, $rows[0][1] * 0.4) : 0);
            $body .= '<tr><td>'.$e[0].'</td><td>'.$e[2].'</td><td class="n">'.number_format($e[3] + $e[4]).'</td><td class="n">'.F::amount(round($v - $cut)).'</td></tr>';
        }
        $body .= '<tr class="t"><td>الإجمالي</td><td></td><td></td><td class="n">'.F::amount(B::eosbBooked()).'</td></tr></table>'.F::companySign();

        return $this->files->document('eosb-study-2025.pdf', 'دراسة الشركة لاحتساب مخصص مكافأة نهاية الخدمة', 'في 31 ديسمبر 2025م', $body);
    }

    private function costOfSales(): string
    {
        $cost = B::pl2025()['5101'];
        $body = '<table class="grid"><tr><th>البند</th><th class="n">ريال سعودي</th></tr><tr><td>بضاعة أول المدة</td><td class="n">'.F::amount(B::balances(2024)['1301']).'</td></tr>'
            .'<tr><td>المشتريات (شاملة مصاريف الشحن)</td><td class="n">'.F::amount($cost + B::balances(2025)['1301'] - B::balances(2024)['1301']).'</td></tr>'
            .'<tr><td>بضاعة آخر المدة</td><td class="n">('.number_format(B::balances(2025)['1301']).')</td></tr><tr class="t"><td>تكلفة البضاعة المباعة (5101)</td><td class="n">'.F::amount($cost).'</td></tr></table>'
            .'<p>أكبر الموردين: شركة التوريدات الخليجية 38%، مؤسسة المصدر للتجارة 22%، شركة المستودعات المتحدة 15%.</p>'.F::companySign();

        return $this->files->document('cost-of-sales-2025.pdf', 'تحليل تكلفة الإيرادات', 'للسنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function supplyContract(): string
    {
        $body = '<p>اتفاقية توريد بين '.B::NAME_AR.' (المشتري) وشركة التوريدات الخليجية (المورد) لتوريد الأجهزة الكهربائية المنزلية وأدوات المطبخ لمدة سنتين من 1 يناير 2025م، بأسعار وفق قائمة الأسعار المرفقة، والدفع خلال 60 يوماً من تاريخ الفاتورة، والتسليم في مستودع المشتري بالرياض، وتنتقل المخاطر عند الاستلام. خصم كمية 2% عند تجاوز المشتريات السنوية 1,000,000 ريال، ويصدر كإشعار دائن في نهاية السنة.</p>'.F::companySign('1 يناير 2025م');

        return $this->files->document('supply-contract-2025.pdf', 'العقود المتعلقة بتكلفة الإيرادات', 'اتفاقية التوريد الرئيسية', $body);
    }

    private function expenses(): string
    {
        $pl = B::pl2025();
        $body = '<table class="grid"><tr><th>الحساب</th><th>البيان</th><th class="n">ريال سعودي</th></tr>';
        $t = 0;
        foreach ($pl as $n => $v) {
            if (str_starts_with((string) $n, '6')) {
                $body .= '<tr><td>'.$n.'</td><td>'.B::ACCOUNTS[$n].'</td><td class="n">'.F::amount($v).'</td></tr>';
                $t += $v;
            }
        }
        $body .= '<tr class="t"><td></td><td>الإجمالي</td><td class="n">'.F::amount($t).'</td></tr></table>'.F::companySign();

        return $this->files->document('expenses-2025.pdf', 'تحليل المصاريف العمومية والإدارية والبيعية والتسويقية', 'للسنة المنتهية في 31 ديسمبر 2025م', $body);
    }

    private function partnerIds(): string
    {
        $body = '<table class="grid"><tr><th>الشريك</th><th>الجنسية</th><th>نوع الهوية</th><th>رقم الهوية (افتراضي)</th><th>تاريخ الانتهاء</th></tr>';
        foreach (B::PARTNERS as $i => $p) {
            $body .= '<tr><td>'.$p['name'].'</td><td>'.$p['nationality'].'</td><td>'.($p['nationality'] === 'سعودي' ? 'هوية وطنية' : 'إقامة').'</td><td>'.($p['nationality'] === 'سعودي' ? '1' : '2').'000000'.($i + 1).'00</td><td>'.(2028 + $i).'/06/30</td></tr>';
        }
        $body .= '</table><p>صور الهويات مرفقة بالأصل لدى الشركة (أرقام افتراضية لأغراض التجربة).</p>'.F::companySign();

        return $this->files->document('partner-ids.pdf', 'بيان هويات الشركاء', 'كما في 31 ديسمبر 2025م', $body);
    }

    private function vatReturns(): string
    {
        $q = [[1050000, 680000], [1120000, 760000], [1180000, 820000], [1190000, 860000]];
        $body = '<table class="grid"><tr><th>الربع</th><th class="n">المبيعات الخاضعة</th><th class="n">ضريبة المخرجات</th><th class="n">المشتريات الخاضعة</th><th class="n">ضريبة المدخلات</th><th class="n">الصافي المستحق</th></tr>';
        foreach ($q as $i => [$s, $p]) {
            $body .= '<tr><td>الربع '.($i + 1).' 2025</td><td class="n">'.F::amount($s).'</td><td class="n">'.F::amount($s * 0.15).'</td><td class="n">'.F::amount($p).'</td><td class="n">'.F::amount($p * 0.15).'</td><td class="n">'.F::amount(($s - $p) * 0.15).'</td></tr>';
        }
        $body .= '</table><p>إقرارات الأرباع الثلاثة الأولى سددت في مواعيدها، وإقرار الربع الرابع قدم في يناير 2026م وسدد (رصيد 2103 في نهاية السنة '.F::amount(-B::balances(2025)['2103']).' ريال بعد خصم ما سدد مقدماً).</p>'.F::companySign();

        return $this->files->document('vat-returns-2025.pdf', 'ملخص إقرارات ضريبة القيمة المضافة', 'لسنة 2025م', $body);
    }

    private function zakatCertificate(): string
    {
        $body = '<div style="border:2px solid #1a3c8f;padding:12pt"><p>هيئة الزكاة والضريبة والجمارك (نموذج افتراضي)</p><p>شهادة زكاة رقم 2025-099-000123</p><p>تشهد الهيئة بأن '.B::NAME_AR.' (الرقم المميز 3009990011) قدمت إقرارها الزكوي عن السنة المنتهية في 31 ديسمبر 2024م وسددت الزكاة المستحقة بمبلغ 28,000 ريال وضريبة الدخل على حصة الشريك غير السعودي بمبلغ 6,000 ريال، وتسري هذه الشهادة حتى 30 أبريل 2026م.</p></div>'
            .'<p>الموقف الزكوي: لا توجد ربوط أو اعتراضات قائمة عن السنوات السابقة، وسيقدم إقرار 2025م قبل 30 أبريل 2026م.</p>'.F::companySign();

        return $this->files->document('zakat-certificate-2024.pdf', 'شهادة الزكاة والموقف الزكوي', 'عن السنة المنتهية في 31 ديسمبر 2024م', $body);
    }

    private function gosi(): string
    {
        $body = '<p>المؤسسة العامة للتأمينات الاجتماعية (نموذج افتراضي) — شهادة رقم G-2025-55120: تشهد بأن المنشأة مسجلة وملتزمة بسداد الاشتراكات حتى ديسمبر 2025م.</p><table class="grid"><tr><th>المشترك</th><th>الجنسية</th><th class="n">الأجر الخاضع (أساسي + سكن)</th></tr>';
        $t = 0;
        foreach (B::EMPLOYEES as $e) {
            $body .= '<tr><td>'.$e[0].'</td><td>'.$e[1].'</td><td class="n">'.number_format($e[3] + $e[4]).'</td></tr>';
            $t += $e[3] + $e[4];
        }
        $body .= '<tr class="t"><td>الإجمالي الشهري</td><td></td><td class="n">'.number_format($t).'</td></tr></table>'.F::companySign();

        return $this->files->document('gosi-2025.pdf', 'شهادة التأمينات الاجتماعية وطباعة الأجور', 'في 31 ديسمبر 2025م', $body);
    }

    private function policies(): string
    {
        $body = '<h3>الدورة المستندية</h3><p>المبيعات: أمر بيع معتمد من مدير المبيعات ← فاتورة ضريبية من النظام ← إذن صرف من المستودع ← تحصيل بالبنك. المشتريات: طلب شراء ← ثلاثة عروض أسعار لما يزيد على 20,000 ريال ← أمر شراء معتمد من المدير ← إذن استلام ← فاتورة المورد ← سداد بتحويل بنكي بتوقيعين.</p>'
            .'<h3>السياسات المالية</h3><p>صلاحيات الصرف: المدير حتى 100,000 ريال، وما زاد بتوقيع شريكين. الأصول الثابتة: ما تزيد تكلفته على 2,000 ريال ويستخدم أكثر من سنة. الجرد: سنوياً في 31 ديسمبر. لا يوجد قسم للمراجعة الداخلية، ويقوم المحاسب بإعداد القيود ومراجعتها معاً.</p>'
            .'<h3>اللوائح الداخلية</h3><p>لائحة تنظيم العمل المعتمدة من وزارة الموارد البشرية، ولائحة الصلاحيات المالية المعتمدة من الشركاء بتاريخ 1 يناير 2024م.</p>'.F::companySign();

        return $this->files->document('policies-2025.pdf', 'اللوائح الداخلية والدورة المستندية والسياسات المالية', 'المعمول بها خلال 2025م', $body);
    }
}
