<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** B3: a member of a client file's team, with a team role (preparer, reviewer, partner). */
class EngagementMember extends Model
{
    use BelongsToOffice;

    public const ROLES = ['preparer', 'reviewer', 'partner'];

    protected $fillable = ['office_id', 'company_id', 'user_id', 'team_role', 'position', 'added_by'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
