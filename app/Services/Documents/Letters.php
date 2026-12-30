<?php

namespace App\Services\Documents;

use App\Models\AuditPlan;
use App\Models\Company;
use DateTimeInterface;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * The office's statutory letters and forms (config/letters.php) filled for a client's year: the office and the client, the
 * period, and — for confirmations — one page per party with its balance from the classified trial balance. What the system
 * doesn't know is printed as a dotted blank for the client to write in, as in the firm's own forms.
 */
final class Letters
{
    public const BLANK = '....................';

    /**
     * The letters of the client's year as the page lists them: key → title, group, whether it applies (its `when`), how many
     * parties it would be filled for (null when not per party).
     *
     * @return array<string, array{key: string, title: string, group: string, applies: bool, per: ?string, parties: ?int, request: bool}>
     */
    public function catalogue(EngagementFacts $facts): array
    {
        $out = [];
        foreach ((array) config('letters.letters') as $key => $l) {
            $per = $l['per'] ?? null;
            $out[$key] = ['key' => $key, 'title' => $l['title'], 'group' => $l['group'], 'applies' => $this->applies($l['when'] ?? null, $facts),
                'per' => $per, 'parties' => $per ? count($this->partiesFor($per, $facts)) : null, 'request' => (bool) ($l['request'] ?? false)];
        }

        return $out;
    }

    /** Whether a letter's condition holds for the year. */
    public function applies(?string $when, EngagementFacts $facts): bool
    {
        return match ($when) {
            null => true,
            'llc' => $facts->isLlc(),
            'losses_half_capital' => $facts->goingConcern()['losses_half_capital'],
            'disclaimer' => (AuditPlan::of($facts->company, $facts->year)->release['opinion'] ?? null) === 'disclaimer',
            'dormant' => $facts->dormant(),
            default => true,
        };
    }

    /** The letter filled, as a Word file. */
    public function build(EngagementFacts $facts, string $key, ?DateTimeInterface $date = null): string
    {
        $l = config("letters.letters.{$key}");
        // 2026-12-27: the office's own template of the letter, when it has one.
        $path = OfficeTemplates::path("letter-{$key}", resource_path("templates/documents/letters/{$key}.docx"), $facts->company->office_id);
        if (! is_array($l) || ! is_file($path)) {
            throw new InvalidArgumentException("Unknown letter {$key}");
        }
        $doc = Docx::open($path);
        $values = array_map(fn ($v) => trim((string) $v) === '' ? self::BLANK : (string) $v, $facts->values($date));
        // The partners who sign (the appointment's table): their names from the articles; a slot no partner takes stays empty.
        $partners = array_column($facts->partners(), 'name');
        foreach ([1, 2, 3] as $n) {
            $values["partner_{$n}"] = trim((string) ($partners[$n - 1] ?? '')) ?: ($partners === [] ? self::BLANK : '');
        }

        $doc->rows($this->lists($key, $facts));
        if ($per = $l['per'] ?? null) {
            $doc->repeat($this->partiesFor($per, $facts), fn ($p) => [
                'party_name' => $p['name'] ?: self::BLANK,
                'party_balance' => $p['balance'],
                'party_side' => $p['side'],
                'party_account' => $p['account'] !== '' ? $p['account'] : self::BLANK,
            ]);
        }
        $doc->fill($values + ['party_name' => self::BLANK, 'party_balance' => self::BLANK, 'party_side' => self::BLANK, 'party_account' => self::BLANK]);

        return $doc->bytes();
    }

    /** The file name a letter downloads as. */
    public function fileName(EngagementFacts $facts, string $key): string
    {
        $title = preg_replace('/[\\\\\/:*?"<>|]+/u', '-', (string) config("letters.letters.{$key}.title", $key));

        return trim($title).' - '.$facts->year.'.docx';
    }

    /**
     * The letters that apply (or those named), each filled, in one ZIP by group folder.
     *
     * @param list<string>|null $keys
     */
    public function zip(EngagementFacts $facts, ?array $keys = null, ?DateTimeInterface $date = null): string
    {
        $all = $this->catalogue($facts);
        $keys ??= array_keys(array_filter($all, fn ($l) => $l['applies']));
        $tmp = tempnam(sys_get_temp_dir(), 'letters');
        $zip = new ZipArchive;
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write the letters archive.');
        }
        $groups = array_flip((array) config('letters.groups'));
        foreach ($keys as $key) {
            if (! isset($all[$key])) {
                continue;
            }
            $folder = sprintf('%d - %s', ($groups[$all[$key]['group']] ?? 9) + 1, __('letters.groups.'.$all[$key]['group'], [], 'ar'));
            $zip->addFromString($folder.'/'.$this->fileName($facts, $key), $this->build($facts, $key, $date));
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /** The parties a per-party letter is filled for. */
    public function partiesFor(string $per, EngagementFacts $facts): array
    {
        return $facts->parties($per);
    }

    /** The table lists of a letter: the partners' capital, the related parties owed by and owing the company. */
    private function lists(string $key, EngagementFacts $facts): array
    {
        return match ($key) {
            'capital_confirmation' => ['partners' => array_map(fn ($p) => ['name' => $p['name'] ?: self::BLANK, 'capital' => $p['capital'] ?: self::BLANK], $facts->partners())],
            'related_parties_list' => (function () use ($facts) {
                $rp = $facts->parties('related_parties');
                $row = fn ($p) => ['name' => $p['name'], 'relation' => '', 'kind' => '', 'opening' => $p['opening'], 'closing' => $p['closing']];

                return ['rp_debit' => array_map($row, array_values(array_filter($rp, fn ($p) => $p['amount'] > 0))),
                    'rp_credit' => array_map($row, array_values(array_filter($rp, fn ($p) => $p['amount'] < 0)))];
            })(),
            default => [],
        };
    }
}
