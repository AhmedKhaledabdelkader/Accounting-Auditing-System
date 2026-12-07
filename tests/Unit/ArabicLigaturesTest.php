<?php

namespace Tests\Unit;

use App\Services\Statements\PriorPdf\PageExtractor;
use App\Support\ArabicLigatures;
use PHPUnit\Framework\TestCase;

/**
 * A PDF's text layer storing «لا» reversed, copied by the model (2026-12-06, a 2024 statements file read by Claude):
 * repaired on a page showing the fault, a clean text left alone.
 */
class ArabicLigaturesTest extends TestCase
{
    public function test_a_page_showing_the_fault_is_repaired(): void
    {
        $this->assertSame('صافي النقد المستخدم في الأنشطة الاستثمارية', ArabicLigatures::repair('صافي النقد المستخدم في األنشطة االستثمارية'));
        $this->assertSame('مجمع الاستهلاك', ArabicLigatures::repair('مجمع االستهالك'));
        $this->assertSame('الإجمالي', ArabicLigatures::repair('اإلجمالي'));
        $this->assertSame('مستحق الى اطراف ذات علاقة خلال السنة', ArabicLigatures::repair('مستحق الى اطراف ذات عالقة خالل السنة', true));
        $this->assertSame('استهلاك ممتلكات وآلات ومعدات', ArabicLigatures::repair('استهالك ممتلكات وآالت ومعدات', true));
        $this->assertSame('مخصص للانخفاض', ArabicLigatures::repair('مخصص لالنخفاض', true));
    }

    public function test_a_clean_text_is_left_alone(): void
    {
        foreach (['الأنشطة الاستثمارية', 'رأس المال المدفوع', 'أموال الشركاء', 'الحق في الاستخدام', 'مخزون تالف', 'مالك الشركة'] as $clean) {
            $this->assertSame($clean, ArabicLigatures::repair($clean));
        }
        // Forced (the page shows the fault), words that are right as they are stay.
        $this->assertSame('رأس المال والحق في الاستخدام', ArabicLigatures::repair('رأس المال والحق في الاستخدام', true));
    }

    public function test_a_page_read_with_the_fault_reaches_the_app_repaired(): void
    {
        $blocks = PageExtractor::blocks(['blocks' => [
            ['type' => 'heading', 'number' => '10', 'text' => 'ممتلكات ومعدات', 'columns' => [], 'rows' => []],
            ['type' => 'table', 'number' => null, 'text' => null, 'columns' => [['header' => 'االت ومعدات'], ['header' => 'اإلجمالي']],
                'rows' => [['label' => 'مجمع االستهالك', 'note' => null, 'cells' => [null, null]], ['label' => 'استهالك السنة', 'note' => null, 'cells' => ['5', '5']]]],
        ]]);

        $this->assertSame(['الات ومعدات', 'الإجمالي'], array_column($blocks[1]['columns'], 'header'));
        $this->assertSame(['مجمع الاستهلاك', 'استهلاك السنة'], array_column($blocks[1]['rows'], 'label'));
    }
}
