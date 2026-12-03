<?php

namespace App\Support;

use DateTimeInterface;

/**
 * Dates in Arabic for documents: the Gregorian «27 أبريل 2025م» and the Hijri «29 شوال 1446هـ». PHP here has no intl, so the
 * Hijri date is the tabular (arithmetic) Islamic calendar: it can be a day off the Umm al-Qura calendar, which is why every
 * document that prints it lets the user type the Hijri date instead.
 */
final class Hijri
{
    public const MONTHS = ['محرم', 'صفر', 'ربيع الأول', 'ربيع الآخر', 'جمادى الأولى', 'جمادى الآخرة', 'رجب', 'شعبان', 'رمضان', 'شوال', 'ذو القعدة', 'ذو الحجة'];
    public const GREGORIAN = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    /** @return array{0: int, 1: int, 2: int} year, month, day */
    public static function fromGregorian(int $y, int $m, int $d): array
    {
        // Julian day number of the Gregorian date.
        $a = intdiv(14 - $m, 12);
        $yy = $y + 4800 - $a;
        $mm = $m + 12 * $a - 3;
        $jd = $d + intdiv(153 * $mm + 2, 5) + 365 * $yy + intdiv($yy, 4) - intdiv($yy, 100) + intdiv($yy, 400) - 32045;
        // Tabular Islamic calendar (epoch 16 July 622, Julian day 1948440).
        $l = $jd - 1948440 + 10632;
        $n = intdiv($l - 1, 10631);
        $l = $l - 10631 * $n + 354;
        $j = intdiv(10985 - $l, 5316) * intdiv(50 * $l, 17719) + intdiv($l, 5670) * intdiv(43 * $l, 15238);
        $l = $l - intdiv(30 - $j, 15) * intdiv(17719 * $j, 50) - intdiv($j, 16) * intdiv(15238 * $j, 43) + 29;
        $month = intdiv(24 * $l, 709);
        $day = $l - intdiv(709 * $month, 24);
        $year = 30 * $n + $j - 30;

        return [$year, $month, $day];
    }

    public static function text(DateTimeInterface $date): string
    {
        [$y, $m, $d] = self::fromGregorian((int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j'));

        return $d.' '.self::MONTHS[$m - 1].' '.$y.'هـ';
    }

    /** «27 أبريل 2025م» */
    public static function gregorian(DateTimeInterface $date): string
    {
        return $date->format('j').' '.self::GREGORIAN[(int) $date->format('n') - 1].' '.$date->format('Y').'م';
    }
}
