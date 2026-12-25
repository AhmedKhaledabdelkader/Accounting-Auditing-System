<?php

namespace App\Models\Concerns;

use App\Models\AccessChange;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\EngagementMember;
use App\Models\FinancialReport;
use App\Models\Office;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * The row belongs to an accounting office: a signed-in user sees and creates only their own office's rows. Without a
 * signed-in user (a queued job, a command) nothing is filtered: the job already holds the row it works on.
 *
 * Scope `assigned` (2026-12-24): where the office asks for it, an employee sees only the companies they are assigned to
 * (User::seesOnlyAssigned) and those companies' rows; a trial balance or report linked to no company is its maker's (created_by).
 */
trait BelongsToOffice
{
    protected static function bootBelongsToOffice(): void
    {
        static::addGlobalScope('office', function (Builder $query) {
            $user = auth()->user();
            if ($user instanceof User) {
                $query->where($query->getModel()->getTable().'.office_id', $user->office_id);
            }
        });
        static::addGlobalScope('assigned', function (Builder $query) {
            $user = auth()->user();
            $model = $query->getModel();
            if ($model instanceof AccessChange || $model instanceof EngagementMember || ! $user instanceof User || ! $user->seesOnlyAssigned()) {
                return;
            }
            $mine = DB::table('engagement_members')->where('user_id', $user->id)->select('company_id');
            $table = $model->getTable();
            $model instanceof Company ? $query->whereIn("{$table}.id", $mine)
                : $query->where(fn ($q) => $q->whereIn("{$table}.company_id", $mine)
                    ->when($model instanceof ClassificationRun || $model instanceof FinancialReport,
                        fn ($q) => $q->orWhere(fn ($own) => $own->whereNull("{$table}.company_id")->where("{$table}.created_by", $user->id))));
        });
        static::creating(function ($model) {
            $user = auth()->user();
            if ($model->office_id === null && $user instanceof User) {
                $model->office_id = $user->office_id;
            }
            if (($model instanceof ClassificationRun || $model instanceof FinancialReport) && $model->created_by === null && $user instanceof User) {
                $model->created_by = $user->id;
            }
        });
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }
}
