<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * FE-M09b: Maker-Checker approval request.
 *
 * @property string      $id
 * @property string      $operation_type
 * @property string      $status
 * @property int         $maker_id
 * @property int|null    $checker_id
 * @property array       $payload
 * @property array|null  $metadata
 * @property bool        $requires_step_up
 * @property \Carbon\Carbon $expires_at
 * @property \Carbon\Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property int|null    $escalated_to_id
 * @property bool        $emergency_override
 * @property string|null $override_reason
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 */
class ApprovalRequest extends Model
{
    use HasUuids;

    protected $table = 'approval_requests';

    protected $fillable = [
        'id',
        'operation_type',
        'status',
        'maker_id',
        'checker_id',
        'payload',
        'metadata',
        'requires_step_up',
        'expires_at',
        'decided_at',
        'decision_reason',
        'escalated_to_id',
        'emergency_override',
        'override_reason',
    ];

    protected $casts = [
        'payload'            => 'array',
        'metadata'           => 'array',
        'requires_step_up'   => 'boolean',
        'emergency_override' => 'boolean',
        'expires_at'         => 'datetime',
        'decided_at'         => 'datetime',
    ];

    // ── Relationships ─────────────────────────────────────────────────────────

    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checker_id');
    }

    public function escalatedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_to_id');
    }
}
