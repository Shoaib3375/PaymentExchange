<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Off-ledger encumbrance on a wallet balance (FE-M04). Phase 2B-1: stored in balance_holds (hold_kind = 'wallet'); wallet_holds is DEPRECATED.
 *
 * State is managed exclusively by HoldService. Never call status mutation
 * methods outside HoldService. Direct writes outside HoldService are forbidden.
 *
 * Amount precision: stored as numeric(40,18); PHP reads/writes as string.
 * NEVER cast amount or settled_amount to float.
 *
 * Q15 decision (D-01, D-07): holds are off-ledger encumbrances.
 *   Available = Total − Reserved (computed, never stored as a column).
 *   reserve() inserts this row. No journal entry is posted.
 *   settle(s) posts one journal entry AND increments settled_amount by s
 *             in the same DB transaction. Available does not change because
 *             L and H both decrease by s simultaneously.
 *   release(r) decrements remaining by r. No journal entry.
 *              Available increases by r.
 *
 * SHADOW-ONLY: all code paths that create or mutate holds are guarded by
 *   config('fintech.wallet.holds_enabled', false).
 *
 * @property int              $id
 * @property int              $wallet_id
 * @property int              $user_id
 * @property int              $asset_id
 * @property string           $amount          numeric(40,18) as string
 * @property string           $purpose         one of PURPOSE_* constants
 * @property string           $reference_type
 * @property string           $reference_id
 * @property string           $state           one of STATE_* constants
 * @property string|null      $expires_at
 * @property string           $settled_amount  numeric(40,18) as string
 * @property \Carbon\Carbon|null $settled_at
 * @property \Carbon\Carbon|null $released_at
 * @property string|null      $released_reason
 * @property int|null         $actor_id
 * @property array|null       $metadata
 * @property \Carbon\Carbon   $created_at
 * @property \Carbon\Carbon   $updated_at
 */
class WalletHold extends Model
{
    protected $table = 'balance_holds';

    public const KIND = 'wallet';

    /**
     * Wallet-kind rows only: legacy ledger-account holds in the same table are never visible
     * through this model, and rows created here always carry hold_kind = 'wallet' and attempt >= 1.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('wallet_kind', function (\Illuminate\Database\Eloquent\Builder $q) {
            $q->where('balance_holds.hold_kind', self::KIND);
        });

        static::creating(function (self $hold) {
            $hold->setAttribute('hold_kind', self::KIND);
            if ($hold->getAttribute('attempt') === null) {
                $hold->setAttribute('attempt', 1);
            }
            if ($hold->getAttribute('reason') === null) {
                $hold->setAttribute('reason', 'wallet_hold:'.$hold->getAttribute('purpose'));
            }
        });
    }

    /** reference_id is the wallet-hold API name; storage column is reference_key (legacy reference_id is bigint). */
    public function getReferenceIdAttribute(): ?string
    {
        return $this->attributes['reference_key'] ?? null;
    }

    public function setReferenceIdAttribute($value): void
    {
        $this->attributes['reference_key'] = $value === null ? null : (string) $value;
    }

    public function scopeReference($query, string $type, string $id)
    {
        return $query->where('reference_type', $type)->where('reference_key', $id);
    }

    // ── State constants ───────────────────────────────────────────────────────

    public const STATE_PENDING            = 'PENDING';
    public const STATE_RESERVED           = 'RESERVED';
    public const STATE_PARTIALLY_SETTLED  = 'PARTIALLY_SETTLED';
    public const STATE_SETTLED            = 'SETTLED';
    public const STATE_RELEASED           = 'RELEASED';
    public const STATE_EXPIRED            = 'EXPIRED';
    public const STATE_DISPUTED           = 'DISPUTED';

    // ── Purpose constants ─────────────────────────────────────────────────────

    public const PURPOSE_WITHDRAWAL = 'WITHDRAWAL';
    public const PURPOSE_EXCHANGE   = 'EXCHANGE';
    public const PURPOSE_FEE        = 'FEE';
    public const PURPOSE_TRANSFER   = 'TRANSFER';
    public const PURPOSE_MANUAL     = 'MANUAL';

    // ── Active states: holds that contribute to the reserved-balance sum ──────

    public const ACTIVE_STATES = [
        self::STATE_PENDING,
        self::STATE_RESERVED,
        self::STATE_PARTIALLY_SETTLED,
    ];

    // ── Fillable fields ───────────────────────────────────────────────────────

    protected $guarded = [];

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            // Money columns: ALWAYS string. NEVER float.
            'amount'         => 'string',
            'settled_amount' => 'string',
            // Timestamps
            'expires_at'     => 'datetime',
            'settled_at'     => 'datetime',
            'released_at'    => 'datetime',
            'created_at'     => 'datetime',
            'updated_at'     => 'datetime',
            // JSON
            'metadata'       => 'array',
            'attempt'        => 'integer',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Canonical asset (currencies table; no separate assets table per roadmap 1.6).
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'asset_id');
    }

    /**
     * The user who triggered the last state transition.
     * Nullable (system-initiated transitions have no actor).
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    // ── Query scopes ──────────────────────────────────────────────────────────

    /**
     * Holds that contribute to the reserved-balance computation.
     * Includes PENDING, RESERVED, and PARTIALLY_SETTLED.
     */
    public function scopeActive($query)
    {
        return $query->whereIn('state', self::ACTIVE_STATES);
    }

    /**
     * Holds that are past their expiry date and have not yet been finalised.
     * The expiry job uses this scope to process expired holds.
     */
    public function scopeExpired($query)
    {
        return $query->whereIn('state', [self::STATE_PENDING, self::STATE_RESERVED])
                     ->where('expires_at', '<=', now());
    }

    /**
     * Holds for a specific wallet and asset combination.
     *
     * @param  int  $walletId
     * @param  int  $assetId   The currency/asset id
     */
    public function scopeForWalletAsset($query, int $walletId, int $assetId)
    {
        return $query->where('wallet_id', $walletId)
                     ->where('asset_id', $assetId);
    }

    // ── Computed helpers ──────────────────────────────────────────────────────

    /**
     * Returns true when the hold is in a terminal state.
     * Terminal holds must not be modified.
     *
     * DISPUTED is included here even though no HoldService method can
     * currently produce a DISPUTED hold. Including it prevents a zombie state:
     * if a hold reaches DISPUTED via any future code path or direct DB write,
     * it must not be eligible for further mutation. A dispute() method with
     * full outbox/audit wiring is planned for a later milestone.
     */
    public function isTerminal(): bool
    {
        return in_array($this->state, [
            self::STATE_SETTLED,
            self::STATE_RELEASED,
            self::STATE_EXPIRED,
            self::STATE_DISPUTED,
        ], true);
    }
}
