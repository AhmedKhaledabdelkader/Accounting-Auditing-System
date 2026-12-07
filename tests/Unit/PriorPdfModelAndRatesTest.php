<?php

namespace Tests\Unit;

use App\Services\Statements\PriorPpe;
use App\Support\Llm\Provider;
use Tests\TestCase;

/**
 * Last year's PDF (2026-12-06): depreciation rates printed as lines of text, not a table, are read and matched to the
 * PPE note's categories; the PDF may be read by a provider and model of its own (PRIOR_PDF_PROVIDER / PRIOR_PDF_MODEL).
 */
class PriorPdfModelAndRatesTest extends TestCase
{
    public function test_rate_lines_are_read_and_prose_is_not(): void
    {
        $this->assertSame([['اثاث ومفروشات', [10.0, 10.0]]], PriorPpe::textRates('اثاث ومفروشات %10'));
        $this->assertSame([['السيارات', [14.0, 14.0]]], PriorPpe::textRates('السيارات ١٤٪'));
        $this->assertSame([['أجهزة', [10.0, 20.0]]], PriorPpe::textRates('أجهزة : 10% - 20%'));
        $this->assertSame([['مباني', [5.0, 5.0]]], PriorPpe::textRates('مباني 20 سنة'));
        $this->assertSame([], PriorPpe::textRates('يتم احتساب الاستهلاك باستخدام طريقة القسط الثابت على مدار العمر الإنتاجي المقدر للأصول كالتالي:'));
        $this->assertSame([], PriorPpe::textRates('بنسبة 15%'));
        $this->assertSame([], PriorPpe::textRates('تمثل الزكاة ما نسبته 2.5% من الوعاء الزكوي للشركة خلال السنة المنتهية في ذلك التاريخ'));
    }

    public function test_the_policies_text_rates_reach_the_categories_by_their_words(): void
    {
        $cell = fn ($v) => ['raw' => $v === null ? null : (string) $v, 'amount' => $v, 'status' => $v === null ? 'empty' : 'ok'];
        $row = fn (string $label, array $cells) => ['label' => $label, 'note' => null, 'cells' => array_map($cell, $cells), 'kind' => 'line'];
        $table = ['id' => 0, 'page' => 19, 'statement' => null, 'title' => null, 'movement' => true, 'roles' => ['by' => 'none', 'roles' => [null, null, null]],
            'columns' => [['header' => 'اثاث ومفروشات'], ['header' => 'سيارات'], ['header' => 'تحسينات على مباني المستأجرة']],
            'rows' => [
                ['label' => 'التكلفة:', 'note' => null, 'cells' => array_map($cell, [null, null, null]), 'kind' => 'heading'],
                $row('كما في ١ يناير ٢٠٢٤م', [1000, 800, 5000]),
                $row('إضافات خلال السنة', [100, 0, 0]),
                $row('كما في ٣١ ديسمبر ٢٠٢٤م', [1100, 800, 5000]),
                ['label' => 'مجمع الاستهلاك', 'note' => null, 'cells' => array_map($cell, [null, null, null]), 'kind' => 'heading'],
                $row('كما في ١ يناير ٢٠٢٤م', [100, 100, 300]),
                $row('استهلاك السنة', [107, 112, 300]),
                $row('كما في ٣١ ديسمبر ٢٠٢٤م', [207, 212, 600]),
            ]];
        $doc = ['years' => ['current' => 2024, 'comparative' => 2023], 'tables' => [$table], 'links' => [],
            'sections' => [
                ['id' => 0, 'parent' => null, 'number' => '5.6', 'printed' => '5.6', 'title' => 'ممتلكات ومعدات', 'page' => 14, 'tables' => [], 'paragraphs' => [
                    'يتم احتساب الاستهلاك باستخدام طريقة القسط الثابت على مدار العمر الإنتاجي المقدر للأصول كالتالي:',
                    'اثاث ومفروشات %10', 'تحسينات على مباني %6', 'السيارات %14']],
                ['id' => 1, 'parent' => null, 'number' => '10', 'printed' => '10', 'title' => 'ممتلكات ومعدات', 'page' => 19, 'tables' => [0], 'paragraphs' => []],
            ]];

        $rates = array_column(PriorPpe::categories(['document' => $doc]), 'rate', 'label');

        $this->assertSame(['اثاث ومفروشات' => 10.0, 'سيارات' => 14.0, 'تحسينات على مباني المستأجرة' => 6.0], $rates);
    }

    public function test_two_years_stacked_with_an_empty_disposals_row_and_a_blank_closing_are_read_right(): void
    {
        // 2026-12-06 (a factory's statements): the note prints 2023 then 2024 in one table; «إستبعادات خلال السنة» without
        // amounts under the accumulated depreciation; depreciation printed as «إضافات خلال السنة»; a new category's closing
        // and net book value left blank.
        $cell = fn ($v) => ['raw' => $v === null ? null : (string) $v, 'amount' => $v, 'status' => $v === null ? 'empty' : 'ok'];
        $row = fn (string $label, array $cells, string $kind = 'line') => ['label' => $label, 'note' => null, 'cells' => array_map($cell, $cells), 'kind' => $kind];
        $none = [null, null, null];
        $table = ['id' => 0, 'page' => 12, 'statement' => null, 'title' => null, 'movement' => true, 'roles' => ['by' => 'none', 'roles' => [null, null, null]],
            'columns' => [['header' => 'السيارات'], ['header' => 'أجهزة كهربائية'], ['header' => 'الإجمالي']],
            'rows' => [
                $row('التكلفة الدفترية:', $none, 'heading'),
                $row('الرصيد في ١ يناير ٢٠٢٣', [600, 0, 600]),
                $row('الرصيد في ٣١ ديسمبر ٢٠٢٣', [600, 0, 600]),
                $row('الرصيد في ١ يناير ٢٠٢٤', [600, 0, 600]),
                $row('إضافات خلال السنة', [60, 95, 155]),
                $row('إستبعادات خلال السنة', $none, 'heading'),
                $row('الرصيد في ٣١ ديسمبر ٢٠٢٤', [660, null, 755]),
                $row('الاهلاك المتراكم :', $none, 'heading'),
                $row('الرصيد في ١ يناير ٢٠٢٣', [300, 0, 300]),
                $row('الرصيد في ٣١ ديسمبر ٢٠٢٣', [400, 0, 400]),
                $row('الرصيد في ١ يناير ٢٠٢٤', [400, 0, 400]),
                $row('إضافات خلال السنة', [30, 0, 30]),
                $row('إستبعادات خلال السنة', $none, 'heading'),
                $row('الرصيد في ٣١ ديسمبر ٢٠٢٤', [430, null, 430]),
                $row('صافي القيمة الدفترية في:', $none, 'heading'),
                $row('في ٣١ ديسمبر ٢٠٢٣', [200, 0, 200]),
                $row('في ٣١ ديسمبر ٢٠٢٤', [230, 0, 325]),
            ]];
        $doc = ['years' => ['current' => 2024, 'comparative' => 2023], 'tables' => [$table], 'links' => [],
            'sections' => [['id' => 0, 'parent' => null, 'number' => '5', 'printed' => '5', 'title' => 'ممتلكات وآلات ومعدات', 'page' => 12, 'tables' => [0], 'paragraphs' => []]]];

        $last = array_column(PriorPpe::categories(['document' => $doc]), 'last', 'label');

        $this->assertSame([600.0, 60.0, 660.0, 400.0, 30.0, 430.0, 230.0], array_map(fn ($k) => $last['السيارات'][$k],
            ['cost_opening', 'additions', 'cost_closing', 'acc_opening', 'depreciation', 'acc_closing', 'nbv_closing']));
        // The blank closing and net book value: the column's own arithmetic.
        $this->assertSame([95.0, 95.0], [$last['أجهزة كهربائية']['cost_closing'], $last['أجهزة كهربائية']['nbv_closing']]);
        $this->assertSame(325.0, PriorPpe::netBookValue([$table], 2024));
    }

    public function test_a_provision_line_without_its_notes_number_finds_its_note_by_title(): void
    {
        // 2026-12-06 (a factory's statements): «مخصص الزكاة» printed with no note number; note 16 «مخصص الزكاة» has the
        // movement under a sub-note (a calculation table first, then the movement).
        $cell = fn ($v) => ['raw' => (string) $v, 'amount' => $v, 'status' => 'ok'];
        $row = fn (string $label, array $cells) => ['label' => $label, 'note' => null, 'cells' => array_map($cell, $cells), 'kind' => 'line'];
        $roles = ['by' => 'years', 'roles' => ['current', 'comparative'], 'printed' => [2024, 2023]];
        $calc = ['id' => 0, 'page' => 15, 'movement' => false, 'roles' => $roles, 'columns' => [['header' => '2024'], ['header' => '2023']],
            'rows' => [$row('صافي الربح قبل الزكاة', [429649, 192033]), $row('الزكاة المستحقة', [37726, 30232])]];
        $move = ['id' => 1, 'page' => 15, 'movement' => true, 'roles' => $roles, 'columns' => [['header' => '2024'], ['header' => '2023']],
            'rows' => [$row('رصيد المخصص أول العام', [31903, 27727]), $row('المكون خلال العام', [37726, 30232]),
                $row('المسدد خلال العام', [-31903, -27727]), $row('رصيد المخصص في نهاية السنة', [37726, 30232])]];
        $doc = ['years' => ['current' => 2024, 'comparative' => 2023], 'tables' => [$calc, $move], 'links' => [],
            'sections' => [
                ['id' => 0, 'parent' => null, 'number' => '16', 'printed' => '16', 'title' => 'مخصص الزكاة', 'page' => 15, 'tables' => [], 'paragraphs' => [], 'slip' => false],
                ['id' => 1, 'parent' => 0, 'number' => 'أ', 'printed' => 'أ', 'title' => 'احتساب المخصص', 'page' => 15, 'tables' => [0], 'paragraphs' => [], 'slip' => false],
                ['id' => 2, 'parent' => 0, 'number' => 'ب', 'printed' => 'ب', 'title' => 'حركة مخصص الزكاة', 'page' => 15, 'tables' => [1], 'paragraphs' => [], 'slip' => false],
            ]];
        $file = ['document' => $doc, 'blocks' => [['statement' => 'financial_position', 'rows' => [
            ['id' => 29, 'label' => 'مخصص الزكاة', 'match' => 'sofp.zakat_provision', 'certainty' => 'exact', 'note' => null],
        ]]]];

        $got = \App\Services\Statements\PriorPdf\Provisions::comparative($file, [], (new \App\Services\Statements\LineCatalogue)->schedules());

        $this->assertSame(['zakat.opening' => 31903.0, 'zakat.charge' => 37726.0, 'zakat.paid' => 31903.0],
            array_filter($got, fn ($k) => str_starts_with($k, 'zakat.'), ARRAY_FILTER_USE_KEY));
    }

    public function test_the_pdf_has_its_own_provider_and_model_when_set(): void
    {
        config(['classification.provider' => 'gemini', 'classification.providers.gemini.model' => 'gemini-3.8-flash',
            'classification.providers.anthropic.model' => 'claude-sonnet-5', 'financial_statements.prior_pdf.provider' => null, 'financial_statements.prior_pdf.model' => null]);
        $this->assertSame(['gemini', 'gemini-3.8-flash'], Provider::statementsPdf());

        config(['financial_statements.prior_pdf.provider' => 'anthropic']);
        $this->assertSame(['anthropic', 'claude-sonnet-5'], Provider::statementsPdf());
        config(['financial_statements.prior_pdf.model' => 'claude-opus-5']);
        $this->assertSame(['anthropic', 'claude-opus-5'], Provider::statementsPdf());

        // While the PDF is read, the provider and model are that one's; after, the classifier's again.
        $this->assertSame(['anthropic', 'claude-opus-5'], Provider::during(Provider::statementsPdf(), fn () => [Provider::name(), Provider::model()]));
        $this->assertSame(['gemini', 'gemini-3.8-flash'], [Provider::name(), Provider::model()]);
    }

    public function test_a_large_photo_is_sent_to_claude_smaller_and_a_small_one_as_is(): void
    {
        // An uncompressed photo (BMP) of 1,300 × 1,300: about 5 MB.
        $img = imagecreatetruecolor(1300, 1300);
        imagefilledellipse($img, 650, 650, 900, 600, 0x3366AA);
        ob_start();
        imagebmp($img, null, false);
        $big = (string) ob_get_clean();
        $this->assertGreaterThan(\App\Support\Llm\AnthropicDriver::IMAGE_MAX_BYTES, strlen($big));

        $sent = \App\Support\Llm\AnthropicDriver::image($big, 'image/bmp');
        $this->assertSame('image/jpeg', $sent['media_type']);
        $this->assertLessThanOrEqual(\App\Support\Llm\AnthropicDriver::IMAGE_MAX_BYTES, strlen(base64_decode($sent['data'])));

        $this->assertSame(['media_type' => 'image/png', 'data' => base64_encode('small')], \App\Support\Llm\AnthropicDriver::image('small', 'image/png'));
    }
}
