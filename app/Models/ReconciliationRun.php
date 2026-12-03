<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One reconciliation execution covering a specific scope and date.
 *
 * @property int    $id
 * @property string $uuid
 * @property string $period_date
 * @property string $scope
 * @property string $status       running|completed|failed
 * @property int    $total_checked
 * @property int    $total_matched
 * @property int    $total_breaks
 * @property int    $total_warnings
 * @property string|null $notes
 * @property \Carbon\Carbon $started_at
 * @property \Carbon\Carbon|null $completed_at
 */
class ReconciliationRun extends Model
{
    use HasFactory;
    protected $fillable = [
        'uuid', 'period_date', 'scope', 'status',
        'total_checked', 'total_matched', 'total_breaks', 'total_warnings',
        'notes', 'started_at', 'completed_at',
        // M08 additions
        'type', 'period_from', 'period_to', 'initiated_by', 'is_dry_run',
        'records_fetched', 'records_matched', 'records_unmatched', 'records_disputed',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'period_date'   => 'date',
            'started_at'    => 'datetime',
            'completed_at'  => 'datetime',
            'period_from'   => 'datetime',
            'period_to'     => 'datetime',
            'is_dry_run'    => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReconciliationRun $run) {
            if (empty($run->uuid)) {
                $run->uuid = (string) Str::uuid();
            }
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class)
            ->whereNotIn('status', ['matched']);
    }

    public function hasBreaks(): bool
    {
        return $this->total_breaks > 0;
    }

    public function markCompleted(int $checked, int $matched, int $breaks, int $warnings = 0): void
    {
        $this->update([
            'status'         => 'completed',
            'total_checked'  => $checked,
            'total_matched'  => $matched,
            'total_breaks'   => $breaks,
            'total_warnings' => $warnings,
            'completed_at'   => now(),
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'       => 'failed',
            'notes'        => $error,
            'completed_at' => now(),
        ]);
    }
}
