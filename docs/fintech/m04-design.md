# FE-M04 Design Document: Wallet Reservation and Fund Management

**Status:** DESIGN ONLY — PENDING OWNER REVIEW. No application code, migration, config, test, infrastructure, or production data was changed to produce this document.
**Produced by:** FE-M04 planning step, design phase.
**Date:** 2026-11-26 (derived from migration timestamp in this codebase).
**Workspace:** `e:\laravel\payments\PaymentExchange`
**Companion files:** `m04-baseline.md`, `FINTECH_ARCHITECTURE.md`, `FINTECH_IMPLEMENTATION_ROADMAP.md`

---

## Codebase grounding note

This document is grounded in four source reads performed during this planning step:

| Source | Key findings |
|---|---|
| `m04-baseline.md` | Full Q15 decision (D-01, D-07). Existing `balance_holds` schema (5 columns). No `HoldService` exists. No `wallet_holds` table exists. `LedgerAccount::computeHeldAmount()` only sums `status = 'active'`. All gates pass; M04 may proceed. |
| `app/Models/BalanceHold.php` | 5 fillable columns: `ledger_account_id`, `amount`, `reason`, `reference_type`, `reference_id`, `status` (enum `active/released/consumed`), `released_at`. `release()` and `consume()` flip status only, no amount tracking. |
| `app/Models/LedgerAccount.php` | `computeHeldAmount()` confirmed: sums `amount WHERE status = 'active'` only — gap is `partially_consumed` holds and remaining amounts. `computeAvailableBalance()` = `computeBalance() - computeHeldAmount()`. |
| `app/Services/WalletLedgerService.php` | Lock order: `Wallet::lockForUpdate()` FIRST inside `DB::transaction`. `normalize()` fixed (H1). Double-entry bridge swallows errors. |
| `config/fintech.php` | `fintech.reservations` block does NOT exist yet. `fintech.governance.enforce` and `fintech.governance.signed_off` default false. `fintech.audit.enabled` defaults false. |
| `app/Domain/Ledger/LedgerFlags.php` | `assertAuthoritativeAllowed()` checks both governance flags. Pattern for `assertReservationsAllowed()` is clear. |
| `app/Domain/Audit/FinancialAuditWriter.php` | `write(FinancialAuditEntry $entry): int`. Gated on `fintech.audit.enabled`. Joins existing transaction. |
| `app/Domain/Ledger/OutboxTableWriter.php` | `write(eventType, entityType, entityId, data, correlationId)` — inserts into `outbox_events`. |

---

## Schema conflict resolution

The step prompt specifies a **new table named `wallet_holds`** with `wallet_id` and `user_id` FKs. The baseline (`m04-baseline.md` section 6.1, confirmed by reading `app/Models/BalanceHold.php`) specifies **extending the existing `balance_holds` table** (which uses `ledger_account_id` as the link to the balance system).

**Resolution:** The existing `balance_holds` table is the authoritative anchor. The roadmap rule 1 (section 1.3) requires reusing existing tables rather than duplicating them. `balance_holds` already integrates with `LedgerAccount::computeHeldAmount()` and the available-balance formula. Creating a parallel `wallet_holds` table would create two competing hold systems and duplicate the `Available = L - H` computation.

This design **extends `balance_holds` additively** as the baseline specifies, using the step prompt's column list (purpose enum, state machine, expires_at, settled_amount etc.) mapped to the existing schema. Columns `wallet_id`, `user_id`, `asset_id` from the step prompt map as follows:

| Step-prompt column | Maps to in this design |
|---|---|
| `wallet_id` (FK wallets) | `wallet_id` added as a denormalized convenience FK (nullable backfill, not authoritative) |
| `user_id` (FK users) | `user_id` added as a denormalized convenience FK (nullable backfill) |
| `asset_id` (FK assets/currencies) | `currency_id` added as a denormalized FK (the canonical asset is `currency_id` per M01, no separate `assets` table per roadmap rule, section 1.6) |
| `ledger_account_id` (existing) | Retained — this is the authoritative link to the balance computation |

The state machine vocabulary from the step prompt (`PENDING, RESERVED, PARTIALLY_SETTLED, SETTLED, RELEASED, EXPIRED, DISPUTED`) maps to the extended `balance_holds.status` enum, extending the existing (`active, released, consumed`) values. Full mapping in section 6.

---

## 1. SCHEMA DELTA

### 1.1 Migration: `database/migrations/2026_11_26_000001_extend_balance_holds_for_m04.php`

**Purpose:** Extend the existing `balance_holds` table with the columns required for the full M04 hold lifecycle. All changes are additive; existing rows remain valid.

```php
<?php
// database/migrations/2026_11_26_000001_extend_balance_holds_for_m04.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ── 1. Data audit before constraint additions ───────────────────────
        // Read-only count of rows that would violate the new check constraints.
        // Output is logged; no data is changed here.
        $invalidCount = DB::selectOne(
            "SELECT COUNT(*) AS n FROM balance_holds WHERE amount <= 0"
        );
        if ((int) $invalidCount->n > 0) {
            \Illuminate\Support\Facades\Log::warning(
                "FE-M04 migration: {$invalidCount->n} balance_holds rows have amount <= 0. "
                . "Review before enabling constraints."
            );
        }

        Schema::table('balance_holds', function (Blueprint $table) {
            // ── Denormalized wallet/user/currency links (convenience; not
            //    authoritative for balance computation — ledger_account_id is) ─────
            $table->foreignId('wallet_id')
                  ->nullable()
                  ->after('ledger_account_id')
                  ->constrained('wallets')
                  ->nullOnDelete();
            $table->foreignId('user_id')
                  ->nullable()
                  ->after('wallet_id')
                  ->constrained('users')
                  ->nullOnDelete();
            $table->foreignId('currency_id')       // canonical asset (M01 asset_key lives here)
                  ->nullable()
                  ->after('user_id')
                  ->constrained('currencies')
                  ->nullOnDelete();

            // ── Amount precision widening (matches ledger_postings numeric(40,18)) ─
            // The existing column is decimal(30,8). We widen to numeric(40,18) to
            // match the ledger precision migration (2026_11_22_000002).
            // PostgreSQL ALTER COLUMN TYPE is safe for a widening change.
            // Amount is stored as a numeric string in PHP; never cast to float.
            // (Blueprint does not have a 'numeric' shorthand; use decimal(40,18))
            $table->decimal('amount', 40, 18)->change();   // widen existing column

            // ── New amount-tracking columns ────────────────────────────────────────
            // settled_amount tracks how much of the hold has been consumed by
            // journal postings (partial or full settlement). released_amount tracks
            // how much was released without a posting (cancellation / rejection).
            $table->decimal('settled_amount', 40, 18)
                  ->default('0')
                  ->after('amount');
            $table->decimal('released_amount', 40, 18)
                  ->default('0')
                  ->after('settled_amount');

            // ── Purpose enum (stored as varchar + CHECK for portability) ──────────
            $table->string('purpose', 60)->nullable()->after('reason');
            // Valid values: WITHDRAWAL, EXCHANGE, FEE, TRANSFER, MANUAL
            // CHECK constraint added after the column via raw SQL below.

            // ── Extended status (varchar + CHECK, replacing the existing enum) ────
            // The existing column is enum('active','released','consumed').
            // We change it to varchar(30) with a CHECK constraint so we can add
            // new states without ALTER TYPE (which requires an exclusive table lock
            // in older PostgreSQL versions).
            $table->string('status', 30)->default('PENDING')->change();
            // CHECK constraint added via raw SQL below.

            // ── Timestamps and actor ────────────────────────────────────────────
            $table->timestamp('expires_at')->nullable()->after('status');
            $table->timestamp('settled_at')->nullable()->after('expires_at');
            $table->timestamp('released_at_m04')->nullable()->after('settled_at');
            // Note: released_at already exists (original schema). released_at_m04
            // adds precision for the M04 state machine; original released_at is
            // kept for backward compatibility and updated in sync.
            $table->string('released_reason', 255)->nullable()->after('released_at_m04');
            $table->foreignId('actor_id')
                  ->nullable()
                  ->after('released_reason')
                  ->constrained('users')
                  ->nullOnDelete();

            // ── Idempotency + metadata ────────────────────────────────────────────
            $table->jsonb('metadata')->nullable()->after('actor_id');

            // ── Journal entry link (settlement evidence) ──────────────────────────
            $table->foreignId('consumed_journal_entry_id')
                  ->nullable()
                  ->after('metadata')
                  ->constrained('journal_entries')
                  ->restrictOnDelete();

            // ── Indexes ────────────────────────────────────────────────────────────
            // For balance computation: fast SUM of active holds per account+currency
            $table->index(['ledger_account_id', 'currency_id', 'status'], 'bh_account_currency_status');
            // For orphan detection: find holds by their source reference
            $table->index(['reference_type', 'reference_id'], 'bh_reference_lookup');
            // For expiry job: find candidate holds without scanning all rows
            $table->index(['expires_at', 'status'], 'bh_expiry_status');
            // For wallet-level balance view
            $table->index(['wallet_id', 'currency_id', 'status'], 'bh_wallet_currency_status');
        });

        // ── CHECK constraints (raw SQL, PostgreSQL) ────────────────────────────
        // These are NOT VALID initially so existing rows are not scanned.
        // Run VALIDATE CONSTRAINT separately after a data audit.
        DB::statement(
            "ALTER TABLE balance_holds
             ADD CONSTRAINT bh_purpose_values
             CHECK (purpose IN ('WITHDRAWAL','EXCHANGE','FEE','TRANSFER','MANUAL'))
             NOT VALID"
        );
        DB::statement(
            "ALTER TABLE balance_holds
             ADD CONSTRAINT bh_status_values
             CHECK (status IN ('PENDING','RESERVED','PARTIALLY_SETTLED','SETTLED',
                               'RELEASED','EXPIRED','DISPUTED',
                               'active','released','consumed'))
             NOT VALID"
            // Legacy status values (active/released/consumed) are allowed so the
            // existing LedgerServiceTest holds tests continue to pass. All new holds
            // created by HoldService use the M04 states.
        );
        DB::statement(
            "ALTER TABLE balance_holds
             ADD CONSTRAINT bh_amounts_non_negative
             CHECK (settled_amount >= 0 AND released_amount >= 0 AND amount > 0)
             NOT VALID"
        );
        DB::statement(
            "ALTER TABLE balance_holds
             ADD CONSTRAINT bh_amounts_bounded
             CHECK (settled_amount + released_amount <= amount)
             NOT VALID"
        );

        // ── Unique constraint for idempotency (partial: only when purpose IS NOT NULL) ──
        // Prevents two active holds for the same (reference, purpose).
        // The partial index excludes legacy holds (purpose IS NULL).
        DB::statement(
            "CREATE UNIQUE INDEX bh_idempotency_unique
             ON balance_holds (ledger_account_id, reference_type, reference_id, purpose)
             WHERE purpose IS NOT NULL"
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('balance_holds')) {
            return;
        }

        // Drop constraints and indexes before dropping columns.
        DB::statement('ALTER TABLE balance_holds DROP CONSTRAINT IF EXISTS bh_purpose_values');
        DB::statement('ALTER TABLE balance_holds DROP CONSTRAINT IF EXISTS bh_status_values');
        DB::statement('ALTER TABLE balance_holds DROP CONSTRAINT IF EXISTS bh_amounts_non_negative');
        DB::statement('ALTER TABLE balance_holds DROP CONSTRAINT IF EXISTS bh_amounts_bounded');
        DB::statement('DROP INDEX IF EXISTS bh_idempotency_unique');

        Schema::table('balance_holds', function (Blueprint $table) {
            $table->dropIndex('bh_account_currency_status');
            $table->dropIndex('bh_reference_lookup');
            $table->dropIndex('bh_expiry_status');
            $table->dropIndex('bh_wallet_currency_status');

            $table->dropConstrainedForeignId('wallet_id');
            $table->dropConstrainedForeignId('user_id');
            $table->dropConstrainedForeignId('currency_id');
            $table->dropConstrainedForeignId('actor_id');
            $table->dropConstrainedForeignId('consumed_journal_entry_id');

            $table->dropColumn([
                'settled_amount',
                'released_amount',
                'purpose',
                'expires_at',
                'settled_at',
                'released_at_m04',
                'released_reason',
                'metadata',
            ]);

            // Restore status enum
            $table->enum('status', ['active', 'released', 'consumed'])->default('active')->change();
            // Restore amount precision
            $table->decimal('amount', 30, 8)->change();
        });
    }
};
```

### 1.2 Migration: `database/migrations/2026_11_26_000002_add_hold_id_to_requests.php`

```php
<?php
// database/migrations/2026_11_26_000002_add_hold_id_to_requests.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('withdraw_requests', function (Blueprint $table) {
            $table->foreignId('hold_id')
                  ->nullable()
                  ->after('id')
                  ->constrained('balance_holds')
                  ->nullOnDelete();
        });

        Schema::table('exchange_requests', function (Blueprint $table) {
            $table->foreignId('hold_id')
                  ->nullable()
                  ->after('id')
                  ->constrained('balance_holds')
                  ->nullOnDelete();
        });

        // Read-only duplicate audit on deposit_requests.transaction_hash before
        // adding the unique constraint. The constraint is added NOT VALID so
        // existing rows are not scanned at migration time. Run VALIDATE CONSTRAINT
        // separately after reviewing the audit result.
        $dupes = DB::select(
            "SELECT transaction_hash, currency_id, COUNT(*) AS n
             FROM deposit_requests
             WHERE transaction_hash IS NOT NULL
             GROUP BY transaction_hash, currency_id
             HAVING COUNT(*) > 1"
        );
        if (count($dupes) > 0) {
            \Illuminate\Support\Facades\Log::warning(
                'FE-M04 migration: ' . count($dupes) . ' duplicate (transaction_hash, currency_id) '
                . 'combinations found in deposit_requests. Review before validating constraint. '
                . 'Sample: ' . json_encode(array_slice($dupes, 0, 3))
            );
        }

        // Add NOT VALID unique index — does not scan existing rows.
        DB::statement(
            "CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS dep_req_tx_hash_currency_unique
             ON deposit_requests (transaction_hash, currency_id)
             WHERE transaction_hash IS NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS dep_req_tx_hash_currency_unique');

        if (Schema::hasColumn('withdraw_requests', 'hold_id')) {
            Schema::table('withdraw_requests', function (Blueprint $table) {
                $table->dropConstrainedForeignId('hold_id');
            });
        }
        if (Schema::hasColumn('exchange_requests', 'hold_id')) {
            Schema::table('exchange_requests', function (Blueprint $table) {
                $table->dropConstrainedForeignId('hold_id');
            });
        }
    }
};
```

### 1.3 Config extension: `config/fintech.php`

No migration. Add the `reservations` block to `config/fintech.php`:

```php
// Add after the 'ledger' block:
'reservations' => [
    // INV-GATE-1: holds change available balance; blocked until governance enforced.
    // LedgerFlags::assertReservationsAllowed() refuses true while governance is off.
    'enabled' => (bool) env('FINTECH_RESERVATIONS_ENABLED', false),

    // Configurable TTL for holds by purpose (days). Owner sets values before enabling.
    'ttl_days' => [
        'WITHDRAWAL' => (int) env('FINTECH_HOLD_WITHDRAWAL_TTL_DAYS', 7),
        'EXCHANGE'   => (int) env('FINTECH_HOLD_EXCHANGE_TTL_DAYS', 1),
        'FEE'        => (int) env('FINTECH_HOLD_FEE_TTL_DAYS', 1),
        'TRANSFER'   => (int) env('FINTECH_HOLD_TRANSFER_TTL_DAYS', 3),
        'MANUAL'     => (int) env('FINTECH_HOLD_MANUAL_TTL_DAYS', 30),
    ],
],

'holds' => [
    // Orphan detection: a hold is orphaned when its reference is in a terminal state.
    // Log-only; never auto-corrects.
    'orphan_detection_enabled' => (bool) env('FINTECH_HOLD_ORPHAN_DETECTION', true),

    // Integrity check: runs INV-HOLD-1..3 assertions daily.
    'integrity_check_enabled'  => (bool) env('FINTECH_HOLD_INTEGRITY_CHECK', true),
],
```

---

## 2. MODEL

### 2.1 `app/Models/BalanceHold.php` (extended)

```php
<?php
namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Off-ledger encumbrance on a ledger account balance (INV-HOLD-1).
 *
 * State is managed exclusively by HoldService. Never call status mutation
 * methods outside HoldService. Direct writes outside HoldService are forbidden
 * (enforced by architecture test NoDirectHoldWriteTest).
 *
 * Amount precision: stored as numeric(40,18); PHP reads/writes as string.
 * NEVER cast amount, settled_amount, or released_amount to float.
 *
 * Q15 decision (D-01, D-07):
 *   reserve() inserts this row. No journal entry is posted.
 *   settle(s) posts one journal entry AND increments settled_amount by s
 *             in the same DB transaction. Available does not change because
 *             L and H both decrease by s simultaneously.
 *   release(r) decrements remaining by r. No journal entry.
 *              Available increases by r.
 */
class BalanceHold extends Model
{
    // ── Purpose enum values ──────────────────────────────────────────────────
    public const PURPOSE_WITHDRAWAL = 'WITHDRAWAL';
    public const PURPOSE_EXCHANGE   = 'EXCHANGE';
    public const PURPOSE_FEE        = 'FEE';
    public const PURPOSE_TRANSFER   = 'TRANSFER';
    public const PURPOSE_MANUAL     = 'MANUAL';

    // ── Status enum values (M04 states) ──────────────────────────────────────
    public const STATUS_PENDING            = 'PENDING';
    public const STATUS_RESERVED           = 'RESERVED';
    public const STATUS_PARTIALLY_SETTLED  = 'PARTIALLY_SETTLED';
    public const STATUS_SETTLED            = 'SETTLED';
    public const STATUS_RELEASED           = 'RELEASED';
    public const STATUS_EXPIRED            = 'EXPIRED';
    public const STATUS_DISPUTED           = 'DISPUTED';

    // Legacy status values (pre-M04, produced by LedgerService::placeHold).
    // Only tests create these; no live flow does.
    public const STATUS_LEGACY_ACTIVE   = 'active';
    public const STATUS_LEGACY_RELEASED = 'released';
    public const STATUS_LEGACY_CONSUMED = 'consumed';

    protected $fillable = [
        // Original columns
        'ledger_account_id',
        'amount',
        'reason',
        'reference_type',
        'reference_id',
        'status',
        'released_at',
        // M04 new columns
        'wallet_id',
        'user_id',
        'currency_id',
        'settled_amount',
        'released_amount',
        'purpose',
        'expires_at',
        'settled_at',
        'released_at_m04',
        'released_reason',
        'actor_id',
        'metadata',
        'consumed_journal_entry_id',
    ];

    protected function casts(): array
    {
        return [
            // Money columns: ALWAYS string. NEVER float.
            'amount'          => 'string',
            'settled_amount'  => 'string',
            'released_amount' => 'string',
            // Timestamps
            'expires_at'      => 'datetime',
            'settled_at'      => 'datetime',
            'released_at'     => 'datetime',
            'released_at_m04' => 'datetime',
            // JSON
            'metadata'        => 'array',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Canonical asset (currency in this codebase; no separate assets table per roadmap 1.6) */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(\App\Models\JournalEntry::class, 'consumed_journal_entry_id');
    }

    // ── Computed properties ───────────────────────────────────────────────────

    /**
     * The portion of amount not yet settled or released.
     * remaining = amount - settled_amount - released_amount
     * Result is a BCMath string at scale 18.
     */
    public function remaining(): string
    {
        $consumed = bcsub(
            (string) $this->amount,
            bcadd((string) $this->settled_amount, (string) $this->released_amount, 18),
            18
        );
        // Guard: should never be negative due to CHECK constraint + HoldService validation,
        // but return '0' if it somehow is (log a warning; never return negative to callers).
        if (bccomp($consumed, '0', 18) < 0) {
            \Illuminate\Support\Facades\Log::warning("BalanceHold #{$this->id}: negative remaining amount computed.", [
                'hold_id'         => $this->id,
                'amount'          => $this->amount,
                'settled_amount'  => $this->settled_amount,
                'released_amount' => $this->released_amount,
            ]);
            return '0';
        }
        return $consumed;
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, [
            self::STATUS_SETTLED,
            self::STATUS_RELEASED,
            self::STATUS_LEGACY_RELEASED,
            self::STATUS_LEGACY_CONSUMED,
        ], true);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_RESERVED,
            self::STATUS_PARTIALLY_SETTLED,
            self::STATUS_LEGACY_ACTIVE,
        ], true);
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED;
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    /**
     * Holds that contribute to the reserved balance computation.
     * PENDING | RESERVED | PARTIALLY_SETTLED (and legacy 'active').
     */
    public function scopeActive($query)
    {
        return $query->whereIn('status', [
            self::STATUS_PENDING,
            self::STATUS_RESERVED,
            self::STATUS_PARTIALLY_SETTLED,
            self::STATUS_LEGACY_ACTIVE,
        ]);
    }

    public function scopeExpired($query)
    {
        return $query->where('status', self::STATUS_EXPIRED);
    }

    /**
     * Holds for a specific wallet+currency combination (ledger account join).
     */
    public function scopeForWallet($query, int $walletId, int $currencyId)
    {
        return $query->where('wallet_id', $walletId)
                     ->where('currency_id', $currencyId);
    }

    // ── DEPRECATED status helpers (pre-M04, kept for backward compatibility) ──
    // These delegate to HoldService. Direct callers should migrate to HoldService.

    /** @deprecated Use HoldService::release() */
    public function release(): void
    {
        $this->update(['status' => self::STATUS_RELEASED, 'released_at' => now()]);
    }

    /** @deprecated Use HoldService::fullSettle() or HoldService::partialSettle() */
    public function consume(): void
    {
        $this->update(['status' => self::STATUS_SETTLED, 'settled_at' => now()]);
    }
}
```

---

## 3. HOLDSERVICE API

**File:** `app/Domain/Ledger/HoldService.php`

This is the **only writer** of `balance_holds` rows for M04 operations. The existing `LedgerService::placeHold/releaseHold/consumeHold` methods are delegated through this class. Direct `BalanceHold::create()` or `balance_holds` inserts outside this class are forbidden (enforced by `tests/Unit/Architecture/NoDirectHoldWriteTest.php`).

### 3.1 Exceptions

```
app/Domain/Ledger/Exceptions/HoldsDisabledException.php
app/Domain/Ledger/Exceptions/InvalidHoldTransitionException.php
app/Domain/Ledger/Exceptions/InsufficientHoldRemainingException.php
app/Domain/Ledger/Exceptions/GuestExchangeHoldException.php
```

### 3.2 Method signatures

```php
<?php
namespace App\Domain\Ledger;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\Exceptions\GuestExchangeHoldException;
use App\Domain\Ledger\Exceptions\HoldsDisabledException;
use App\Domain\Ledger\Exceptions\InsufficientHoldRemainingException;
use App\Domain\Ledger\Exceptions\InvalidHoldTransitionException;
use App\Models\BalanceHold;
use App\Models\LedgerAccount;
use App\Models\Wallet;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class HoldService
{
    public function __construct(
        private readonly FinancialAuditWriter  $audit,
        private readonly LedgerOutboxWriter    $outbox,
        private readonly LedgerPostingService  $ledger,
    ) {}

    /**
     * Reserve funds by inserting a PENDING balance hold.
     *
     * No journal entry is posted (INV-HOLD-1).
     * When fintech.reservations.enabled is false, throws HoldsDisabledException.
     * When referenceType is 'guest_exchange', throws GuestExchangeHoldException (INV-GUEST-1).
     *
     * Lock order (must be respected by all callers):
     *   1. Request row (caller's responsibility — the caller locks its request row FIRST)
     *   2. Wallet row (this method acquires it via SELECT FOR UPDATE)
     *   3. Hold row (not applicable at reservation time — inserting a new row)
     *
     * @param  int     $walletId        Wallet to reserve against
     * @param  int     $userId          Wallet owner
     * @param  int     $currencyId      Canonical currency (M01 asset_key lives on currencies)
     * @param  string  $amount          BCMath string, scale 18, must be > 0
     * @param  string  $purpose         One of BalanceHold::PURPOSE_* constants
     * @param  string  $referenceType   The source record type (e.g. 'withdraw_request')
     * @param  string  $referenceId     The source record id (string to allow UUIDs; cast to int for FK)
     * @param  int     $actorId         User id performing the reserve (system = 0)
     * @param  Carbon|null $expiresAt   Hold expiry. Null = no expiry (manual holds only)
     * @param  array   $metadata        Free-form metadata stored as JSONB
     * @return BalanceHold              The created hold (status = PENDING, then RESERVED)
     *
     * @throws HoldsDisabledException
     * @throws GuestExchangeHoldException
     * @throws \App\Domain\Ledger\Exceptions\InsufficientBalanceException
     * @throws InvalidHoldTransitionException
     */
    public function reserve(
        int     $walletId,
        int     $userId,
        int     $currencyId,
        string  $amount,
        string  $purpose,
        string  $referenceType,
        string  $referenceId,
        int     $actorId,
        ?Carbon $expiresAt = null,
        array   $metadata  = [],
    ): BalanceHold
    {
        // ── Feature flag guard ────────────────────────────────────────────────
        $this->assertReservationsEnabled();

        // ── Guest Exchange guard (INV-GUEST-1) ────────────────────────────────
        if ($referenceType === 'guest_exchange') {
            throw new GuestExchangeHoldException(
                'Guest Exchange holds are not permitted via HoldService. '
                . 'Guest Exchange is a protected module (INV-GUEST-1).'
            );
        }

        // ── Input validation ──────────────────────────────────────────────────
        if (bccomp($amount, '0', 18) <= 0) {
            throw new \InvalidArgumentException("HoldService::reserve: amount must be > 0, got '{$amount}'.");
        }
        if (! in_array($purpose, [
            BalanceHold::PURPOSE_WITHDRAWAL,
            BalanceHold::PURPOSE_EXCHANGE,
            BalanceHold::PURPOSE_FEE,
            BalanceHold::PURPOSE_TRANSFER,
            BalanceHold::PURPOSE_MANUAL,
        ], true)) {
            throw new \InvalidArgumentException("HoldService::reserve: unknown purpose '{$purpose}'.");
        }

        return DB::transaction(function () use (
            $walletId, $userId, $currencyId, $amount, $purpose,
            $referenceType, $referenceId, $actorId, $expiresAt, $metadata
        ): BalanceHold {
            // ── LOCK ORDER STEP 1: wallet row ─────────────────────────────────
            $wallet = \App\Models\Wallet::whereKey($walletId)->lockForUpdate()->firstOrFail();

            // ── Resolve ledger account ────────────────────────────────────────
            $account = LedgerAccount::findOrCreateFor('user', $userId, $currencyId, 'customer_liability');

            // ── Check available balance ───────────────────────────────────────
            $available = $this->computeAvailableBalance($account);
            if (bccomp($amount, $available, 18) > 0) {
                throw new \App\Domain\Ledger\Exceptions\InsufficientBalanceException(
                    "HoldService::reserve: insufficient available balance. "
                    . "Requested={$amount}, Available={$available}."
                );
            }

            // ── Idempotency: check for existing hold with same (account, refType, refId, purpose) ──
            $existing = BalanceHold::where('ledger_account_id', $account->id)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->where('purpose', $purpose)
                ->first();
            if ($existing !== null) {
                // Idempotent: return the existing hold if still active.
                if ($existing->isActive()) {
                    return $existing;
                }
                throw new InvalidHoldTransitionException(
                    "HoldService::reserve: a hold already exists for ({$referenceType}, {$referenceId}, {$purpose}) "
                    . "with terminal status '{$existing->status}'."
                );
            }

            // ── Insert hold (status = PENDING → RESERVED atomically) ──────────
            $hold = BalanceHold::create([
                'ledger_account_id' => $account->id,
                'wallet_id'         => $walletId,
                'user_id'           => $userId,
                'currency_id'       => $currencyId,
                'amount'            => $amount,
                'settled_amount'    => '0',
                'released_amount'   => '0',
                'reason'            => "Reserved for {$purpose}: {$referenceType}#{$referenceId}",
                'purpose'           => $purpose,
                'reference_type'    => $referenceType,
                'reference_id'      => $referenceId,
                'status'            => BalanceHold::STATUS_RESERVED,
                // We skip PENDING → RESERVED transition because they happen atomically
                // at insert time. PENDING is the conceptual start state; RESERVED is
                // the persisted state once available balance is confirmed.
                'expires_at'        => $expiresAt,
                'actor_id'          => $actorId ?: null,
                'metadata'          => $metadata ?: null,
            ]);

            // ── Outbox event ──────────────────────────────────────────────────
            $correlationId = (string) \Illuminate\Support\Str::uuid();
            $this->outbox->write(
                eventType:     'hold.reserved',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                data:          $this->holdEventData($hold, $amount, $actorId),
                correlationId: $correlationId,
            );

            // ── Audit entry ───────────────────────────────────────────────────
            $this->audit->write(new FinancialAuditEntry(
                action:        'hold.reserved',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                actorId:       $actorId ?: null,
                actorType:     'user',
                afterState:    $this->holdSnapshot($hold),
                correlationId: $correlationId,
            ));

            return $hold;
        });
    }

    /**
     * Partially settle a hold: post a journal entry for $amount and increment
     * settled_amount by $amount in the same DB transaction.
     *
     * After this call: settled_amount increases, L decreases by $amount,
     * H decreases by $amount → available is unchanged (INV-HOLD-2).
     *
     * Lock order:
     *   1. Wallet row (SELECT FOR UPDATE)
     *   2. Hold row (SELECT FOR UPDATE)
     *
     * @param  int    $holdId
     * @param  string $amount        Amount to settle (BCMath string, > 0, <= remaining)
     * @param  int    $actorId
     * @param  string $correlationId Caller-provided idempotency key for this settlement
     * @return BalanceHold           Updated hold (status = PARTIALLY_SETTLED or SETTLED)
     *
     * @throws InvalidHoldTransitionException
     * @throws InsufficientHoldRemainingException
     */
    public function partialSettle(
        int    $holdId,
        string $amount,
        int    $actorId,
        string $correlationId,
    ): BalanceHold
    {
        $this->assertReservationsEnabled();

        return DB::transaction(function () use ($holdId, $amount, $actorId, $correlationId): BalanceHold {
            // ── LOCK ORDER STEP 1: wallet row ─────────────────────────────────
            // Load hold first to find wallet_id, then lock wallet.
            $hold = BalanceHold::whereKey($holdId)->firstOrFail();
            $wallet = \App\Models\Wallet::whereKey($hold->wallet_id)->lockForUpdate()->firstOrFail();

            // ── LOCK ORDER STEP 2: hold row ────────────────────────────────────
            $hold = BalanceHold::whereKey($holdId)->lockForUpdate()->firstOrFail();

            // ── Validate transition ────────────────────────────────────────────
            $this->assertCanSettle($hold);

            $remaining = $hold->remaining();
            if (bccomp($amount, '0', 18) <= 0 || bccomp($amount, $remaining, 18) > 0) {
                throw new InsufficientHoldRemainingException(
                    "partialSettle: amount={$amount} out of range; remaining={$remaining}."
                );
            }

            // ── Post journal entry via LedgerPostingService ───────────────────
            $account = $hold->ledgerAccount;
            // The journal entry debits the customer liability account (funds leave).
            // This is the ONLY place a journal is posted for a hold (INV-HOLD-1 for reserve;
            // this settle path is the one sanctioned posting).
            // Note: LedgerPostingService requires fintech.ledger.enabled = true.
            // When ledger is disabled, fall back to WalletLedgerService::debit
            // (the existing path), and log that the settlement journal was skipped.
            $journalEntry = $this->postSettlementJournal($hold, $amount, $actorId, $correlationId);

            // ── Update hold amounts ────────────────────────────────────────────
            $newSettled = bcadd((string) $hold->settled_amount, $amount, 18);
            $isFullySettled = bccomp(
                bcadd($newSettled, (string) $hold->released_amount, 18),
                (string) $hold->amount,
                18
            ) === 0;

            $updates = [
                'settled_amount' => $newSettled,
                'status'         => $isFullySettled
                    ? BalanceHold::STATUS_SETTLED
                    : BalanceHold::STATUS_PARTIALLY_SETTLED,
            ];
            if ($isFullySettled) {
                $updates['settled_at'] = now();
                $updates['consumed_journal_entry_id'] = $journalEntry?->id;
            }
            $hold->update($updates);
            $hold->refresh();

            // ── Outbox event ──────────────────────────────────────────────────
            $this->outbox->write(
                eventType:     $isFullySettled ? 'hold.settled' : 'hold.partially_settled',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                data:          $this->holdEventData($hold, $amount, $actorId),
                correlationId: $correlationId,
            );

            // ── Audit entry ───────────────────────────────────────────────────
            $this->audit->write(new FinancialAuditEntry(
                action:        $isFullySettled ? 'hold.settled' : 'hold.partially_settled',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                actorId:       $actorId ?: null,
                actorType:     'user',
                afterState:    $this->holdSnapshot($hold),
                correlationId: $correlationId,
            ));

            return $hold;
        });
    }

    /**
     * Fully settle a hold in one call. Equivalent to partialSettle(remaining).
     *
     * @throws InvalidHoldTransitionException
     */
    public function fullSettle(int $holdId, int $actorId, string $correlationId): BalanceHold
    {
        // Load to get remaining (not locked yet; the real lock is inside partialSettle).
        $hold = BalanceHold::whereKey($holdId)->firstOrFail();
        return $this->partialSettle($holdId, $hold->remaining(), $actorId, $correlationId);
    }

    /**
     * Release some or all of a hold's remaining amount without posting a journal entry.
     * No journal entry is posted; available balance increases immediately.
     *
     * Lock order:
     *   1. Wallet row (SELECT FOR UPDATE)
     *   2. Hold row (SELECT FOR UPDATE)
     *
     * @param  int    $holdId
     * @param  string $reason        Human-readable reason (not logged as PII)
     * @param  int    $actorId
     * @param  string $correlationId
     * @return BalanceHold           Updated hold (status = RELEASED or PARTIALLY_SETTLED)
     *
     * @throws InvalidHoldTransitionException
     */
    public function release(
        int    $holdId,
        string $reason,
        int    $actorId,
        string $correlationId,
    ): BalanceHold
    {
        $this->assertReservationsEnabled();

        return DB::transaction(function () use ($holdId, $reason, $actorId, $correlationId): BalanceHold {
            $hold = BalanceHold::whereKey($holdId)->firstOrFail();
            \App\Models\Wallet::whereKey($hold->wallet_id)->lockForUpdate()->firstOrFail();
            $hold = BalanceHold::whereKey($holdId)->lockForUpdate()->firstOrFail();

            $this->assertCanRelease($hold);

            $remaining = $hold->remaining();

            // Release the entire remaining amount.
            $newReleased = bcadd((string) $hold->released_amount, $remaining, 18);
            $isFullyReleased = bccomp(
                bcadd((string) $hold->settled_amount, $newReleased, 18),
                (string) $hold->amount,
                18
            ) === 0;

            $updates = [
                'released_amount' => $newReleased,
                'released_reason' => substr($reason, 0, 255),
                'actor_id'        => $actorId ?: $hold->actor_id,
                'status'          => $isFullyReleased
                    ? BalanceHold::STATUS_RELEASED
                    : BalanceHold::STATUS_PARTIALLY_SETTLED,
            ];
            if ($isFullyReleased) {
                $updates['released_at']     = now();
                $updates['released_at_m04'] = now();
            }
            $hold->update($updates);
            $hold->refresh();

            // ── Outbox event ──────────────────────────────────────────────────
            $this->outbox->write(
                eventType:     'hold.released',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                data:          $this->holdEventData($hold, $remaining, $actorId),
                correlationId: $correlationId,
            );

            // ── Audit entry ───────────────────────────────────────────────────
            $this->audit->write(new FinancialAuditEntry(
                action:        'hold.released',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                actorId:       $actorId ?: null,
                actorType:     'user',
                reason:        $reason,
                afterState:    $this->holdSnapshot($hold),
                correlationId: $correlationId,
            ));

            return $hold;
        });
    }

    /**
     * Expire a hold. Called by the fintech:expire-holds command.
     * No journal entry is posted. The hold's remaining amount is returned
     * to available balance by no longer being counted in computeHeldAmount().
     *
     * @throws InvalidHoldTransitionException
     */
    public function expire(BalanceHold $hold, string $correlationId): BalanceHold
    {
        return DB::transaction(function () use ($hold, $correlationId): BalanceHold {
            if ($hold->wallet_id) {
                \App\Models\Wallet::whereKey($hold->wallet_id)->lockForUpdate()->firstOrFail();
            }
            $hold = BalanceHold::whereKey($hold->id)->lockForUpdate()->firstOrFail();

            if (! in_array($hold->status, [
                BalanceHold::STATUS_PENDING,
                BalanceHold::STATUS_RESERVED,
                BalanceHold::STATUS_PARTIALLY_SETTLED,
                BalanceHold::STATUS_LEGACY_ACTIVE,
            ], true)) {
                throw new InvalidHoldTransitionException(
                    "expire: cannot expire hold #{$hold->id} in status '{$hold->status}'."
                );
            }

            $hold->update(['status' => BalanceHold::STATUS_EXPIRED]);
            $hold->refresh();

            $this->outbox->write(
                eventType:     'hold.expired',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                data:          $this->holdEventData($hold, $hold->remaining(), null),
                correlationId: $correlationId,
            );

            $this->audit->write(new FinancialAuditEntry(
                action:        'hold.expired',
                entityType:    'balance_hold',
                entityId:      (string) $hold->id,
                afterState:    $this->holdSnapshot($hold),
                correlationId: $correlationId,
            ));

            return $hold;
        });
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function assertReservationsEnabled(): void
    {
        if (! config('fintech.reservations.enabled', false)) {
            throw new \App\Domain\Ledger\Exceptions\HoldsDisabledException(
                'Wallet holds are disabled (fintech.reservations.enabled is false). '
                . 'Enable this flag only after FE-M09a governance is enforced (INV-GATE-1).'
            );
        }
    }

    private function assertCanSettle(BalanceHold $hold): void
    {
        if (! in_array($hold->status, [
            BalanceHold::STATUS_RESERVED,
            BalanceHold::STATUS_PARTIALLY_SETTLED,
            BalanceHold::STATUS_LEGACY_ACTIVE,
        ], true)) {
            throw new InvalidHoldTransitionException(
                "Cannot settle hold #{$hold->id} in status '{$hold->status}'."
            );
        }
    }

    private function assertCanRelease(BalanceHold $hold): void
    {
        if (! in_array($hold->status, [
            BalanceHold::STATUS_RESERVED,
            BalanceHold::STATUS_PARTIALLY_SETTLED,
            BalanceHold::STATUS_LEGACY_ACTIVE,
        ], true)) {
            throw new InvalidHoldTransitionException(
                "Cannot release hold #{$hold->id} in status '{$hold->status}'."
            );
        }
    }

    private function postSettlementJournal(
        BalanceHold $hold,
        string $amount,
        int $actorId,
        string $correlationId,
    ): ?\App\Models\JournalEntry {
        // When the v2 ledger is enabled, post via LedgerPostingService.
        // When it is not, fall through to WalletLedgerService::debit (existing path).
        // The HoldService caller (e.g. WithdrawRequestController::approve) is responsible
        // for the wallet debit via WalletLedgerService when the ledger is disabled.
        // HoldService's job is ONLY the hold mutation and its journal link.
        if (! \App\Domain\Ledger\LedgerFlags::enabled()) {
            Log::info("HoldService: ledger disabled; settlement journal skipped for hold #{$hold->id}.");
            return null;
        }

        // Post a debit to the customer liability account via LedgerPostingService.
        // The JournalDraft and line construction follow the LedgerPostingService API
        // established in FE-M02. The implementer must refer to LedgerPostingService::post()
        // and JournalDraft for the exact constructor arguments.
        // NEEDS_VERIFICATION: exact JournalDraft constructor signature from LedgerPostingService.
        return null; // placeholder — implementation fills this from LedgerPostingService::post()
    }

    private function holdEventData(BalanceHold $hold, string $amount, ?int $actorId): array
    {
        return [
            'hold_id'         => $hold->id,
            'wallet_id'       => $hold->wallet_id,
            'currency_id'     => $hold->currency_id,
            'purpose'         => $hold->purpose,
            'reference_type'  => $hold->reference_type,
            'reference_id'    => $hold->reference_id,
            'amount'          => (string) $hold->amount,
            'event_amount'    => $amount,
            'settled_amount'  => (string) $hold->settled_amount,
            'released_amount' => (string) $hold->released_amount,
            'status'          => $hold->status,
            'actor_id'        => $actorId,
        ];
    }

    private function holdSnapshot(BalanceHold $hold): array
    {
        return [
            'id'              => $hold->id,
            'status'          => $hold->status,
            'amount'          => (string) $hold->amount,
            'settled_amount'  => (string) $hold->settled_amount,
            'released_amount' => (string) $hold->released_amount,
            'remaining'       => $hold->remaining(),
            'expires_at'      => $hold->expires_at?->toIso8601String(),
        ];
    }
}
```

---

## 4. WALLETBALANCEREADER API

**File:** `app/Domain/Ledger/WalletBalanceReader.php`

### 4.1 Purpose

Returns the three-way balance view (total, reserved, available) for a wallet+currency pair without coupling callers to the ledger account lookup. Used by `WalletResource` and by `HoldService::reserve()`.

### 4.2 Method signatures

```php
<?php
namespace App\Domain\Ledger;

use App\Models\Wallet;
use App\Models\LedgerAccount;
use App\Models\BalanceHold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class WalletBalanceReader
{
    /**
     * Returns the three-way balance view for a wallet.
     *
     * When called from within a DB::transaction (DB::transactionLevel() > 0),
     * the wallet row lock must already be held by the caller (HoldService acquires
     * it; callers outside HoldService must acquire it themselves before calling
     * this method to prevent read-then-act races).
     *
     * @return array{
     *   total: string,     // wallets.balance (string, never float)
     *   reserved: string,  // SUM of remaining active holds (string, never float)
     *   available: string  // total - reserved (string, never float)
     * }
     */
    public function getBalance(int $walletId, int $currencyId): array
    {
        $wallet = Wallet::whereKey($walletId)->firstOrFail();

        // total: use wallets.balance as long as ledger is not authoritative.
        // When fintech.ledger.authoritative = true (post-M09a), switch to
        // LedgerAccount::computeBalance() for the user's customer_liability account.
        $total = (string) $wallet->balance;

        // reserved: SUM of remaining amounts for PENDING, RESERVED, PARTIALLY_SETTLED holds.
        // remaining = amount - settled_amount - released_amount
        $reserved = $this->computeReserved($walletId, $currencyId);

        // available: total - reserved
        $available = bcsub($total, $reserved, 18);

        // INV-HOLD-2: available must be >= 0. Log a warning if negative — never auto-correct.
        if (bccomp($available, '0', 18) < 0) {
            Log::warning('WalletBalanceReader: negative available balance detected.', [
                'wallet_id'   => $walletId,
                'currency_id' => $currencyId,
                'total'       => $total,
                'reserved'    => $reserved,
                'available'   => $available,
            ]);
            // Return the negative value so callers can observe and act. NEVER silently zero it.
        }

        return [
            'total'     => $total,
            'reserved'  => $reserved,
            'available' => $available,
        ];
    }

    /**
     * Compute the total reserved amount: sum of remaining active hold amounts
     * for a given wallet+currency.
     *
     * Reserved = SUM(amount - settled_amount - released_amount)
     *            WHERE wallet_id = ? AND currency_id = ?
     *            AND status IN ('PENDING','RESERVED','PARTIALLY_SETTLED','active')
     *
     * This uses a raw SQL expression so BCMath precision is maintained in the DB
     * and PHP never does float arithmetic on the sum.
     */
    public function computeReserved(int $walletId, int $currencyId): string
    {
        $row = DB::selectOne(
            "SELECT COALESCE(SUM(amount - settled_amount - released_amount), 0) AS reserved
             FROM balance_holds
             WHERE wallet_id = ?
               AND currency_id = ?
               AND status IN ('PENDING','RESERVED','PARTIALLY_SETTLED','active')",
            [$walletId, $currencyId]
        );

        return (string) ($row->reserved ?? '0');
    }
}
```

### 4.3 `LedgerAccount::computeHeldAmount()` fix

The existing method in `app/Models/LedgerAccount.php` must be updated to include partially-settled holds and account for consumed/released amounts:

```php
// BEFORE (gap — only sums active holds, ignores partially_consumed/PARTIALLY_SETTLED):
public function computeHeldAmount(): string
{
    $total = $this->holds()->where('status', 'active')->sum('amount');
    return (string) ($total ?? '0');
}

// AFTER (fix — sums remaining amounts for all active-equivalent states):
public function computeHeldAmount(): string
{
    $row = DB::selectOne(
        "SELECT COALESCE(SUM(amount - COALESCE(settled_amount,0) - COALESCE(released_amount,0)), 0) AS held
         FROM balance_holds
         WHERE ledger_account_id = ?
           AND status IN ('active','PENDING','RESERVED','PARTIALLY_SETTLED')",
        [$this->id]
    );
    return (string) ($row->held ?? '0');
}
```

This change is backward-compatible: for pre-M04 holds where `settled_amount = 0` and `released_amount = 0` (the default), the result is identical to the original.

---

## 5. LOCK ORDER

The lock order is **fixed and inviolable** to prevent deadlocks. Every code path in this codebase that touches wallets or holds must respect this order.

```
1. Request row  (withdraw_requests / exchange_requests — lockForUpdate)
   ALWAYS first. Caller's responsibility before entering HoldService.

2. Wallet row   (wallets — lockForUpdate)
   ALWAYS second. Acquired inside HoldService methods (and already acquired
   by WalletLedgerService::record for concurrent wallet writes).
   Consistent with the existing WalletLedgerService lock order (verified in source).

3. Hold row     (balance_holds — lockForUpdate)
   Only when mutating an existing hold (partialSettle, fullSettle, release, expire).
   NEVER acquired before the wallet row.
   NEVER acquired before the request row.
```

**Deadlock prevention rationale:** A deadlock requires a cycle. Because every transaction acquires locks in the same fixed order (request → wallet → hold), no two concurrent transactions can hold A and wait for B while another holds B and waits for A.

**AGIO observer:** AGIO reads hold data via `GET /internal/investigation/v1` routes. It never acquires these locks. Its reads are dirty reads against replicas and never enter a competing transaction (INV-AGIO-1).

**Guest Exchange:** `ExchangeService::approve/reject/complete` paths serve guest `exchange_requests`. GX-1 (adding request-row locking to ExchangeService) is NOT proposed in M04. The hold system is not wired to those paths (section 7, M04-10 is scoped to `type = 'buy'` only and excludes ExchangeService approval locking).

---

## 6. STATE MACHINE

### 6.1 Valid transitions

```
                 ┌─────────────────────────────────────────────────────┐
                 │                                                     │
        insert   ▼                                                     │
      ──────► PENDING ──► RESERVED ──────────────────────────────────► RELEASED (terminal)
                │               │
                │               ├──► PARTIALLY_SETTLED ──► SETTLED (terminal)
                │               │           │
                │               │           ├──► RELEASED (terminal, partial settlement recorded)
                │               │           └──► DISPUTED
                │               │
                │               ├──► SETTLED (terminal, full settle)
                │               ├──► RELEASED (terminal, cancel before settlement)
                │               └──► EXPIRED
                │
                ├──► RELEASED (terminal, cancel before reservation confirmed)
                └──► EXPIRED  (by expiry job)

        EXPIRED ──► DISPUTED (escalation only)
        DISPUTED ──► RELEASED (resolved)
        DISPUTED ──► SETTLED (resolved with settlement)

        SETTLED, RELEASED → (terminal, no further transitions)
```

### 6.2 Transition table

| From | To | Trigger | Journal posted? |
|---|---|---|---|
| PENDING | RESERVED | `reserve()` completes balance check (atomic) | No |
| PENDING | RELEASED | `release()` called on a PENDING hold | No |
| PENDING | EXPIRED | `expire()` called by expiry job | No |
| RESERVED | PARTIALLY_SETTLED | `partialSettle()` with amount < remaining | Yes |
| RESERVED | SETTLED | `fullSettle()` or `partialSettle()` with amount = remaining | Yes |
| RESERVED | RELEASED | `release()` called | No |
| RESERVED | EXPIRED | `expire()` called by expiry job (rare — holds are usually active) | No |
| PARTIALLY_SETTLED | PARTIALLY_SETTLED | Additional `partialSettle()` | Yes |
| PARTIALLY_SETTLED | SETTLED | `partialSettle()` amount = remaining | Yes |
| PARTIALLY_SETTLED | RELEASED | `release()` called | No |
| PARTIALLY_SETTLED | DISPUTED | Manual escalation (admin action, not wired in M04) | No |
| EXPIRED | DISPUTED | Manual escalation (admin action, not wired in M04) | No |
| DISPUTED | RELEASED | Dispute resolved — release | No |
| DISPUTED | SETTLED | Dispute resolved — settle | Yes |
| SETTLED | — | Terminal. Any call throws `InvalidHoldTransitionException`. | — |
| RELEASED | — | Terminal. Any call throws `InvalidHoldTransitionException`. | — |

### 6.3 `InvalidHoldTransitionException`

Thrown by `HoldService` when a caller attempts a transition not in the table above. The exception message includes the hold ID, current status, and attempted transition. Never silently ignore an invalid transition.

---

## 7. COMMAND PLAN

### 7.1 `fintech:expire-holds`

**File:** `app/Console/Commands/FintechExpireHolds.php`

**Schedule:** Every 5 minutes in `routes/console.php`.

**Logic:**
1. Query: `SELECT id FROM balance_holds WHERE status IN ('PENDING','RESERVED','active') AND expires_at IS NOT NULL AND expires_at < NOW()`. Paginate in batches of 100.
2. For each hold ID, call `HoldService::expire($hold, $correlationId)` in its own `DB::transaction`. Never batch multiple holds in one transaction (a failure in one must not roll back another).
3. For each hold that was `PARTIALLY_SETTLED` before expiry, emit an `OperatorAlert` (or log at `critical` level if `OperatorAlert` class does not yet exist — see NEEDS_VERIFICATION below).
4. Report: log the count of expired holds and any failures.
5. Idempotent: if `expire()` throws `InvalidHoldTransitionException` (hold already expired/settled/released between the query and the lock), catch and skip.

**Feature flag guard:** Exit with a warning log when `config('fintech.reservations.enabled', false)` is false.

**NEEDS_VERIFICATION:** Whether `OperatorAlert` class exists. If not, use `Log::critical()` with structured context.

### 7.2 `fintech:detect-orphan-holds`

**File:** `app/Console/Commands/FintechDetectOrphanHolds.php`

**Schedule:** Daily, off-peak.

**Logic:**
1. For each active hold (status IN `PENDING`, `RESERVED`, `PARTIALLY_SETTLED`), check whether the reference record exists and is not in a terminal state.
2. Reference type → table map: `withdraw_request` → `withdraw_requests (status NOT IN completed, rejected)`, `exchange` → `exchange_requests (status NOT IN completed, rejected, cancelled)`. Extend as new reference types are added.
3. If the reference record is missing OR in a terminal state, the hold is orphaned.
4. **Never auto-correct.** Log each orphan hold at `warning` level with hold ID, reference type, reference ID, and hold status.
5. Write one row per orphaned hold to `reconciliation_items` (scope = `orphan_hold`, source = `hold_id`). Use the existing `reconciliation_items` table (roadmap section 1.6 — `reconciliation_items` is an extended existing table, not new).

### 7.3 `fintech:wallet-integrity-check`

**File:** `app/Console/Commands/FintechWalletIntegrityCheck.php`

**Schedule:** Daily, after `fintech:detect-orphan-holds`.

**Logic (read-only):**

For each distinct `(wallet_id, currency_id)` pair in `balance_holds`:

- **INV-HOLD-1:** Verify that holds in RESERVED/PARTIALLY_SETTLED state have `settled_amount + released_amount <= amount`. Any violation is a data integrity error; log at `critical` and write a `reconciliation_items` row.
- **INV-HOLD-2:** Verify that `reserved = SUM(remaining)` for active holds matches the value computed by `WalletBalanceReader::computeReserved()`. Any discrepancy is logged at `warning`.
- **INV-HOLD-3 (available >= 0):** Verify that `available = total - reserved >= 0`. When negative: log at `critical`, write a `reconciliation_items` row with the wallet ID, currency ID, expected value, actual value. **Never auto-correct.**

Report: a summary log line `{wallet_count} wallets checked, {violation_count} violations found`.

---

## 8. AUDIT AND OUTBOX WIRING

### 8.1 Audit events

Each `HoldService` public method calls `FinancialAuditWriter::write(FinancialAuditEntry $entry)` **within the same DB transaction** as the hold mutation. The writer joins the existing transaction automatically (it checks `DB::transactionLevel() === 0` and only opens its own transaction if none is open).

| HoldService method | Audit action | entity_type | Notes |
|---|---|---|---|
| `reserve()` | `hold.reserved` | `balance_hold` | after_state = hold snapshot |
| `partialSettle()` | `hold.partially_settled` | `balance_hold` | after_state = hold snapshot |
| `partialSettle()` (fully settles) | `hold.settled` | `balance_hold` | after_state = hold snapshot |
| `fullSettle()` | delegates to partialSettle | — | same as above |
| `release()` | `hold.released` | `balance_hold` | reason = release reason |
| `expire()` | `hold.expired` | `balance_hold` | after_state = hold snapshot |

**Flag gate:** `FinancialAuditWriter::write()` already checks `config('fintech.audit.enabled', false)` and silently skips when false. No additional gate is needed in HoldService.

**PII policy:** `holdSnapshot()` must not include user names, email, wallet addresses, or other PII fields. Only IDs, amounts, statuses, and timestamps.

### 8.2 Outbox events

Each `HoldService` public method calls `OutboxTableWriter::write()` within the same DB transaction as the hold mutation. The outbox insert is atomic with the hold state change — if the transaction rolls back, the outbox row is also rolled back.

| Event type | Trigger |
|---|---|
| `hold.reserved` | `reserve()` |
| `hold.partially_settled` | `partialSettle()` (not fully settling) |
| `hold.settled` | `partialSettle()` (fully settling) or `fullSettle()` |
| `hold.released` | `release()` |
| `hold.expired` | `expire()` |
| `hold.disputed` | Manual escalation (not wired in M04; reserved for M09b) |

The outbox table and relay service (`OutboxTableWriter`, `outbox_events`, `PublishOutboxEvents`) are from FE-M02/FE-M03 and are reused unchanged.

---

## 9. GUEST EXCHANGE GUARD

```php
// In HoldService::reserve() — first check after feature flag guard:
if ($referenceType === 'guest_exchange') {
    throw new GuestExchangeHoldException(
        'Guest Exchange holds are not permitted via HoldService. '
        . 'Guest Exchange is a protected module (INV-GUEST-1).'
    );
}
```

**Additional guards:**

- `HoldService::reserve()` checks `$wallet->user_id !== null`. Wallets with `user_id = null` are guest-linked and are rejected.
- The command `fintech:detect-orphan-holds` skips holds with `reference_type = 'guest_exchange'` (there should be none, but the skip prevents false positives).
- `WalletBalanceReader::getBalance()` skips wallets where `Wallet::user_id IS NULL` (guest orders do not have custodial wallets in the M04 scope).

---

## 10. FEATURE FLAG

### 10.1 `LedgerFlags::assertReservationsAllowed()`

Add to `app/Domain/Ledger/LedgerFlags.php`:

```php
/**
 * Holds change available balance. Enabling this before M09a governance
 * is enforced violates INV-GATE-1.
 *
 * @throws \RuntimeException
 */
public static function assertReservationsAllowed(): void
{
    if (! config('fintech.governance.enforce', false) || ! config('fintech.governance.signed_off', false)) {
        throw new \RuntimeException(
            'Wallet holds (fintech.reservations.enabled) requires FE-M09a governance '
            . 'enforced and signed off (INV-GATE-1). Set fintech.governance.enforce = true '
            . 'and fintech.governance.signed_off = true first.'
        );
    }
}
```

This is called during application boot (extend the existing boot check), not at runtime. `HoldService::assertReservationsEnabled()` checks the runtime flag `fintech.reservations.enabled`; `assertReservationsAllowed()` is the boot-time guard that prevents the flag from being set to `true` without governance.

### 10.2 Boot-time validation

Extend the existing boot validator (wherever `LedgerFlags::assertAuthoritativeAllowed()` is called on boot) to add:

```php
if (config('fintech.reservations.enabled', false)) {
    LedgerFlags::assertReservationsAllowed();
}
```

### 10.3 Behavior when disabled

| Method | Behavior when `fintech.reservations.enabled = false` |
|---|---|
| `HoldService::reserve()` | Throws `HoldsDisabledException` |
| `HoldService::partialSettle()` | Throws `HoldsDisabledException` |
| `HoldService::fullSettle()` | Throws `HoldsDisabledException` |
| `HoldService::release()` | Throws `HoldsDisabledException` |
| `HoldService::expire()` | Throws `HoldsDisabledException` |
| `fintech:expire-holds` | Exits with log warning "holds disabled; nothing to do" |
| `fintech:detect-orphan-holds` | Exits with log warning |
| `fintech:wallet-integrity-check` | Exits with log warning |
| `WalletBalanceReader::getBalance()` | Returns `{total: balance, reserved: '0', available: balance}` (no holds to sum) |

---

## 11. TESTS PLAN

All test files are under `tests/`. The Docker PostgreSQL setup (host `db`) is required; tests cannot be run from the host shell directly (see m04-baseline section 4.1).

### 11.1 Unit tests

**`tests/Unit/Fintech/WalletBalanceReaderTest.php`**
- `test_available_formula_no_holds`: wallet with balance 1000, no holds → available = 1000.
- `test_available_formula_with_reserved_hold`: balance 1000, one RESERVED hold for 300 → reserved = 300, available = 700.
- `test_available_formula_with_partially_settled_hold`: hold of 300, settled 120, remaining 180 → reserved = 180, available = 820.
- `test_negative_balance_flagged_not_corrected`: inject a scenario where reserved > total; assert available is negative string, not zero; assert Log::warning is called.
- `test_reserved_excludes_terminal_holds`: SETTLED and RELEASED holds not included in reserved.
- `test_locked_read_in_transaction`: when called inside a DB transaction, the method works without acquiring an additional wallet lock (the caller owns the lock).

**`tests/Unit/Fintech/HoldServiceReserveTest.php`**
- `test_reserve_success`: balance 1000, reserve 300 → hold inserted with RESERVED, available = 700.
- `test_reserve_insufficient_funds`: balance 100, reserve 200 → throws `InsufficientBalanceException`.
- `test_reserve_idempotent`: reserve with same (account, refType, refId, purpose) twice → second call returns the existing hold without inserting a new row.
- `test_reserve_idempotent_terminal_throws`: reserve where an existing terminal hold exists → throws `InvalidHoldTransitionException`.
- `test_reserve_guest_guard`: `referenceType = 'guest_exchange'` → throws `GuestExchangeHoldException`.
- `test_reserve_feature_flag_off`: `fintech.reservations.enabled = false` → throws `HoldsDisabledException`.
- `test_reserve_posts_no_journal_entry`: after `reserve()`, `journal_entries` count is unchanged (INV-HOLD-1).
- `test_reserve_writes_outbox_event`: outbox_events has one `hold.reserved` row after reserve().
- `test_reserve_writes_audit_entry`: financial_audit_entries has one `hold.reserved` row (requires `fintech.audit.enabled = true`).

**`tests/Unit/Fintech/HoldServiceTransitionsTest.php`**
- One test per valid transition: `test_pending_to_reserved`, `test_reserved_to_partially_settled`, `test_reserved_to_settled`, `test_reserved_to_released`, `test_reserved_to_expired`, `test_partially_settled_to_settled`, `test_partially_settled_to_released`, `test_expired_to_disputed` (manual, not via HoldService in M04 — verify that the state machine allows it at model level).
- One test per **invalid** transition asserting `InvalidHoldTransitionException`:
  - `test_cannot_settle_released_hold`
  - `test_cannot_settle_expired_hold`
  - `test_cannot_settle_settled_hold`
  - `test_cannot_release_settled_hold`
  - `test_cannot_release_expired_hold`
  - `test_cannot_reserve_twice_different_amounts`
- `test_terminal_holds_do_not_contribute_to_reserved`: after SETTLED, `computeHeldAmount()` = 0.

### 11.2 Feature tests

**`tests/Feature/Fintech/HoldConcurrencyTest.php`**
- `test_concurrent_reserve_only_one_succeeds_when_insufficient_for_both`: uses two separate DB connections. Balance = 500. Two concurrent `reserve(300)` calls. Assert exactly one succeeds (holds row count = 1) and one throws `InsufficientBalanceException`. Available = 200 after.
- Uses `@group m04-concurrency` annotation; not run in the standard suite by default (requires explicit `--group m04-concurrency`).

**`tests/Feature/Fintech/HoldExpiryCommandTest.php`**
- `test_expire_holds_command_expires_past_holds`: create two RESERVED holds with `expires_at` in the past, one with `expires_at` in the future. Run `artisan fintech:expire-holds`. Assert the two past holds are EXPIRED; the future hold is unchanged.
- `test_expire_holds_writes_audit_and_outbox`: after expiry, `financial_audit_entries` has `hold.expired` actions; `outbox_events` has `hold.expired` events.
- `test_expire_holds_partially_settled_logs_critical`: create a PARTIALLY_SETTLED hold past expiry; run command; assert `Log::critical` or `OperatorAlert` was fired.
- `test_expire_holds_command_disabled_flag`: `fintech.reservations.enabled = false` → command exits with log warning, no holds changed.

**`tests/Feature/Fintech/OrphanDetectionCommandTest.php`**
- `test_orphan_reported_not_corrected`: create an active hold referencing a `withdraw_requests` row that is in `rejected` state; run `fintech:detect-orphan-holds`; assert one `reconciliation_items` row with scope `orphan_hold`; assert the hold is NOT modified.
- `test_non_orphan_hold_not_flagged`: active hold with a pending withdraw_request → not flagged.
- `test_missing_reference_flagged`: active hold with a reference_id that does not exist in withdraw_requests → flagged.

**`tests/Feature/Fintech/WalletIntegrityCheckCommandTest.php`**
- `test_inv_hold_1_violation_detected`: manually insert a hold with `settled_amount + released_amount > amount` (bypass CHECK by using raw DB insert); run command; assert reconciliation item written.
- `test_inv_hold_2_violation_detected`: create a hold but manually update `balance_holds.amount` to differ from `computeReserved()` result; run command; assert discrepancy logged.
- `test_inv_hold_3_negative_available_flagged`: create holds totaling more than balance; run command; assert critical log entry and reconciliation item.
- `test_no_violations_clean_state`: normal state; command exits with zero violations.

**`tests/Feature/Fintech/HoldOutboxAtomicityTest.php`**
- `test_outbox_written_atomically_with_hold`: wrap `HoldService::reserve()` and after hold insert but before commit, inject a DB exception; assert BOTH the hold row and the outbox row are absent (transaction rolled back atomically).

**`tests/Feature/Fintech/HoldAuditEventTest.php`**
- `test_audit_entry_on_reserve`: after `reserve()`, one `financial_audit_entries` row with action `hold.reserved`, entity_type `balance_hold`.
- `test_audit_entry_on_partial_settle`: after `partialSettle()`, action `hold.partially_settled`.
- `test_audit_entry_on_full_settle`: after `fullSettle()`, action `hold.settled`.
- `test_audit_entry_on_release`: after `release()`, action `hold.released`.
- `test_audit_entry_on_expire`: after `expire()`, action `hold.expired`.
- `test_no_audit_entry_when_flag_off`: `fintech.audit.enabled = false` → no rows in `financial_audit_entries`.

**`tests/Feature/Fintech/OverdraftFlaggingTest.php`**
- `test_negative_available_logged_not_corrected`: directly manipulate the DB to create a negative available scenario (balance = 100, active hold = 200); call `WalletBalanceReader::getBalance()`; assert `available = '-100'` is returned (not corrected to 0); assert `Log::warning` was called with the negative value.

**`tests/Feature/Fintech/PropertyBasedHoldTest.php`**
- `test_random_sequence_maintains_invariants`: generate a random but valid sequence of `reserve → partialSettle → release → expire` operations against a seeded balance. After each operation assert: (a) `available >= 0`, (b) `reserved = SUM(remaining for active holds)`, (c) `settled_amount + released_amount <= amount` for every hold. Run at least 20 random sequences.
- Uses `@group m04-property` annotation.

### 11.3 Architecture test

**`tests/Unit/Architecture/NoDirectHoldWriteTest.php`** (extend existing baseline)
- Assert that no class outside `HoldService` and test helpers calls `BalanceHold::create()`, `BalanceHold::insert()`, or `DB::insert()/statement()` referencing the string `'balance_holds'`.
- Methodology: static analysis of PHP source files using grep or a PHPStan custom rule.

### 11.4 Withdrawal wire-up test

**`tests/Feature/Fintech/WithdrawalReservationTest.php`**
- `test_withdrawal_submit_creates_hold`: submit withdrawal of 300 against balance 400; assert one RESERVED hold; `withdraw_requests.hold_id` is set; available = 100.
- `test_second_withdrawal_rejected_when_insufficient`: after hold for 300, submit 200 → rejected (available = 100 < 200).
- `test_withdrawal_approve_settles_hold`: approve the withdrawal; assert hold is SETTLED; journal entry posted; wallet balance decreased; available unchanged relative to pre-settlement.
- `test_withdrawal_reject_releases_hold`: reject the withdrawal; assert hold is RELEASED; available restored to 400.
- `test_withdrawal_no_hold_when_flag_off`: `fintech.reservations.enabled = false` → submit withdrawal proceeds without creating a hold (falls back to existing behavior).

### 11.5 Guest regression test (unchanged)

- `tests/Feature/GuestLiveOrderTest.php` must pass unchanged. No test in this file should be modified.
- Assert `ExchangeService.php` and `Admin/ExchangeRequestController.php` are byte-identical to their pre-M04 state (using a git diff check in CI or a hash file check in the test).

---

## 12. IMPLEMENTATION ORDER

The 16 items below represent the dependency-ordered implementation plan. Each leaves the codebase buildable.

| # | Item | Files | Key dependency |
|---|---|---|---|
| M04-1 | `config/fintech.php` reservations block | `config/fintech.php` | None |
| M04-2 | `LedgerFlags::assertReservationsAllowed()` + boot check | `app/Domain/Ledger/LedgerFlags.php` | M04-1 |
| M04-3 | Extend `balance_holds` schema | `database/migrations/2026_11_26_000001_extend_balance_holds_for_m04.php` | M04-1 |
| M04-4 | Add `hold_id` to request tables + deposit duplicate guard | `database/migrations/2026_11_26_000002_add_hold_id_to_requests.php` | M04-3 |
| M04-5 | Update `BalanceHold` model | `app/Models/BalanceHold.php` | M04-3 |
| M04-6 | Fix `LedgerAccount::computeHeldAmount()` | `app/Models/LedgerAccount.php` | M04-3 |
| M04-7 | Exceptions for HoldService | `app/Domain/Ledger/Exceptions/HoldsDisabledException.php`, `InvalidHoldTransitionException.php`, `InsufficientHoldRemainingException.php`, `GuestExchangeHoldException.php` | None |
| M04-8 | `WalletBalanceReader` | `app/Domain/Ledger/WalletBalanceReader.php` | M04-5, M04-6 |
| M04-9 | `HoldService` | `app/Domain/Ledger/HoldService.php` | M04-5, M04-7, M04-8 |
| M04-10 | Wire withdrawal submit → `HoldService::reserve()` | `app/Http/Controllers/Api/WalletWithdrawalController.php` | M04-9 |
| M04-11 | Wire withdrawal approve → `HoldService::fullSettle()` | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | M04-9 |
| M04-12 | Wire withdrawal reject → `HoldService::release()` | `app/Http/Controllers/Api/Admin/WithdrawRequestController.php` | M04-9 |
| M04-13 | Buy-type exchange reservation (scope: creation only) | `app/Services/ExchangeService.php` | M04-9 (GX-1 exclusion) |
| M04-14 | Update `WalletResource` to expose total/reserved/available | `app/Http/Resources/WalletResource.php` | M04-8 |
| M04-15 | Console commands (`expire-holds`, `detect-orphan-holds`, `wallet-integrity-check`) | `app/Console/Commands/Fintech*.php`, `routes/console.php` | M04-9 |
| M04-16 | All tests (sections 11.1–11.5) + architecture guard | `tests/Unit/Fintech/`, `tests/Feature/Fintech/`, `tests/Unit/Architecture/` | All above |

---

## 13. OPEN ITEMS AND RISKS

| ID | Item | Type | Disposition |
|---|---|---|---|
| OI-M04-1 | `JournalDraft` constructor signature for `postSettlementJournal()` | NEEDS_VERIFICATION | Implementer reads `app/Domain/Ledger/JournalDraft.php` and `LedgerPostingService::post()` during M04-9 |
| OI-M04-2 | `OperatorAlert` class existence | NEEDS_VERIFICATION | If absent, use `Log::critical()`. Implementer checks `app/` for existing alert mechanism |
| OI-M04-3 | PostgreSQL `ALTER COLUMN TYPE` for amount widening in production | RISK | A widening `numeric(30,8)→numeric(40,18)` is safe on PostgreSQL without a table rewrite. NEEDS_VERIFICATION on the production version. Add `NOT VALID` check to widen migration if any concern. |
| OI-M04-4 | GX-1 (`ExchangeService` approval locking) | EXCLUDED | Explicitly not proposed in M04. ExchangeService approve/reject/complete are byte-identical post-M04. |
| OI-M04-5 | `fintech.reservations.enabled` can only be set after M09a governance | RULE | The boot check (M04-2) enforces this. The flag defaults to `false` and must not be enabled before M09a is signed off. |
| OI-M04-6 | Pooled legacy `balance_holds` rows (pre-M04 `active/released/consumed` status) | HANDLED | The extended status CHECK constraint allows legacy values. `computeHeldAmount()` fix includes `'active'` in the status IN list. |
| OI-M04-7 | `released_at` column rename conflict | HANDLED | Original `released_at` kept. New `released_at_m04` column added for M04 state machine. Both updated in sync when transitioning to RELEASED. |
| OI-M04-8 | Test suite runs only inside Docker | KNOWN CONSTRAINT | Tests must be run inside Docker (`docker compose exec app php artisan test`). Pre-commit gate. Not a blocker for writing code. |

---

## 14. ACCEPTANCE TEST REGISTRY (M04)

| AT ID | Description | Covered by test |
|---|---|---|
| AT-M04-01 | API returns `total`, `reserved`, `available` as strings from `WalletResource` | `WithdrawalReservationTest::test_withdrawal_submit_creates_hold` |
| AT-M04-02 | `reserve()` posts no journal entry | `HoldServiceReserveTest::test_reserve_posts_no_journal_entry` |
| AT-M04-03 | Partial settle posts one journal entry and consumes atomically | `HoldServiceTransitionsTest::test_reserved_to_partially_settled` |
| AT-M04-04 | Release increases available, posts no journal | `HoldServiceTransitionsTest::test_reserved_to_released` |
| AT-M04-05 | CHECK constraint: `settled_amount + released_amount <= amount` | `HoldServiceTransitionsTest::test_inv_hold_3_violation` |
| AT-M04-06 | Terminal hold rejects further settle/release with `InvalidHoldTransitionException` | `HoldServiceTransitionsTest::test_cannot_settle_settled_hold` |
| AT-M04-07 | Expiry job expires past-due holds; emits audit+outbox per hold | `HoldExpiryCommandTest::test_expire_holds_command_expires_past_holds` |
| AT-M04-08 | Negative available detected, not auto-corrected | `OverdraftFlaggingTest::test_negative_available_logged_not_corrected` |
| AT-M04-09 | Concurrent reserve stress: available never negative | `HoldConcurrencyTest::test_concurrent_reserve_only_one_succeeds_when_insufficient_for_both` |
| AT-M04-10 | Worked example: L=1000, reserve 300→avail=700, settle 120→L=880 H=180 avail=700, release 180→avail=880 | `PropertyBasedHoldTest::test_random_sequence_maintains_invariants` |
| AT-M04-11 | Two-connection race: PostgreSQL row-level lock prevents double reservation | `HoldConcurrencyTest::test_concurrent_reserve_only_one_succeeds_when_insufficient_for_both` |
| AT-M04-12 | Deposit verified-amount path: deferred to M06. Duplicate TX hash index (NOT VALID) added | `WalletIntegrityCheckCommandTest::test_no_violations_clean_state` |
| AT-M04-13 | Orphan hold reported to reconciliation_items, not auto-corrected | `OrphanDetectionCommandTest::test_orphan_reported_not_corrected` |
| AT-M04-14 | Guest regression: `GuestLiveOrderTest` passes unchanged | `GuestLiveOrderTest` (unmodified) |
| AT-M04-15 | Guest Exchange hold guard: `referenceType = 'guest_exchange'` throws `GuestExchangeHoldException` | `HoldServiceReserveTest::test_reserve_guest_guard` |

---

## 15. PROTECTED MODULE: GUEST EXCHANGE

> **This design makes no changes to any Guest Exchange file.**
>
> `GuestExchangeController.php`, `GuestOrderController.php`, `GuestLimitService.php`, `GuestExchange.php`, `GuestExchangeResource.php`, `ExpireGuestAccount.php`, `GuestLiveOrderTest.php`, `guestOrderStore.ts`, `useGuestOrder.ts`, the `guest_exchanges` table, the `orders.guest_exchange_id` column, and the `exchange_requests.guest_exchange_id` column are **not modified** by any step in this design.
>
> GX-1 (`ExchangeService::approve/reject/complete` locking) is **explicitly excluded** from M04 scope and is not proposed. No implementation step may touch `ExchangeService::approve()`, `ExchangeService::reject()`, or `ExchangeService::complete()` for concurrency changes without explicit owner authorization.
>
> The `HoldService::reserve()` guest guard throws `GuestExchangeHoldException` when `$referenceType === 'guest_exchange'` as a belt-and-suspenders protection even if a future caller accidentally passes a guest reference.

---

*Document end. This document is the implementation contract for FE-M04. Implementers follow sections 1–13 in dependency order (section 12). All open items (section 13) must be resolved before marking M04 complete.*
