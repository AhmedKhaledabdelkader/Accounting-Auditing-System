<?php

namespace App\Services\Documents;

use RuntimeException;
use ZipArchive;

/**
 * A Word file written from scratch (2026-12-27): headings, paragraphs, bullets, tables without borders and page breaks, in
 * one direction (Arabic right to left, English left to right). For the documents that have no office template: the English
 * auditor's report and the management representation letter in both languages.
 */
final class SimpleDocx
{
    private array $body = [];

    public function __construct(private bool $rtl = true, private string $font = 'Arial', private int $size = 12) {}

    public function title(string $text): self
    {
        return $this->para($text, ['bold' => true, 'align' => 'center', 'size' => $this->size + 4, 'after' => 240]);
    }

    public function heading(string $text): self
    {
        return $this->para($text, ['bold' => true, 'before' => 200, 'after' => 80, 'keep' => true]);
    }

    public function bullet(string $text): self
    {
        return $this->para('•'."\t".$text, ['indent' => 360, 'hanging' => 360]);
    }

    public function numbered(int $n, string $text): self
    {
        return $this->para($n.'.'."\t".$text, ['indent' => 425, 'hanging' => 425]);
    }

    public function blank(int $count = 1): self
    {
        for ($i = 0; $i < $count; $i++) {
            $this->body[] = '<w:p>'.$this->pPr([]).'</w:p>';
        }

        return $this;
    }

    public function pageBreak(): self
    {
        $this->body[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';

        return $this;
    }

    /**
     * @param array{bold?: bool, italic?: bool, underline?: bool, align?: string, size?: int, before?: int, after?: int, indent?: int, hanging?: int, keep?: bool} $o
     */
    public function para(string $text, array $o = []): self
    {
        $runs = [];
        foreach (preg_split('/\R/u', $text) as $i => $line) {
            if ($i > 0) {
                $runs[] = '<w:r>'.$this->rPr($o).'<w:br/></w:r>';
            }
            // A tab stays a tab (bullets and numbers).
            foreach (explode("\t", $line) as $j => $part) {
                if ($j > 0) {
                    $runs[] = '<w:r>'.$this->rPr($o).'<w:tab/></w:r>';
                }
                if ($part !== '') {
                    $runs[] = '<w:r>'.$this->rPr($o).'<w:t xml:space="preserve">'.self::esc($part).'</w:t></w:r>';
                }
            }
        }
        $this->body[] = '<w:p>'.$this->pPr($o).implode('', $runs).'</w:p>';

        return $this;
    }

    /**
     * A table without borders (signatures, a short list of figures).
     *
     * @param list<list<string>> $rows
     * @param list<int> $widths in twentieths of a point
     * @param array{bold_first_row?: bool, borders?: bool, align?: list<string>} $o
     */
    public function table(array $rows, array $widths, array $o = []): self
    {
        $border = ($o['borders'] ?? false) ? 'single' : 'nil';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="'.array_sum($widths).'" w:type="dxa"/>'.($this->rtl ? '<w:bidiVisual/>' : '').
            '<w:tblBorders>'.implode('', array_map(fn ($s) => "<w:{$s} w:val=\"{$border}\" w:sz=\"4\" w:space=\"0\" w:color=\"999999\"/>", ['top', 'left', 'bottom', 'right', 'insideH', 'insideV'])).
            '</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>'.implode('', array_map(fn ($w) => '<w:gridCol w:w="'.$w.'"/>', $widths)).'</w:tblGrid>';
        foreach ($rows as $r => $cells) {
            $xml .= '<w:tr>';
            foreach ($widths as $c => $w) {
                $po = ['bold' => ($o['bold_first_row'] ?? false) && $r === 0, 'align' => $o['align'][$c] ?? 'start', 'after' => 40];
                $lines = preg_split('/\R/u', (string) ($cells[$c] ?? ''));
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$w.'" w:type="dxa"/></w:tcPr>';
                foreach ($lines as $line) {
                    $xml .= '<w:p>'.$this->pPr($po).($line !== '' ? '<w:r>'.$this->rPr($po).'<w:t xml:space="preserve">'.self::esc($line).'</w:t></w:r>' : '').'</w:p>';
                }
                $xml .= '</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        $this->body[] = $xml.'</w:tbl>';

        return $this;
    }

    public function bytes(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Word file could not be written.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/></Relationships>');
        $half = $this->size * 2;
        $zip->addFromString('word/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="'.$this->font.'" w:hAnsi="'.$this->font.'" w:cs="'.$this->font.'" w:eastAsia="'.$this->font.'"/><w:sz w:val="'.$half.'"/><w:szCs w:val="'.$half.'"/><w:lang w:val="'.($this->rtl ? 'ar-SA' : 'en-GB').'" w:bidi="ar-SA"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>');
        $zip->addFromString('word/settings.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:defaultTabStop w:val="425"/><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>');
        $sect = '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1300" w:bottom="1300" w:left="1300" w:header="709" w:footer="709" w:gutter="0"/>'.($this->rtl ? '<w:bidi/>' : '').'</w:sectPr>';
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.implode('', $this->body).$sect.'</w:body></w:document>');
        $zip->close();
        $bytes = file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private function pPr(array $o): string
    {
        $align = match ($o['align'] ?? 'both') {
            'center' => 'center',
            'start' => $this->rtl ? 'right' : 'left',
            'end' => $this->rtl ? 'left' : 'right',
            default => 'both',
        };
        $ind = isset($o['indent']) ? '<w:ind w:'.($this->rtl ? 'right' : 'left').'="'.$o['indent'].'"'.(isset($o['hanging']) ? ' w:hanging="'.$o['hanging'].'"' : '').'/>' : '';

        return '<w:pPr>'.(($o['keep'] ?? false) ? '<w:keepNext/>' : '').($this->rtl ? '<w:bidi/>' : '').
            '<w:spacing w:before="'.($o['before'] ?? 0).'" w:after="'.($o['after'] ?? 120).'"/>'.$ind.'<w:jc w:val="'.$align.'"/></w:pPr>';
    }

    private function rPr(array $o): string
    {
        $half = (($o['size'] ?? $this->size)) * 2;

        return '<w:rPr>'.(($o['bold'] ?? false) ? '<w:b/><w:bCs/>' : '').(($o['italic'] ?? false) ? '<w:i/><w:iCs/>' : '').
            (($o['underline'] ?? false) ? '<w:u w:val="single"/>' : '').'<w:sz w:val="'.$half.'"/><w:szCs w:val="'.$half.'"/>'.($this->rtl ? '<w:rtl/>' : '').'</w:rPr>';
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
