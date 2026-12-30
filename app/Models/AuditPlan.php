<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;

/** A client's year of audit planning: the materiality chosen, the sales list read, the samples drawn and the audit program's answers. */
class AuditPlan extends Model
{
    use BelongsToOffice;

    protected $fillable = ['office_id', 'company_id', 'year', 'materiality', 'sales', 'sampling', 'procedures', 'completion', 'release', 'understanding', 'controls', 'memo',
        'acceptance_review', 'journals', 'partner_review', 'closure', 'methodology', 'updated_by'];

    protected $casts = ['year' => 'integer', 'materiality' => 'array', 'sales' => 'array', 'sampling' => 'array', 'procedures' => 'array', 'completion' => 'array', 'release' => 'array',
        'understanding' => 'array', 'controls' => 'array', 'memo' => 'array',
        'acceptance_review' => 'array', 'journals' => 'array', 'partner_review' => 'array', 'closure' => 'array', 'methodology' => 'array'];

    /** خطة 9/10 (البند 6): a file keeps the methodology version in force when its plan was first saved. */
    protected static function booted(): void
    {
        static::saving(function (self $plan) {
            if (empty($plan->methodology) && \Illuminate\Support\Facades\Schema::hasColumn('audit_plans', 'methodology')) {
                $m = (array) config('engagement.methodology');
                $plan->methodology = ['version' => $m['version'] ?? null, 'effective' => $m['effective'] ?? null, 'stamped_at' => now()->toDateString()];
            }
        });
    }

    /** The client's plan of the year, a new one (not saved) when there is none yet. */
    public static function of(Company $company, int $year): self
    {
        return self::withoutGlobalScopes()->firstOrNew(['company_id' => $company->id, 'year' => $year], ['office_id' => $company->office_id]);
    }
}
