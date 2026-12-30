<?php

namespace App\Services\Documents;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * A Word document filled from a template, edited as XML (DOM) so the template's layout, right-to-left paragraphs, fonts,
 * headers and letterhead stay as they are. The template marks what changes:
 *
 * - `${key}`: a value. The marker may run across several runs of a paragraph (Word splits text as it likes): the value takes
 *   the formatting of the run where the marker starts. A key with no value is left as it is (so a missing value shows).
 * - `${if:key}` … `${/if:key}`: paragraphs kept only when the flag is true; each marker is a paragraph of its own and goes.
 * - `${key.field}` in a table row: the row is repeated for each item of the list `key` (the row goes when the list is empty).
 * - repeat(): the whole body once per item (one confirmation per party), a page break between them.
 *
 * Comments the template's authors left are dropped. Nothing here knows what the document is about.
 */
final class Docx
{
    public const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const XML = 'http://www.w3.org/XML/1998/namespace';

    /** @var array<string, string> */
    private array $parts = [];
    public DOMDocument $dom;
    public DOMXPath $xp;

    public static function open(string $path): self
    {
        $zip = new ZipArchive;
        if (! is_file($path) || $zip->open($path) !== true) {
            throw new RuntimeException("Can't read the template {$path}");
        }
        $doc = new self;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $doc->parts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        $zip->close();
        $doc->dom = new DOMDocument;
        $doc->dom->loadXML($doc->parts['word/document.xml'], LIBXML_NONET | LIBXML_PARSEHUGE);
        $doc->xp = new DOMXPath($doc->dom);
        $doc->xp->registerNamespace('w', self::W);

        return $doc;
    }

    public function body(): DOMElement
    {
        return $this->xp->query('/w:document/w:body')->item(0);
    }

    /** The document as a .docx file's bytes. */
    public function bytes(): string
    {
        $this->parts['word/document.xml'] = $this->dom->saveXML();
        $this->dropComments();
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($this->parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /* ---------- values ---------- */

    /** Fills `${key}` everywhere (body, headers, footers) or under $scope. */
    public function fill(array $values, ?DOMNode $scope = null): void
    {
        foreach ($scope === null ? $this->xp->query('//w:p') : $this->xp->query('.//w:p', $scope) as $p) {
            $this->fillParagraph($p, $values);
        }
        if ($scope === null) {
            foreach (array_keys($this->parts) as $name) {
                if (preg_match('#^word/(header|footer)\d*\.xml$#', $name) && str_contains($this->parts[$name], '${')) {
                    $this->parts[$name] = $this->fillPart($this->parts[$name], $values);
                }
            }
        }
    }

    private function fillPart(string $xml, array $values): string
    {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', self::W);
        foreach ($xp->query('//w:p') as $p) {
            $this->fillParagraph($p, $values, $xp);
        }

        return $dom->saveXML();
    }

    public function fillParagraph(DOMElement $p, array $values, ?DOMXPath $xp = null): void
    {
        $from = 0;
        while (true) {
            $text = self::text($p, $xp ?? $this->xp);
            if (! preg_match('/\$\{([^{}]+)\}/u', $text, $m, PREG_OFFSET_CAPTURE, $from)) {
                return;
            }
            $key = $m[1][0];
            $start = mb_strlen(substr($text, 0, $m[0][1]));
            $length = mb_strlen($m[0][0]);
            if (! array_key_exists($key, $values) || is_array($values[$key])) {
                $from = $m[0][1] + strlen($m[0][0]);
                continue;
            }
            $value = self::scalar($values[$key]);
            self::replaceSpan($p, $start, $length, $value, $xp ?? $this->xp);
            $from = strlen(mb_substr(self::text($p, $xp ?? $this->xp), 0, $start + mb_strlen($value)));
        }
    }

    private static function scalar(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'نعم' : 'لا',
            default     => (string) $v,
        };
    }

    /** The paragraph's text (its own runs, not those of a paragraph nested in a text box). */
    public static function text(DOMElement $p, DOMXPath $xp): string
    {
        return implode('', array_map(fn ($t) => $t->textContent, self::texts($p, $xp)));
    }

    /** @return list<DOMElement> the paragraph's own w:t */
    private static function texts(DOMElement $p, DOMXPath $xp): array
    {
        $out = [];
        foreach ($xp->query('.//w:t', $p) as $t) {
            $owner = $t->parentNode;
            while ($owner !== null && ! ($owner instanceof DOMElement && $owner->localName === 'p' && $owner->namespaceURI === self::W)) {
                $owner = $owner->parentNode;
            }
            if ($owner !== null && $owner->isSameNode($p)) {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** Characters [start, start+length) of the paragraph's text become $value, in the run where they start. */
    private static function replaceSpan(DOMElement $p, int $start, int $length, string $value, DOMXPath $xp): void
    {
        $end = $start + $length;
        $pos = 0;
        $first = true;
        foreach (self::texts($p, $xp) as $t) {
            $s = $t->textContent;
            $len = mb_strlen($s);
            [$a, $b] = [$pos, $pos + $len];
            $pos = $b;
            if ($b <= $start && ! ($first && $len === 0 && $a === $start)) {
                continue;
            }
            if ($a >= $end && ! $first) {
                break;
            }
            $lo = max($start, $a) - $a;
            $hi = min($end, $b) - $a;
            $new = $first ? mb_substr($s, 0, $lo).$value.mb_substr($s, $hi) : mb_substr($s, 0, $lo).mb_substr($s, $hi);
            $first = false;
            $t->nodeValue = '';
            $t->appendChild($t->ownerDocument->createTextNode($new));
            $t->setAttributeNS(self::XML, 'xml:space', 'preserve');
        }
    }

    /** Sets a paragraph's whole text, in its first run's formatting (the other runs go). */
    public function setText(DOMElement $p, string $text): void
    {
        $runs = [];
        foreach ($this->xp->query('./w:r|./w:hyperlink/w:r|./w:ins/w:r|./w:smartTag/w:r', $p) as $r) {
            $runs[] = $r;
        }
        $keep = null;
        foreach ($runs as $r) {
            if ($keep === null && $this->xp->query('./w:t', $r)->length > 0) {
                $keep = $r;
                continue;
            }
            $r->parentNode->removeChild($r);
        }
        if ($keep === null) {
            $keep = $this->dom->createElementNS(self::W, 'w:r');
            $p->appendChild($keep);
        }
        foreach (iterator_to_array($keep->childNodes) as $c) {
            if (! ($c instanceof DOMElement && $c->localName === 'rPr')) {
                $keep->removeChild($c);
            }
        }
        $t = $this->dom->createElementNS(self::W, 'w:t');
        $t->setAttributeNS(self::XML, 'xml:space', 'preserve');
        $t->appendChild($this->dom->createTextNode($text));
        $keep->appendChild($t);
    }

    /* ---------- blocks, rows, repeats ---------- */

    /** `${if:key}` … `${/if:key}`: the paragraphs between kept only when $flags[key] is true; markers always go. */
    public function blocks(array $flags): void
    {
        $paragraphs = iterator_to_array($this->xp->query('//w:body//w:p'));
        $open = [];
        $remove = [];
        foreach ($paragraphs as $p) {
            $text = trim(self::text($p, $this->xp));
            if (preg_match('/^\$\{if:([\w.]+)\}$/u', $text, $m)) {
                $open[] = $m[1];
                $remove[] = $p;
                continue;
            }
            if (preg_match('/^\$\{\/if:([\w.]+)\}$/u', $text, $m)) {
                array_pop($open);
                $remove[] = $p;
                continue;
            }
            foreach ($open as $key) {
                if (! ($flags[$key] ?? false)) {
                    $remove[] = $this->blockOf($p);
                    break;
                }
            }
        }
        foreach ($remove as $node) {
            $node->parentNode?->removeChild($node);
        }
    }

    /** A paragraph in a table cell stands for its table (a block's table goes whole). */
    private function blockOf(DOMElement $p): DOMNode
    {
        $tbl = $this->xp->query('ancestor::w:tbl[last()]', $p)->item(0);

        return $tbl ?? $p;
    }

    /** Table rows with `${list.field}` repeated per item of $lists[list]; the row goes when the list is empty. */
    public function rows(array $lists): void
    {
        foreach (iterator_to_array($this->xp->query('//w:tr')) as $tr) {
            $text = implode(' ', array_map(fn ($p) => self::text($p, $this->xp), iterator_to_array($this->xp->query('.//w:p', $tr))));
            if (! preg_match('/\$\{(\w+)\.\w+\}/u', $text, $m) || ! array_key_exists($m[1], $lists)) {
                continue;
            }
            $list = $m[1];
            foreach (array_values($lists[$list]) as $i => $item) {
                $copy = $tr->cloneNode(true);
                $tr->parentNode->insertBefore($copy, $tr);
                $values = ['#' => (string) ($i + 1)];
                foreach ((array) $item as $field => $v) {
                    $values["{$list}.{$field}"] = $v;
                }
                $values["{$list}.#"] = (string) ($i + 1);
                foreach ($this->xp->query('.//w:p', $copy) as $p) {
                    $this->fillParagraph($p, $values);
                }
            }
            $tr->parentNode->removeChild($tr);
        }
    }

    /**
     * The body once per item, a page break between: $each($item) gives that copy's values (filled into the copy only).
     * With no item the body stays as it is (a blank form).
     */
    public function repeat(array $items, callable $each): void
    {
        $items = array_values($items);
        if ($items === []) {
            return;
        }
        $body = $this->body();
        $sect = $this->xp->query('./w:sectPr', $body)->item(0);
        $content = array_values(array_filter(iterator_to_array($body->childNodes), fn ($n) => ! ($sect !== null && $n->isSameNode($sect))));
        foreach ($content as $n) {
            $body->removeChild($n);
        }
        foreach ($items as $i => $item) {
            if ($i > 0) {
                $body->insertBefore($this->pageBreak(), $sect);
            }
            $holder = $this->dom->createElementNS(self::W, 'w:holder');
            foreach ($content as $n) {
                $holder->appendChild($n->cloneNode(true));
            }
            $values = $each($item, $i);
            foreach ($this->xp->query('.//w:p', $holder) as $p) {
                $this->fillParagraph($p, $values);
            }
            foreach (iterator_to_array($holder->childNodes) as $n) {
                $body->insertBefore($n, $sect);
            }
        }
    }

    public function pageBreak(): DOMElement
    {
        $p = $this->dom->createElementNS(self::W, 'w:p');
        $r = $this->dom->createElementNS(self::W, 'w:r');
        $br = $this->dom->createElementNS(self::W, 'w:br');
        $br->setAttributeNS(self::W, 'w:type', 'page');
        $r->appendChild($br);
        $p->appendChild($r);

        return $p;
    }

    /** Placeholders still in the body (a value the template wants and nobody gave). */
    public function unfilled(): array
    {
        $out = [];
        foreach ($this->xp->query('//w:p') as $p) {
            if (preg_match_all('/\$\{([^{}]+)\}/u', self::text($p, $this->xp), $m)) {
                array_push($out, ...$m[1]);
            }
        }

        return array_values(array_unique($out));
    }

    /* ---------- comments ---------- */

    private function dropComments(): void
    {
        foreach (['word/comments.xml', 'word/commentsExtended.xml', 'word/commentsIds.xml', 'word/commentsExtensible.xml', 'word/people.xml'] as $part) {
            if (! isset($this->parts[$part])) {
                continue;
            }
            unset($this->parts[$part]);
            $file = basename($part);
            $this->parts['word/_rels/document.xml.rels'] = preg_replace('#<Relationship [^>]*Target="'.preg_quote($file, '#').'"[^>]*/>#', '', $this->parts['word/_rels/document.xml.rels']);
            $this->parts['[Content_Types].xml'] = preg_replace('#<Override PartName="/'.preg_quote($part, '#').'"[^>]*/>#', '', $this->parts['[Content_Types].xml']);
        }
        $this->parts['word/document.xml'] = preg_replace('#<w:comment(RangeStart|RangeEnd)\b[^>]*/>|<w:r\b[^>]*>(?:(?!</w:r>).)*?<w:commentReference\b[^>]*/>(?:(?!</w:r>).)*?</w:r>#s', '', $this->parts['word/document.xml']);
    }
}
