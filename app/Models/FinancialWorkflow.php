<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * FinancialWorkflow — FE-M05 durable workflow engine.
 *
 * Represents a single durable, retryable, compensable financial operation.
 * Written exclusively by WorkflowEngine. Direct writes outside that service
 * are forbidden.
 *
 * @property string           $id               UUID primary key
 * @property string           $type
 * @property string           $reference_type
 * @property string           $reference_id
 * @property string           $state
 * @property string|null      $current_step
 * @property array            $context
 * @property string|null      $idempotency_key
 * @property int              $actor_id
 * @property int              $retry_count
 * @property int              $max_retries
 * @property \Carbon\Carbon|null $expires_at
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $updated_at
 * @property \Carbon\Carbon|null $completed_at
 * @property \Carbon\Carbon|null $failed_at
 * @property string|null      $failed_reason
 * @property \Carbon\Carbon|null $compensated_at
 */
class FinancialWorkflow extends Model
{
    protected $table = 'financial_workflows';

    // ── UUID primary key ──────────────────────────────────────────────────────

    public $incrementing = false;
    protected $keyType   = 'string';

    // ── Fillable ──────────────────────────────────────────────────────────────

    protected $fillable = [
        'id',
        'type',
        'reference_type',
        'reference_id',
        'state',
        'current_step',
        'context',
        'idempotency_key',
        'actor_id',
        'retry_count',
        'max_retries',
        'expires_at',
        'completed_at',
        'failed_at',
        'failed_reason',
        'compensated_at',
    ];

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'state'          => 'string',
            'context'        => 'array',
            'created_at'     => 'datetime',
            'updated_at'     => 'datetime',
            'expires_at'     => 'datetime',
            'completed_at'   => 'datetime',
            'failed_at'      => 'datetime',
            'compensated_at' => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function workflowSteps(): HasMany
    {
        return $this->hasMany(WorkflowStep::class, 'workflow_id');
    }

    public function workflowEvents(): HasMany
    {
        return $this->hasMany(WorkflowEvent::class, 'workflow_id');
    }
}
