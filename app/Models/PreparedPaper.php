<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A working paper or a recalculation the AI prepared for a client's year (PaperMaker). */
class PreparedPaper extends Model
{
    use BelongsToOffice;

    public const NONE = 'none';   // never prepared: the row only says the paper doesn't apply
    public const QUEUED = 'queued';
    public const WORKING = 'working';
    public const DONE = 'done';
    public const BLOCKED = 'blocked';   // nothing to prepare it from yet: the client's documents are missing
    public const FAILED = 'failed';

    protected $fillable = ['office_id', 'company_id', 'year', 'kind', 'key', 'status', 'progress_done', 'progress_total', 'path', 'analysis', 'sources', 'notes', 'error', 'prepared_at', 'not_applicable'];

    protected $casts = ['year' => 'integer', 'analysis' => 'array', 'sources' => 'array', 'notes' => 'array', 'not_applicable' => 'array', 'prepared_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Where the paper is, in the words the page shows (2026-12-30): `status` says only that the AI finished. Prepared with its
     * samples or its conclusion still empty is `awaiting_review`, not `ready`; a document that isn't the paper's is `unsuitable`.
     */
    public static function stateOf(?self $paper): string
    {
        if ($paper === null) {
            return self::NONE;
        }
        if (! empty($paper->not_applicable)) {
            return 'not_applicable';
        }
        if ($paper->status === self::FAILED) {
            $unsuitable = \Illuminate\Support\Str::before(__('portal.maker.unsuitable', [], 'ar'), ':files');

            return str_starts_with((string) $paper->error, $unsuitable) ? 'unsuitable' : self::FAILED;
        }
        if ($paper->status !== self::DONE) {
            return (string) $paper->status;
        }
        $a = (array) $paper->analysis;
        $filled = ($a['rows_used'] ?? 0) > 0 && (($a['kind'] ?? null) === 'recalc' || ! empty($a['conclusion_written']));

        return $filled ? 'ready' : 'awaiting_review';
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::WORKING], true);
    }
}
