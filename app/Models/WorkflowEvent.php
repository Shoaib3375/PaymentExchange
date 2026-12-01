<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WorkflowEvent — FE-M05 durable workflow engine.
 *
 * Append-only audit event record for a FinancialWorkflow lifecycle transition.
 * Written exclusively by WorkflowEngine.
 *
 * @property int              $id
 * @property string           $workflow_id
 * @property int|null         $step_id
 * @property string           $event_type
 * @property array|null       $payload
 * @property \Carbon\Carbon   $created_at
 */
class WorkflowEvent extends Model
{
    protected $table = 'workflow_events';

    /**
     * workflow_events is insert-only; there is no updated_at column.
     */
    public $timestamps = false;
    const CREATED_AT   = 'created_at';

    // ── Fillable ──────────────────────────────────────────────────────────────

    protected $fillable = [
        'workflow_id',
        'step_id',
        'event_type',
        'payload',
        'created_at',
    ];

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'payload'    => 'array',
            'created_at' => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function financialWorkflow(): BelongsTo
    {
        return $this->belongsTo(FinancialWorkflow::class, 'workflow_id');
    }

    public function workflowStep(): BelongsTo
    {
        return $this->belongsTo(WorkflowStep::class, 'step_id');
    }
}
