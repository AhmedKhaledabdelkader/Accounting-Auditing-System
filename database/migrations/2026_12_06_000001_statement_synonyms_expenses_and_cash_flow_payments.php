<?php

use App\Services\Statements\LineCatalogue;
use App\Services\Statements\StatementSynonyms;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reading last year's statements (2026-12-06, مصنع الجزيرة): a wording now reads «مصاريف» as «مصروفات»
 * (StatementSynonyms::wording), so every saved wording is worked out again; one that now is a line's own wording, or
 * another synonym's, goes. The starting list's new wordings are added (selling expenses, and the cash flow's provisions
 * change, end-of-service and zakat paid, PPE disposals); the older ones a user deleted stay deleted.
 */
return new class extends Migration
{
    /** The starting list's wordings added with this migration. */
    private const NEW = ['المصروفات البيعية والتسويقية', 'المصروفات البيعية والتوزيعية', 'التغير في المخصصات',
        'المسدد من مخصص مكافأة نهاية الخدمة للموظفين', 'المسدد من مخصص مكافأة نهاية الخدمة', 'المدفوع من مخصص مكافأة نهاية الخدمة',
        'مكافأة نهاية الخدمة المدفوعة', 'المسدد من مخصص الزكاة', 'المدفوع من مخصص الزكاة', 'زكاة مدفوعة',
        'استبعادات الممتلكات والآلات والمعدات', 'المتحصل من بيع ممتلكات وآلات ومعدات'];

    public function up(): void
    {
        $catalogue = new LineCatalogue;
        $own = [];
        $seen = [];
        $keep = [];
        foreach (DB::table('statement_synonyms')->orderBy('id')->get() as $row) {
            $own[$row->statement] ??= array_values(StatementSynonyms::own($catalogue, $row->statement));
            $wording = StatementSynonyms::wording($row->label);
            if (in_array($wording, $own[$row->statement], true) || isset($seen[$row->statement][$wording])) {
                DB::table('statement_synonyms')->where('id', $row->id)->delete();
                continue;
            }
            $seen[$row->statement][$wording] = true;
            $keep[$row->id] = $wording;
        }
        // Two wordings may swap (one row's new wording another's old): each set aside first, then written.
        foreach (array_keys($keep) as $id) {
            DB::table('statement_synonyms')->where('id', $id)->update(['wording' => "#{$id}"]);
        }
        foreach ($keep as $id => $wording) {
            DB::table('statement_synonyms')->where('id', $id)->update(['wording' => $wording]);
        }
        $now = now();
        foreach (StatementSynonyms::initial() as $s) {
            if (in_array($s['label'], self::NEW, true) && ! isset($seen[$s['statement']][$s['wording']])) {
                DB::table('statement_synonyms')->insert($s + ['created_at' => $now, 'updated_at' => $now]);
                $seen[$s['statement']][$s['wording']] = true;
            }
        }
    }

    public function down(): void
    {
        // The wordings stay as worked out: the older rule read them the same or less.
    }
};
