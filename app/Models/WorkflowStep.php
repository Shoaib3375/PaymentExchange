<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WorkflowStep — FE-M05 durable workflow engine.
 *
 * Tracks the lifecycle of a single named step within a FinancialWorkflow.
 * Written exclusively by WorkflowEngine.
 *
 * @property int              $id
 * @property string           $workflow_id
 * @property string           $step_name
 * @property string           $state
 * @property int              $attempt_count
 * @property int              $max_attempts
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $completed_at
 * @property \Carbon\Carbon|null $failed_at
 * @property string|null      $failed_reason
 * @property array|null       $output
 * @property array|null       $compensation_output
 */
class WorkflowStep extends Model
{
    protected $table = 'workflow_steps';

    /**
     * workflow_steps has no updated_at column — disable Eloquent's auto-touch.
     */
    public $timestamps = false;

    // ── Fillable ──────────────────────────────────────────────────────────────

    protected $fillable = [
        'workflow_id',
        'step_name',
        'state',
        'attempt_count',
        'max_attempts',
        'started_at',
        'completed_at',
        'failed_at',
        'failed_reason',
        'output',
        'compensation_output',
    ];

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'output'               => 'array',
            'compensation_output'  => 'array',
            'started_at'           => 'datetime',
            'completed_at'         => 'datetime',
            'failed_at'            => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function financialWorkflow(): BelongsTo
    {
        return $this->belongsTo(FinancialWorkflow::class, 'workflow_id');
    }
}
