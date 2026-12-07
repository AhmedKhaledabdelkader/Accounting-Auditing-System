<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;

/** B3: one change of who may do what (a user's role or status, a role's permissions, a file's team), kept for the log. */
class AccessChange extends Model
{
    use BelongsToOffice;

    public const UPDATED_AT = null;

    protected $fillable = ['office_id', 'actor_id', 'actor_name', 'subject', 'subject_id', 'subject_name', 'company_id', 'action', 'before', 'after', 'created_at'];

    protected $casts = ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];

    public static function record(string $subject, string|int $subjectId, ?string $subjectName, string $action, mixed $before, mixed $after, ?string $companyId = null, ?int $officeId = null): self
    {
        $actor = auth()->user();

        return self::withoutGlobalScopes()->create(['office_id' => $officeId ?? $actor?->office_id, 'actor_id' => $actor?->exists ? $actor->id : null, 'actor_name' => $actor?->name,
            'subject' => $subject, 'subject_id' => (string) $subjectId, 'subject_name' => $subjectName, 'company_id' => $companyId, 'action' => $action,
            'before' => $before, 'after' => $after, 'created_at' => now()]);
    }
}
