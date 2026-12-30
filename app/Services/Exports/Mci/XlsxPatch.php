<?php

namespace App\Services\Exports\Mci;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * A workbook changed cell by cell in its own XML (2026-12-27, the MCI «قوائم» iFile): every part the iFile add-in reads (its
 * very hidden sheets, defined names, custom properties, ribbon, validations) stays byte for byte as the template has it. Only
 * the sheets whose cells change are written again; a text goes in as an inline string (the shared strings stay untouched), a
 * formula keeps its formula and gets the value it works out to, and Excel recalculates everything when the file is opened.
 */
final class XlsxPatch
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private ZipArchive $zip;
    private string $path;
    /** @var array<string, string> sheet name → part path (xl/worksheets/sheetN.xml) */
    private array $parts = [];
    /** @var array<string, DOMDocument> */
    private array $docs = [];
    /** @var array<string, array<string, DOMElement>> part → coord → cell */
    private array $cells = [];
    /** @var array<string, array<int, DOMElement>> part → row number → row */
    private array $rows = [];
    /** @var list<string> */
    private array $shared = [];
    /** @var array<string, array<string, array{0: string, 1: string}>> part → shared formula index → [its first cell, its text] */
    private array $masters = [];
    private array $dirty = [];

    public function __construct(string $template)
    {
        $this->path = tempnam(sys_get_temp_dir(), 'mci');
        if (! copy($template, $this->path)) {
            throw new RuntimeException('The MCI template could not be copied.');
        }
        $this->zip = new ZipArchive();
        if ($this->zip->open($this->path) !== true) {
            throw new RuntimeException('The MCI template is not a workbook.');
        }
        $this->readParts();
        $this->readShared();
    }

    public function __destruct()
    {
        @unlink($this->path);
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->parts);
    }

    public function hasSheet(string $sheet): bool
    {
        return isset($this->parts[$sheet]);
    }

    /** Every cell of a sheet: coord → [value (string|float|null), formula (?string)]. */
    public function cells(string $sheet): array
    {
        $part = $this->part($sheet);
        $out = [];
        foreach ($this->cells[$part] as $coord => $c) {
            $out[$coord] = [$this->valueOf($c), $this->formulaOf($c)];
        }

        return $out;
    }

    public function value(string $sheet, string $coord): string|float|null
    {
        $c = $this->cells[$this->part($sheet)][$coord] ?? null;

        return $c ? $this->valueOf($c) : null;
    }

    public function formula(string $sheet, string $coord): ?string
    {
        $c = $this->cells[$this->part($sheet)][$coord] ?? null;

        return $c ? $this->formulaOf($c) : null;
    }

    /** A number or a text in a cell (never over a formula: its value only, see cached()). Null empties it, its style kept. */
    public function set(string $sheet, string $coord, string|int|float|null $value): void
    {
        $part = $this->part($sheet);
        $c = $this->cell($part, $coord);
        if ($this->formulaOf($c) !== null) {
            throw new RuntimeException("{$sheet}!{$coord} holds a formula.");
        }
        $this->clear($c);
        if ($value === null || $value === '') {
            $c->removeAttribute('t');
        } elseif (is_string($value)) {
            $c->setAttribute('t', 'inlineStr');
            $is = $c->ownerDocument->createElementNS(self::NS, 'is');
            $t = $c->ownerDocument->createElementNS(self::NS, 't');
            $t->appendChild($c->ownerDocument->createTextNode($value));
            if ($value !== trim($value)) {
                $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            }
            $is->appendChild($t);
            $c->appendChild($is);
        } else {
            $c->removeAttribute('t');
            $c->appendChild($c->ownerDocument->createElementNS(self::NS, 'v', self::number($value)));
        }
        $this->dirty[$part] = true;
    }

    /** The value a formula cell shows until Excel recalculates it (a number; null leaves none). */
    public function cached(string $sheet, string $coord, ?float $value): void
    {
        $part = $this->part($sheet);
        $c = $this->cells[$part][$coord] ?? null;
        if (! $c || $this->formulaOf($c) === null) {
            return;
        }
        foreach (iterator_to_array($c->childNodes) as $n) {
            if ($n instanceof DOMElement && $n->localName === 'v') {
                $c->removeChild($n);
            }
        }
        $c->removeAttribute('t');
        if ($value !== null) {
            $c->appendChild($c->ownerDocument->createElementNS(self::NS, 'v', self::number($value)));
        }
        $this->dirty[$part] = true;
    }

    /** The file: changed sheets written back, Excel asked to recalculate on open, the template's own folder path dropped. */
    public function save(): string
    {
        foreach (array_keys($this->dirty) as $part) {
            $this->zip->addFromString($part, $this->docs[$part]->saveXML());
        }
        $wb = $this->zip->getFromName('xl/workbook.xml');
        // fullCalcOnLoad: every formula again when the file opens (the iFile add-in reads what Excel worked out).
        $wb = preg_replace_callback('/<calcPr\b([^>]*?)(\/?)>/', function ($m) {
            $attrs = preg_replace('/\s(fullCalcOnLoad|forceFullCalc)="[^"]*"/', '', $m[1]);

            return '<calcPr'.$attrs.' fullCalcOnLoad="1"'.$m[2].'>';
        }, $wb, 1);
        // The path of the folder the template was last saved in (another office's): not ours to pass on.
        $wb = preg_replace('/<mc:AlternateContent[^>]*><mc:Choice Requires="x15"><x15ac:absPath[^>]*\/><\/mc:Choice><\/mc:AlternateContent>/', '', $wb);
        $this->zip->addFromString('xl/workbook.xml', $wb);
        $core = $this->zip->getFromName('docProps/core.xml');
        if ($core !== false) {
            $core = preg_replace(['/<dc:creator>[^<]*<\/dc:creator>/', '/<cp:lastModifiedBy>[^<]*<\/cp:lastModifiedBy>/'], ['<dc:creator></dc:creator>', '<cp:lastModifiedBy></cp:lastModifiedBy>'], $core);
            $this->zip->addFromString('docProps/core.xml', $core);
        }
        $this->zip->close();
        $bytes = file_get_contents($this->path);
        $this->zip->open($this->path);

        return $bytes;
    }

    /* ---------- reading ---------- */

    private function readParts(): void
    {
        $wb = new DOMDocument();
        $wb->loadXML($this->zip->getFromName('xl/workbook.xml'));
        $rels = new DOMDocument();
        $rels->loadXML($this->zip->getFromName('xl/_rels/workbook.xml.rels'));
        $targets = [];
        foreach ($rels->getElementsByTagName('Relationship') as $r) {
            $t = $r->getAttribute('Target');
            $targets[$r->getAttribute('Id')] = str_starts_with($t, '/') ? ltrim($t, '/') : 'xl/'.$t;
        }
        foreach ($wb->getElementsByTagNameNS(self::NS, 'sheet') as $s) {
            $id = $s->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if (isset($targets[$id])) {
                $this->parts[$s->getAttribute('name')] = $targets[$id];
            }
        }
    }

    private function readShared(): void
    {
        $xml = $this->zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return;
        }
        $doc = new DOMDocument();
        $doc->loadXML($xml, LIBXML_PARSEHUGE);
        foreach ($doc->getElementsByTagNameNS(self::NS, 'si') as $si) {
            $text = '';
            foreach ($si->getElementsByTagNameNS(self::NS, 't') as $t) {
                // Phonetic runs (rPh) are not the text.
                if ($t->parentNode instanceof DOMElement && $t->parentNode->localName === 'rPh') {
                    continue;
                }
                $text .= $t->textContent;
            }
            $this->shared[] = $text;
        }
    }

    private function part(string $sheet): string
    {
        $part = $this->parts[$sheet] ?? throw new RuntimeException("The MCI template has no sheet «{$sheet}».");
        if (! isset($this->docs[$part])) {
            $doc = new DOMDocument();
            $doc->preserveWhiteSpace = true;
            $doc->loadXML($this->zip->getFromName($part), LIBXML_PARSEHUGE);
            $this->docs[$part] = $doc;
            $this->cells[$part] = $this->rows[$part] = [];
            $this->masters[$part] = [];
            foreach ($doc->getElementsByTagNameNS(self::NS, 'row') as $row) {
                $this->rows[$part][(int) $row->getAttribute('r')] = $row;
                foreach ($row->childNodes as $c) {
                    if ($c instanceof DOMElement && $c->localName === 'c') {
                        $this->cells[$part][$c->getAttribute('r')] = $c;
                        foreach ($c->childNodes as $f) {
                            if ($f instanceof DOMElement && $f->localName === 'f' && $f->getAttribute('t') === 'shared' && $f->hasAttribute('ref') && $f->textContent !== '') {
                                $this->masters[$part][$f->getAttribute('si')] = [$c->getAttribute('r'), $f->textContent];
                            }
                        }
                    }
                }
            }
        }

        return $part;
    }

    private function valueOf(DOMElement $c): string|float|null
    {
        $type = $c->getAttribute('t');
        if ($type === 'inlineStr') {
            return $c->getElementsByTagNameNS(self::NS, 'is')->item(0)?->textContent;
        }
        $v = null;
        foreach ($c->childNodes as $n) {
            if ($n instanceof DOMElement && $n->localName === 'v') {
                $v = $n->textContent;
            }
        }
        if ($v === null) {
            return null;
        }

        return match ($type) {
            's' => $this->shared[(int) $v] ?? null,
            'str', 'e' => $v,
            'b' => (float) $v,
            default => is_numeric($v) ? (float) $v : $v,
        };
    }

    private function formulaOf(DOMElement $c): ?string
    {
        foreach ($c->childNodes as $n) {
            if ($n instanceof DOMElement && $n->localName === 'f') {
                if ($n->textContent !== '') {
                    return '='.$n->textContent;
                }
                // A cell of a shared formula: the first cell's formula, moved to this cell.
                $part = $this->partOf($c);
                $master = $part !== null && $n->getAttribute('t') === 'shared' ? ($this->masters[$part][$n->getAttribute('si')] ?? null) : null;

                return $master ? '='.self::moved($master[1], $master[0], $c->getAttribute('r')) : '=';
            }
        }

        return null;
    }

    private function partOf(DOMElement $c): ?string
    {
        foreach ($this->docs as $part => $doc) {
            if ($c->ownerDocument === $doc) {
                return $part;
            }
        }

        return null;
    }

    /** A formula's relative references moved from one cell to another (absolute parts, with $, stay). */
    public static function moved(string $formula, string $from, string $to): string
    {
        preg_match('/^([A-Z]+)(\d+)$/', $from, $a);
        preg_match('/^([A-Z]+)(\d+)$/', $to, $b);
        $dc = self::column($b[1]) - self::column($a[1]);
        $dr = (int) $b[2] - (int) $a[2];
        // Not inside a quoted text or a sheet name.
        $parts = preg_split('/("[^"]*"|\'[^\']*\')/', $formula, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $piece) {
            if ($i % 2 === 1) {
                continue;
            }
            $parts[$i] = preg_replace_callback('/(?<![A-Za-z_\d])(\$?)([A-Z]{1,3})(\$?)(\d+)(?![\d(])/', function ($m) use ($dc, $dr) {
                $col = $m[1] === '$' ? $m[2] : self::letters(self::column($m[2]) + $dc);
                $row = $m[3] === '$' ? $m[4] : (string) ((int) $m[4] + $dr);

                return $m[1].$col.$m[3].$row;
            }, $piece);
        }

        return implode('', $parts);
    }

    /** The cell, made (in its row, in column order) when the sheet has none there. */
    private function cell(string $part, string $coord): DOMElement
    {
        if (isset($this->cells[$part][$coord])) {
            return $this->cells[$part][$coord];
        }
        preg_match('/^([A-Z]+)(\d+)$/', $coord, $m) || throw new RuntimeException("Bad cell {$coord}.");
        $rowNo = (int) $m[2];
        $doc = $this->docs[$part];
        $row = $this->rows[$part][$rowNo] ?? null;
        if (! $row) {
            $data = $doc->getElementsByTagNameNS(self::NS, 'sheetData')->item(0);
            $row = $doc->createElementNS(self::NS, 'row');
            $row->setAttribute('r', (string) $rowNo);
            $next = null;
            foreach ($this->rows[$part] as $n => $r) {
                if ($n > $rowNo && ($next === null || $n < (int) $next->getAttribute('r'))) {
                    $next = $r;
                }
            }
            $next ? $data->insertBefore($row, $next) : $data->appendChild($row);
            $this->rows[$part][$rowNo] = $row;
        }
        $c = $doc->createElementNS(self::NS, 'c');
        $c->setAttribute('r', $coord);
        // The row's style for its cells, if it has one.
        if ($row->getAttribute('customFormat') === '1' && $row->hasAttribute('s')) {
            $c->setAttribute('s', $row->getAttribute('s'));
        }
        $col = self::column($m[1]);
        $before = null;
        foreach ($row->childNodes as $n) {
            if ($n instanceof DOMElement && $n->localName === 'c' && self::column(preg_replace('/\d+/', '', $n->getAttribute('r'))) > $col) {
                $before = $n;
                break;
            }
        }
        $before ? $row->insertBefore($c, $before) : $row->appendChild($c);
        $this->cells[$part][$coord] = $c;

        return $c;
    }

    private function clear(DOMElement $c): void
    {
        foreach (iterator_to_array($c->childNodes) as $n) {
            $c->removeChild($n);
        }
    }

    public static function column(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n;
    }

    public static function letters(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $s = chr(65 + $m).$s;
            $n = intdiv($n - 1, 26);
        }

        return $s;
    }

    private static function number(int|float $v): string
    {
        if (is_int($v) || floor($v) == $v && abs($v) < 1e15) {
            return (string) (int) round($v);
        }

        return rtrim(rtrim(sprintf('%.6F', $v), '0'), '.');
    }
}
