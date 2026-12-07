<?php

namespace App\Support;

/**
 * Many PDFs store the Arabic ligature «لا» (لا، لأ، لإ، لآ) with its two letters the wrong way round in their text layer:
 * «الأنشطة» comes out «األنشطة», «علاقة» «عالقة», «الاستهلاك» «االستهالك». A model copying the text layer (Claude reads a
 * PDF's text with its image) copies the fault; the labels then miss the words the app looks for (استهلاك, إجمالي …).
 *
 * A text showing the fault for sure (a word starting with alef + alef/hamza + lam, which Arabic never writes) is
 * repaired: those word starts, and the words of a statement known to carry the ligature. A clean text is left alone.
 */
final class ArabicLigatures
{
    /** A word starting «األ», «اإل», «اآل» or «اال» (after و ب ف ك ل at most): only a reversed ligature writes that. */
    private const BROKEN_START = '/(?<![\p{Arabic}])([وبفكل]?)ا([أإآا])ل/u';

    /** Words of financial statements with «لا» inside, as the fault writes them → as printed. */
    private const WORDS = [
        'استهالك' => 'استهلاك', 'إستهالك' => 'إستهلاك', 'اهالك' => 'اهلاك', 'إهالك' => 'إهلاك', 'خالل' => 'خلال', 'عالقة' => 'علاقة',
        'عالقه' => 'علاقه', 'تعديالت' => 'تعديلات', 'معامالت' => 'معاملات', 'عمالء' => 'عملاء', 'خالف' => 'خلاف', 'إصالح' => 'إصلاح',
        'اصالح' => 'اصلاح', 'آالت' => 'آلات', 'سجالت' => 'سجلات', 'مقاوالت' => 'مقاولات', 'تحصيالت' => 'تحصيلات', 'إحالل' => 'إحلال',
        'استقالل' => 'استقلال', 'إستقالل' => 'إستقلال', 'دالالت' => 'دلالات', 'مالءة' => 'ملاءة', 'إقفال' => 'إقفال', 'العالوات' => 'العلاوات',
        'عالوات' => 'علاوات', 'اإلهالك' => 'الإهلاك', 'تسهيالت' => 'تسهيلات', 'تحويالت' => 'تحويلات', 'تمويالت' => 'تمويلات', 'مالحظات' => 'ملاحظات',
        'إطالق' => 'إطلاق', 'اطالق' => 'اطلاق', 'إخالء' => 'إخلاء', 'إبالغ' => 'إبلاغ', 'صالحية' => 'صلاحية',
        'صالحيات' => 'صلاحيات', 'تشغيالت' => 'تشغيلات', 'أعالف' => 'أعلاف', 'إعالن' => 'إعلان', 'اعالن' => 'اعلان',
        'إعالنات' => 'إعلانات', 'اعالنات' => 'اعلانات', 'استالم' => 'استلام', 'إستالم' => 'إستلام', 'مستلزمات' => 'مستلزمات', 'إتالف' => 'إتلاف', 'اتالف' => 'اتلاف', 'إلغاء' => 'إلغاء', 'تكامل' => 'تكامل',
        'إجمالي' => 'إجمالي', 'أعمال' => 'أعمال', 'العمالت' => 'العملات', 'عمالت' => 'عملات', 'مدخالت' => 'مدخلات',
        'مخرجات' => 'مخرجات', 'رحالت' => 'رحلات', 'اتصاالت' => 'اتصالات', 'إتصاالت' => 'إتصالات', 'مراسالت' => 'مراسلات',
        'ال' => 'لا', 'وال' => 'ولا', 'كال' => 'كلا', 'الحقة' => 'لاحقة', 'الحقا' => 'لاحقا', 'الحقاً' => 'لاحقاً', 'ثالثة' => 'ثلاثة',
        'ثالث' => 'ثلاث', 'شامال' => 'شاملا', 'قابال' => 'قابلا', 'كفالء' => 'كفلاء', 'مالئمة' => 'ملائمة', 'مالئم' => 'ملائم', 'استالمه' => 'استلامه',
        'استالمها' => 'استلامها', 'عموالت' => 'عمولات', 'إغالق' => 'إغلاق', 'اغالق' => 'اغلاق', 'أصال' => 'أصلا', 'فضال' => 'فضلا',  'استبداالت' => 'استبدالات',
    ];

    /** Whether the text shows the reversed ligature for sure. */
    public static function broken(string $text): bool
    {
        return preg_match(self::BROKEN_START, $text) === 1;
    }

    /** The text repaired, when $force or the text itself shows the fault; else as it is. */
    public static function repair(string $text, bool $force = false): string
    {
        if (! $force && ! self::broken($text)) {
            return $text;
        }
        $text = (string) preg_replace(self::BROKEN_START, '$1ال$2', $text);
        // «لال» starting a word: «للا» (لِـ + الا…: «لالنخفاض» is «للانخفاض»).
        $text = (string) preg_replace('/(?<![\p{Arabic}])([وف]?)لال(?=\p{Arabic})/u', '$1للا', $text);
        // Whole words only (a prefix و ب ف ك ل or the article before them allowed).
        static $pattern = null, $map = null;
        if ($pattern === null) {
            $map = array_filter(self::WORDS, fn ($to, $from) => $to !== $from, ARRAY_FILTER_USE_BOTH);
            uksort($map, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
            $pattern = '/(?<![\p{Arabic}])((?:[وبفكل]|ال|وال|بال|لل|فال|كال)?)('.implode('|', array_map(fn ($w) => preg_quote($w, '/'), array_keys($map))).')(?![\p{Arabic}])/u';
        }

        return (string) preg_replace_callback($pattern, fn ($m) => $m[1].$map[$m[2]], $text);
    }
}
