<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An individual break or match record within a ReconciliationRun.
 *
 * @property int         $id
 * @property int         $reconciliation_run_id
 * @property string      $reference_type
 * @property int         $reference_id
 * @property string      $break_type
 * @property string      $status
 * @property string|null $expected_value
 * @property string|null $actual_value
 * @property string|null $difference
 * @property string      $description
 * @property string|null $resolution_notes
 * @property int|null    $resolved_by
 * @property \Carbon\Carbon|null $resolved_at
 */
class ReconciliationItem extends Model
{
    protected $fillable = [
        'reconciliation_run_id',
        'reference_type',
        'reference_id',
        'break_type',
        'status',
        'expected_value',
        'actual_value',
        'difference',
        'description',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'reconciliation_run_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isBreak(): bool
    {
        return $this->break_type !== 'matched';
    }

    public function resolve(int $userId, string $notes): void
    {
        $this->update([
            'status'           => 'resolved',
            'resolution_notes' => $notes,
            'resolved_by'      => $userId,
            'resolved_at'      => now(),
        ]);
    }
}
