<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserTwoFactor extends Model
{
    protected $table = 'user_two_factor_authentications';

    protected $fillable = [
        'user_id',
        'secret',
        'pending_secret',
        'pending_expires_at',
        'enabled_at',
        'last_used_step',
        'recovery_codes',
        'confirmed_at',
    ];

    /**
     * Never expose secrets or recovery codes through API serialization.
     */
    protected $hidden = [
        'secret',
        'pending_secret',
        'recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'secret'            => 'encrypted',
            'pending_secret'    => 'encrypted',
            'recovery_codes'    => 'array',
            'enabled_at'        => 'datetime',
            'pending_expires_at' => 'datetime',
            'confirmed_at'      => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ── Helper methods ────────────────────────────────────────────────────────

    /**
     * Whether 2FA is fully enabled for this user.
     */
    public function isEnabled(): bool
    {
        return $this->enabled_at !== null;
    }

    /**
     * Whether the pending enrollment window has expired.
     */
    public function isPendingExpired(): bool
    {
        return $this->pending_expires_at !== null && $this->pending_expires_at->isPast();
    }

    /**
     * Number of recovery codes that have not yet been consumed.
     */
    public function remainingRecoveryCodes(): int
    {
        if (empty($this->recovery_codes)) {
            return 0;
        }

        return count(array_filter($this->recovery_codes, fn ($code) => $code !== null));
    }
}
