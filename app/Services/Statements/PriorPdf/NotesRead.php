<?php

namespace App\Services\Statements\PriorPdf;

/**
 * Last year's notes as they were read from the PDF, for the accountant to check against the file page by page: every
 * note and part in order (its number as printed, its title, its page, how deep it sits), its paragraphs in full, its
 * tables as copied (headers, labels, cells as printed) and the statement line it explains. Titles and labels carry the
 * wording corrections the accountant keeps (Wording::apply), as everywhere else.
 */
final class NotesRead
{
    /**
     * @param array|null $doc PriorPdfReader::process() (null: nothing read yet)
     * @param array<string, string> $choices the wording choices (`wording_choices`)
     * @return list<array{id: int, number: ?string, printed: ?string, title: string, page: int, depth: int, slip: bool,
     *         paragraphs: list<string>, tables: list<array>, line: ?array{statement: string, label: string, by: list<string>}}>
     */
    public static function of(?array $doc, array $choices = []): array
    {
        if ($doc === null || ! isset($doc['sections'])) {
            return [];
        }
        $corrections = $doc['corrections'] ?? [];
        $word = fn (?string $t) => $t === null ? null : Wording::apply($t, $corrections, $choices);
        $lines = [];
        foreach ($doc['links'] ?? [] as $l) {
            if ($l['section'] !== null) {
                $lines[$l['section']] ??= ['statement' => $l['statement'], 'label' => $word($doc['statements'][$l['statement']]['rows'][$l['row']]['label'] ?? ''), 'by' => $l['by']];
            }
        }
        $out = [];
        foreach ($doc['sections'] as $s) {
            $depth = 0;
            for ($p = $s['parent']; $p !== null; $p = $doc['sections'][$p]['parent'] ?? null) {
                $depth++;
            }
            $out[] = ['id' => $s['id'], 'number' => $s['number'], 'printed' => $s['printed'], 'title' => $word($s['title']), 'page' => $s['page'], 'depth' => $depth,
                'slip' => $s['slip'], 'paragraphs' => array_values($s['paragraphs']),
                'tables' => array_values(array_filter(array_map(fn ($id) => isset($doc['tables'][$id]) ? self::table($doc['tables'][$id], $word) : null, $s['tables']))),
                'line' => $lines[$s['id']] ?? null];
        }

        return $out;
    }

    /** A table as printed: its title, headers, and each row's label, note and cells (the text read, «-» kept). */
    private static function table(array $t, callable $word): array
    {
        return ['page' => $t['page'], 'title' => $t['title'] ?? null, 'columns' => array_map(fn ($c) => $word($c['header']), $t['columns']),
            'rows' => array_map(fn ($r) => ['label' => $word($r['label']), 'note' => $r['note'] ?? null, 'kind' => $r['kind'] ?? 'line',
                'cells' => array_map(fn ($c) => $c['raw'], $r['cells'])], $t['rows'])];
    }
}
