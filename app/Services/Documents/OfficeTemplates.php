<?php

namespace App\Services\Documents;

use App\Models\Office;
use RuntimeException;
use ZipArchive;

/**
 * Each office's own documents (2026-12-27): an office replaces the platform's Word or Excel template of a statutory letter,
 * the auditor's report or the financial statements with its own (its letterhead, fonts, wording), and edits the wording of
 * the auditor's report and the representation letter. Its file is used for its clients only; the platform's stays the
 * default and comes back when the office removes its own.
 *
 * A file is accepted only if it keeps every marker the platform's template has (`${…}` values, `[[…]]` paragraph kinds, the
 * statements' line keys): the system fills those, and a template that lost one would print a document with a hole.
 * Files live in storage/app/private/office-templates/<office>/ (never public, never in git).
 */
final class OfficeTemplates
{
    /** The wording an office may change: config file => its editable keys (dot paths), labelled for the page. */
    public const TEXTS = [
        'auditor_report' => [
            'title' => 'عنوان التقرير',
            'opinion.unmodified.intro' => 'الرأي غير المعدل: الفقرة الأولى',
            'opinion.unmodified.opinion' => 'الرأي غير المعدل: فقرة الرأي',
            'opinion.qualified.intro' => 'الرأي المتحفظ: الفقرة الأولى',
            'opinion.qualified.opinion' => 'الرأي المتحفظ: فقرة الرأي',
            'opinion.adverse.intro' => 'الرأي المعارض: الفقرة الأولى',
            'opinion.adverse.opinion' => 'الرأي المعارض: فقرة الرأي',
            'opinion.disclaimer.intro' => 'الامتناع: الفقرة الأولى',
            'opinion.disclaimer.opinion' => 'الامتناع: فقرة الامتناع',
            'opinion.disclaimer.closing' => 'الامتناع: الفقرة الختامية',
            'basis.unmodified' => 'أساس الرأي (غير المعدل)',
            'basis.modified' => 'أساس الرأي (المعدل)',
            'going_concern.conclusion' => 'الاستمرارية: الفقرة الختامية',
            'emphasis.tail' => 'لفت الانتباه: جملة عدم تعديل الرأي',
            'management.p1' => 'مسؤوليات الإدارة: الفقرة الأولى',
            'management.p2' => 'مسؤوليات الإدارة: الاستمرارية',
            'management.governance' => 'مسؤوليات المكلفين بالحوكمة',
            'auditor.p1' => 'مسؤوليات المراجع: الفقرة الأولى',
            'auditor.p2' => 'مسؤوليات المراجع: الفقرة الثانية',
            'auditor.communication' => 'التواصل مع المكلفين بالحوكمة',
            'legal.none' => 'المادة 20: لا توجد مخالفات',
            'legal.some' => 'المادة 20: توجد مخالفات',
        ],
        'auditor_report_en' => [
            'title' => 'Report title',
            'opinion.unmodified.opinion' => 'Unmodified: opinion paragraph',
            'opinion.qualified.opinion' => 'Qualified: opinion paragraph',
            'opinion.adverse.opinion' => 'Adverse: opinion paragraph',
            'opinion.disclaimer.opinion' => 'Disclaimer: paragraph',
            'basis.unmodified' => 'Basis for opinion (unmodified)',
            'basis.modified' => 'Basis for opinion (modified)',
            'management.p1' => "Management's responsibilities: first paragraph",
            'auditor.p1' => "Auditor's responsibilities: first paragraph",
            'legal.none' => 'Article 20: no violations',
        ],
        'representation_letter' => [
            'intro.0' => 'خطاب الإفادة: المقدمة (عربي)',
            'intro.1' => 'Representation letter: introduction (English)',
            'closing.0' => 'خطاب الإفادة: الخاتمة (عربي)',
            'closing.1' => 'Representation letter: closing (English)',
        ],
    ];

    /**
     * The templates an office may replace: slug => [label, group, default path (resources), extension].
     *
     * @return array<string, array{label: string, group: string, path: string, ext: string}>
     */
    public static function catalogue(): array
    {
        $out = ['auditor-report' => ['label' => 'تقرير المراجع المستقل (القالب: الخطوط والترويسة وجدول التوقيع)', 'group' => 'report',
            'path' => 'templates/documents/auditor-report/base.docx', 'ext' => 'docx']];
        $version = (string) config('financial_statements.template_version', 'sa-ifrs-smes-3');
        $xlsx = config("financial_statements.templates.{$version}.xlsx.file", 'statements.xlsx');
        $out["statements-{$version}-xlsx"] = ['label' => 'القوائم المالية (Excel)', 'group' => 'statements', 'path' => "templates/{$version}/{$xlsx}", 'ext' => 'xlsx'];
        $out["statements-{$version}-notes"] = ['label' => 'الإيضاحات المتممة للقوائم المالية (Word)', 'group' => 'statements', 'path' => "templates/{$version}/notes.docx", 'ext' => 'docx'];
        foreach ((array) config('letters.letters') as $key => $l) {
            $out["letter-{$key}"] = ['label' => (string) $l['title'], 'group' => 'letters', 'path' => "templates/documents/letters/{$key}.docx", 'ext' => 'docx'];
        }

        return array_filter($out, fn ($t) => is_file(resource_path($t['path'])));
    }

    /** The file to fill: the office's own when it has one, else the platform's ($default, a full path). */
    public static function path(string $slug, string $default, ?int $officeId = null): string
    {
        $officeId ??= auth()->user()?->office_id;
        if ($officeId) {
            $own = self::storedPath((int) $officeId, $slug);
            if ($own !== null && is_file($own)) {
                return $own;
            }
        }

        return $default;
    }

    public static function storedPath(int $officeId, string $slug): ?string
    {
        $t = self::catalogue()[$slug] ?? null;

        return $t ? storage_path("app/private/office-templates/{$officeId}/{$slug}.{$t['ext']}") : null;
    }

    /** The office's wording over the platform's, for this request (config is per request). */
    public static function applyTexts(?int $officeId): void
    {
        static $applied = [];
        $officeId ??= auth()->user()?->office_id;
        if (! $officeId || isset($applied[$officeId])) {
            return;
        }
        $applied[$officeId] = true;
        $profile = (array) (Office::find($officeId)?->profile ?? []);
        $texts = (array) ($profile['report_texts'] ?? []);
        foreach (self::TEXTS as $file => $keys) {
            foreach ((array) ($texts[$file] ?? []) as $key => $text) {
                if (isset($keys[$key]) && is_string($text) && trim($text) !== '') {
                    config(["{$file}.{$key}" => $text]);
                }
            }
        }
    }

    /**
     * What a file lacks of the platform's template: the markers it must keep.
     *
     * @return list<string>
     */
    public static function missingMarkers(string $slug, string $uploaded): array
    {
        $t = self::catalogue()[$slug] ?? throw new RuntimeException('Unknown template.');
        $need = self::markers(resource_path($t['path']), $t['ext']);
        $have = self::markers($uploaded, $t['ext']);

        return array_values(array_diff($need, $have));
    }

    /** The placeholders («:company») a wording must keep: those of the platform's text. */
    public static function missingPlaceholders(string $default, string $text): array
    {
        preg_match_all('/:[a-z_]+/', $default, $a);
        preg_match_all('/:[a-z_]+/', $text, $b);

        return array_values(array_diff(array_unique($a[0]), array_unique($b[0])));
    }

    /** @return list<string> the markers of a template: `${…}`, `[[…]]`, and (Excel) the statements' line keys */
    public static function markers(string $file, string $ext): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Not a valid file.');
        }
        $text = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($ext === 'docx' && preg_match('#^word/(document|header\d*|footer\d*)\.xml$#', $name)) {
                $xml = (string) $zip->getFromIndex($i);
                // A marker may run across several runs: the text of each paragraph, joined.
                foreach (preg_split('#</w:p>#', $xml) as $p) {
                    $text .= html_entity_decode(strip_tags(preg_replace('#<w:tab/>#', ' ', $p)), ENT_QUOTES | ENT_XML1, 'UTF-8')."\n";
                }
            }
            if ($ext === 'xlsx' && ($name === 'xl/sharedStrings.xml' || str_starts_with($name, 'xl/worksheets/sheet'))) {
                $text .= html_entity_decode(strip_tags(str_replace(['</t>', '</v>'], ["</t>\n", "</v>\n"], (string) $zip->getFromIndex($i))), ENT_QUOTES | ENT_XML1, 'UTF-8')."\n";
            }
        }
        $zip->close();
        preg_match_all('/\$\{[^}\n]+\}|\[\[[^\]\n]+\]\]/u', $text, $m);
        $out = $m[0];
        if ($ext === 'xlsx') {
            preg_match_all('/^(?:sofp|is|cf|soce|data|ppe)\.[a-z0-9_.]+$/m', $text, $k);
            $out = [...$out, ...$k[0]];
        }

        return array_values(array_unique($out));
    }
}
