<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A manual review case for a customer or transaction.
 *
 * @property int         $id
 * @property string      $uuid
 * @property int         $user_id
 * @property int|null    $order_id
 * @property string      $reason
 * @property string      $severity
 * @property string      $status
 * @property int|null    $reviewer_id
 * @property string|null $notes
 * @property \Carbon\Carbon|null $resolved_at
 */
class RiskCase extends Model
{
    protected $fillable = [
        'uuid', 'user_id', 'order_id', 'reason', 'severity',
        'status', 'reviewer_id', 'notes', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (RiskCase $case) {
            if (empty($case->uuid)) {
                $case->uuid = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo      { return $this->belongsTo(User::class); }
    public function order(): BelongsTo     { return $this->belongsTo(Order::class); }
    public function reviewer(): BelongsTo  { return $this->belongsTo(User::class, 'reviewer_id'); }
    public function screeningResults(): HasMany { return $this->hasMany(ScreeningResult::class); }

    public function isOpen(): bool     { return in_array($this->status, ['open', 'investigating', 'customer_contacted', 'escalated'], true); }
    public function isResolved(): bool { return in_array($this->status, ['cleared', 'rejected'], true); }
}
