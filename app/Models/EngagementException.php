<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOffice;
use Illuminate\Database\Eloquent\Model;

/** One entry of a file's exceptions register (خطة 9/10، البند 1): a yellow departure, its reason, and its approval. */
class EngagementException extends Model
{
    use BelongsToOffice;

    public const KINDS = ['procedure_na', 'alternative', 'area_na'];

    public const OPEN = ['pending', 'approved', 'rejected'];

    protected $fillable = ['office_id', 'company_id', 'year', 'kind', 'area', 'code', 'reason', 'requested_by', 'requested_name',
        'status', 'decided_by', 'decided_name', 'decided_at', 'decision_note'];

    protected $casts = ['year' => 'integer', 'decided_at' => 'datetime'];
}
