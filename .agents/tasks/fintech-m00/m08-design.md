# FE-M08 Financial Reconciliation Engine — Implementation Design

**Status:** DESIGN DOCUMENT. Read-only. No application code, migration, test, or config was changed to produce this document.
**Branch:** `fintechEngineeringIntegration`
**Prerequisites:** FE-M02 (ledger), FE-M04 (holds), FE-M06 (provider evidence), FE-M07 (outbox). All baseline gates PASS per `m08-baseline.md`.
**Shadow flag:** `config('fintech.reconciliation.enabled', false)` — every entry point checks this first.
**Invariants enforced:** INV-REC-1 (no auto-correction), INV-GUEST-1 (guest records read-only only).

---

## 1. Database Schema

### 1.1 New table: `reconciliation_runs` — EXTEND existing

The table already exists (`2026_08_31_160000_create_reconciliation_tables.php`). M08 widens the `scope` column and adds metadata columns via a new migration.

**Migration: `2026_xx_xx_000001_extend_reconciliation_runs_for_m08.php`**

```sql
-- PostgreSQL-compatible extension pattern (same as 2026_09_29_000007)

-- 1. Add new columns (additive; existing rows stay valid because all are nullable/defaulted)
ALTER TABLE reconciliation_runs
    ADD COLUMN IF NOT EXISTS period_from        TIMESTAMPTZ     DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS period_to          TIMESTAMPTZ     DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS type               VARCHAR(64)     NOT NULL DEFAULT 'daily',
    ADD COLUMN IF NOT EXISTS initiated_by_type  VARCHAR(40)     NOT NULL DEFAULT 'system',
    ADD COLUMN IF NOT EXISTS initiated_by_id    BIGINT          DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS is_dry_run         BOOLEAN         NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS error_message      TEXT            DEFAULT NULL;

-- 2. Extend scope CHECK constraint to include all M08 scopes
-- (same DROP + ADD pattern used by 2026_09_29_000007)
ALTER TABLE reconciliation_runs DROP CONSTRAINT IF EXISTS reconciliation_runs_scope_check;
ALTER TABLE reconciliation_runs
    ADD CONSTRAINT reconciliation_runs_scope_check
    CHECK (scope IN (
        -- Legacy 5 scopes
        'wallet_balance', 'ledger_invariant', 'order_ledger',
        'provider_exposure', 'webhook_events',
        -- M12 swap-specific 4
        'payout_missing', 'provider_status_mismatch',
        'deposit_mismatch', 'settlement_pending_too_long',
        -- M08 new scopes (11)
        'wallet_vs_ledger',          -- wallet balance vs double-entry ledger
        'holds_verifier',            -- wallet_holds vs wallet reserved amount (INV-HOLD-2)
        'trial_balance',             -- debit == credit per asset per accounting period
        'duplicate_postings',        -- duplicate journal_entries or ledger_postings
        'duplicate_provider_executions', -- duplicate provider_executions per order+provider
        'duplicate_tx_hashes',       -- duplicate blockchain_deposits tx_hash
        'journal_business_parity',   -- journal without matching business record and reverse
        'outbox_business_parity',    -- outbox_events vs business events (M07 parity)
        'unprocessed_webhooks',      -- extends existing webhook_events scope
        'stuck_orders',              -- extends existing provider_exposure scope
        'rounding_residuals',        -- rounding residuals in ledger_postings
        'external_statement'         -- external statement line matching (M12/M13 future)
    ));

-- 3. Index for dashboard and admin queries
CREATE INDEX IF NOT EXISTS rec_runs_type_status_idx
    ON reconciliation_runs (type, status, started_at DESC);
CREATE INDEX IF NOT EXISTS rec_runs_initiated_idx
    ON reconciliation_runs (initiated_by_type, initiated_by_id);
```

**down():** Restore the previous CHECK constraint (identical to `2026_09_29_000007` pattern). Drop the new columns with `DROP COLUMN IF EXISTS`. Refuse if any M08-scope rows exist (raise RuntimeException, restore from backup).

---

### 1.2 New table: `reconciliation_snapshots`

Stores a point-in-time immutable snapshot of a single account or balance at run time. Used as evidence for each `ReconciliationCase` or `ReconciliationItem`. Not modified after insert.

**Migration: `2026_xx_xx_000002_create_reconciliation_snapshots_table.php`**

```sql
CREATE TABLE reconciliation_snapshots (
    id              BIGSERIAL PRIMARY KEY,
    uuid            UUID          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    run_id          BIGINT        NOT NULL REFERENCES reconciliation_runs(id) ON DELETE RESTRICT,
    source          VARCHAR(64)   NOT NULL,
        -- e.g. 'ledger', 'wallet', 'blockchain_deposit', 'blockchain_payout',
        --      'provider_responses', 'webhook_events', 'wallet_holds', 'outbox_events'
    source_ref      VARCHAR(191)  NOT NULL,   -- the primary key or reference in the source table
    asset_code      VARCHAR(30)   NOT NULL,   -- currency.code
    direction       CHAR(2)       NOT NULL,   -- 'DR' or 'CR'
    amount          NUMERIC(40,8) NOT NULL,   -- BCMath-safe decimal; never float
    balance_before  NUMERIC(40,8),            -- nullable for event sources
    balance_after   NUMERIC(40,8),            -- nullable for event sources
    status          VARCHAR(40)   NOT NULL DEFAULT 'raw',
        -- 'raw' | 'matched' | 'unmatched' | 'disputed'
    snapshotted_at  TIMESTAMPTZ   NOT NULL DEFAULT NOW(),
    metadata        JSONB,
        -- evidence fields: journal_entry_id, ledger_account_id, tx_hash, block_height, etc.
        -- NO PII: no email, name, phone, address, password, two_factor_secret, raw_body of webhooks
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT NOW()
);

-- NO updated_at — append-only after insert; no UPDATE trigger needed because
-- the application layer never calls update() on this model

-- Indexes
CREATE INDEX rec_snap_run_source_idx
    ON reconciliation_snapshots (run_id, source, source_ref);
CREATE INDEX rec_snap_asset_direction_idx
    ON reconciliation_snapshots (asset_code, direction, snapshotted_at DESC);
CREATE INDEX rec_snap_status_idx
    ON reconciliation_snapshots (status)
    WHERE status IN ('unmatched', 'disputed');
```

**Columns:**
| Column | Type | Notes |
|---|---|---|
| `id` | `bigserial` | PK |
| `uuid` | `uuid` | External reference |
| `run_id` | `bigint FK(reconciliation_runs)` | RESTRICT delete |
| `source` | `varchar(64)` | Source enum string |
| `source_ref` | `varchar(191)` | PK/reference in source table |
| `asset_code` | `varchar(30)` | From `currencies.code` |
| `direction` | `char(2)` | `'DR'` or `'CR'` |
| `amount` | `numeric(40,8)` | BCMath decimal string |
| `balance_before` | `numeric(40,8)` | Nullable for event-only sources |
| `balance_after` | `numeric(40,8)` | Nullable for event-only sources |
| `status` | `varchar(40)` | `raw`, `matched`, `unmatched`, `disputed` |
| `snapshotted_at` | `timestamptz` | When the value was read |
| `metadata` | `jsonb` | Evidence; NO PII constraint enforced by policy |
| `created_at` | `timestamptz` | Insert time |

**down():** `Schema::dropIfExists('reconciliation_snapshots')`. Refuse if any matched or disputed rows exist.

---

### 1.3 New table: `reconciliation_cases` — EXTEND existing + columns

The table already exists (`2026_09_29_000005`). M08 adds SLA, ownership, and adjustment-link columns, and new `case_type` values.

**Migration: `2026_xx_xx_000003_extend_reconciliation_cases_for_m08.php`**

```sql
-- Add new columns (additive)
ALTER TABLE reconciliation_cases
    ADD COLUMN IF NOT EXISTS owner_id              BIGINT      REFERENCES users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS sla_due_at            TIMESTAMPTZ DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS adjustment_request_id BIGINT      DEFAULT NULL,
        -- FK to approval_requests.id once M09b adds that table; left nullable/unlinked for now
    ADD COLUMN IF NOT EXISTS reconciliation_run_id BIGINT      REFERENCES reconciliation_runs(id) ON DELETE RESTRICT,
    ADD COLUMN IF NOT EXISTS reconciliation_item_id BIGINT     REFERENCES reconciliation_items(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS source_a              VARCHAR(64)  DEFAULT NULL,  -- left-side source
    ADD COLUMN IF NOT EXISTS source_b              VARCHAR(64)  DEFAULT NULL,  -- right-side source
    ADD COLUMN IF NOT EXISTS amount_a              NUMERIC(40,8) DEFAULT NULL, -- left side amount
    ADD COLUMN IF NOT EXISTS amount_b              NUMERIC(40,8) DEFAULT NULL, -- right side amount
    ADD COLUMN IF NOT EXISTS difference_amount     NUMERIC(40,8) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS asset_code            VARCHAR(30)  DEFAULT NULL;

-- Extend case_type CHECK constraint to include M08 types
ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS reconciliation_cases_case_type_check;
-- (Existing case_type column is an enum; on PG, we replace the CHECK)
ALTER TABLE reconciliation_cases
    ADD CONSTRAINT reconciliation_cases_case_type_check
    CHECK (case_type IN (
        -- Existing M12 types
        'payout_missing', 'payout_amount_mismatch', 'payout_address_mismatch',
        'payout_network_mismatch', 'provider_status_mismatch', 'deposit_mismatch',
        'duplicate_deposit', 'settlement_pending_too_long', 'provider_api_error',
        'provider_hold', 'unknown_provider_state', 'refund_required',
        -- M08 new types
        'wallet_ledger_drift',          -- wallet.balance != ledger customer account
        'hold_reserved_mismatch',       -- wallet_holds sum != wallet reserved amount
        'trial_balance_break',          -- debit != credit per asset
        'duplicate_posting',            -- duplicate journal entries or postings
        'duplicate_provider_execution', -- two executions for same order+provider
        'duplicate_tx_hash',            -- same tx_hash on two blockchain_deposits
        'missing_journal',              -- completed order/request with no journal entry
        'orphan_journal',               -- journal entry with no matching business record
        'outbox_parity_break',          -- outbox event emitted without a business record
        'rounding_residual',            -- non-zero rounding residual account
        'external_statement_break',     -- external statement line cannot be matched
        'agio_finding'                  -- finding from AGIO investigation (M11; INV-AGIO-1)
    ));

-- Indexes for new columns
CREATE INDEX IF NOT EXISTS rec_cases_owner_sla_idx
    ON reconciliation_cases (owner_id, sla_due_at)
    WHERE status NOT IN ('resolved', 'auto_resolved');
CREATE INDEX IF NOT EXISTS rec_cases_run_idx
    ON reconciliation_cases (reconciliation_run_id);
CREATE INDEX IF NOT EXISTS rec_cases_adjustment_idx
    ON reconciliation_cases (adjustment_request_id)
    WHERE adjustment_request_id IS NOT NULL;
```

**down():** Restore previous `case_type` CHECK constraint. `DROP COLUMN IF EXISTS` for each added column. Refuse if any M08-type cases exist.

---

### 1.4 New table: `reconciliation_runs` — M08 items extension

**Extend `reconciliation_items` via new migration:**

**Migration: `2026_xx_xx_000004_extend_reconciliation_items_for_m08.php`**

```sql
ALTER TABLE reconciliation_items
    ADD COLUMN IF NOT EXISTS scope               VARCHAR(64)   DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS severity            VARCHAR(10)   NOT NULL DEFAULT 'medium',
    ADD COLUMN IF NOT EXISTS sla_due_at          TIMESTAMPTZ   DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS adjustment_request_id BIGINT      DEFAULT NULL,
    -- Numeric parallel columns (keeps existing string columns for backward compat; Q5 from baseline)
    ADD COLUMN IF NOT EXISTS expected_value_decimal NUMERIC(40,8) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS actual_value_decimal   NUMERIC(40,8) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS difference_decimal     NUMERIC(40,8) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS asset_code             VARCHAR(30)   DEFAULT NULL;

ALTER TABLE reconciliation_items
    ADD CONSTRAINT ri_severity_values
    CHECK (severity IN ('low', 'medium', 'high', 'critical')) NOT VALID;

CREATE INDEX IF NOT EXISTS ri_scope_severity_idx
    ON reconciliation_items (scope, severity)
    WHERE status NOT IN ('matched', 'resolved');
CREATE INDEX IF NOT EXISTS ri_sla_idx
    ON reconciliation_items (sla_due_at)
    WHERE sla_due_at IS NOT NULL AND status NOT IN ('matched', 'resolved');
```

**down():** `DROP COLUMN IF EXISTS` for each added column. Drop the CHECK constraint. Refuse if any rows have non-null `severity` other than `medium`.

---

### 1.5 New table: `external_statements`

Immutable import of an external provider/bank/MFS statement file.

**Migration: `2026_xx_xx_000005_create_external_statements_table.php`**

```sql
CREATE TABLE external_statements (
    id              BIGSERIAL PRIMARY KEY,
    uuid            UUID          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    source          VARCHAR(64)   NOT NULL,
        -- 'bank', 'mfs_bkash', 'mfs_nagad', 'provider_changell y', 'provider_changenow',
        --  'provider_simpleswap', 'provider_fixedfloat', 'tatum'
    asset_code      VARCHAR(30)   NOT NULL,
    period_from     TIMESTAMPTZ   NOT NULL,
    period_to       TIMESTAMPTZ   NOT NULL,
    file_name       VARCHAR(255)  NOT NULL,
    file_hash       CHAR(64)      NOT NULL UNIQUE,  -- SHA-256 hex; tamper-detection (AT-M08-07)
    file_size_bytes BIGINT        NOT NULL,
    line_count      INTEGER       NOT NULL DEFAULT 0,
    status          VARCHAR(20)   NOT NULL DEFAULT 'imported',
        -- 'imported' | 'processing' | 'processed' | 'failed'
    imported_by     BIGINT        REFERENCES users(id) ON DELETE SET NULL,
    imported_at     TIMESTAMPTZ   NOT NULL DEFAULT NOW(),
    processed_at    TIMESTAMPTZ,
    error_message   TEXT,
    metadata        JSONB,
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ   NOT NULL DEFAULT NOW()
);

CREATE INDEX es_source_period_idx
    ON external_statements (source, period_from, period_to);
CREATE INDEX es_status_idx
    ON external_statements (status)
    WHERE status NOT IN ('processed');
CREATE UNIQUE INDEX es_file_hash_uq
    ON external_statements (file_hash);  -- redundant with column UNIQUE but explicit
```

**Columns:**
| Column | Type | Notes |
|---|---|---|
| `id` | `bigserial` | PK |
| `uuid` | `uuid` | External reference |
| `source` | `varchar(64)` | Source identifier |
| `asset_code` | `varchar(30)` | Statement currency |
| `period_from/to` | `timestamptz` | Statement period |
| `file_name` | `varchar(255)` | Original filename |
| `file_hash` | `char(64)` | SHA-256 hex; unique |
| `file_size_bytes` | `bigint` | |
| `line_count` | `integer` | |
| `status` | `varchar(20)` | `imported`, `processing`, `processed`, `failed` |
| `imported_by` | `bigint FK(users)` | SET NULL on delete |
| `imported_at` | `timestamptz` | |
| `processed_at` | `timestamptz` | Nullable |
| `error_message` | `text` | Nullable |
| `metadata` | `jsonb` | No PII |

**down():** `Schema::dropIfExists('external_statements')`.

---

### 1.6 New table: `external_statement_lines`

Individual line items within an imported statement.

**Migration: `2026_xx_xx_000006_create_external_statement_lines_table.php`**

```sql
CREATE TABLE external_statement_lines (
    id              BIGSERIAL PRIMARY KEY,
    uuid            UUID          NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    statement_id    BIGINT        NOT NULL REFERENCES external_statements(id) ON DELETE RESTRICT,
    line_number     INTEGER       NOT NULL,
    transaction_date TIMESTAMPTZ  NOT NULL,
    value_date      DATE,
    description     TEXT,
    reference       VARCHAR(191),
    amount          NUMERIC(40,8) NOT NULL,  -- positive for credit, negative for debit (BCMath)
    running_balance NUMERIC(40,8),
    asset_code      VARCHAR(30)   NOT NULL,
    direction       CHAR(2)       NOT NULL,  -- 'DR' or 'CR'
    raw_data        JSONB,
    matched_status  VARCHAR(20)   NOT NULL DEFAULT 'unmatched',
        -- 'unmatched' | 'matched' | 'disputed' | 'excluded'
    matched_snapshot_id BIGINT    REFERENCES reconciliation_snapshots(id) ON DELETE SET NULL,
    matched_at      TIMESTAMPTZ,
    created_at      TIMESTAMPTZ   NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ   NOT NULL DEFAULT NOW()
);

ALTER TABLE external_statement_lines
    ADD CONSTRAINT esl_direction_values CHECK (direction IN ('DR', 'CR')) NOT VALID;
ALTER TABLE external_statement_lines
    ADD CONSTRAINT esl_matched_status_values
    CHECK (matched_status IN ('unmatched', 'matched', 'disputed', 'excluded')) NOT VALID;

CREATE UNIQUE INDEX esl_statement_line_uq
    ON external_statement_lines (statement_id, line_number);
CREATE INDEX esl_reference_idx
    ON external_statement_lines (reference);
CREATE INDEX esl_matched_status_idx
    ON external_statement_lines (matched_status)
    WHERE matched_status IN ('unmatched', 'disputed');
CREATE INDEX esl_transaction_date_idx
    ON external_statement_lines (transaction_date);
```

**down():** `Schema::dropIfExists('external_statement_lines')`. Requires `external_statements` to also be rolled back.

---

### 1.7 New table: `reconciliation_rules`

Per-asset, per-scope matching tolerances and SLA configuration.

**Migration: `2026_xx_xx_000007_create_reconciliation_rules_table.php`**

```sql
CREATE TABLE reconciliation_rules (
    id               BIGSERIAL PRIMARY KEY,
    scope            VARCHAR(64)   NOT NULL,
    asset_code       VARCHAR(30)   DEFAULT NULL,  -- NULL = applies to all assets for this scope
    amount_tolerance_pct  NUMERIC(8,4)  NOT NULL DEFAULT '0.0000',
        -- max allowed % discrepancy before flagging (0 = exact match required)
    time_window_minutes   INTEGER  NOT NULL DEFAULT 0,
        -- for fuzzy time matching (0 = exact timestamp required)
    sla_hours        INTEGER       NOT NULL DEFAULT 24,  -- hours before case is 'critical'
    enabled          BOOLEAN       NOT NULL DEFAULT TRUE,
    notes            TEXT,
    created_at       TIMESTAMPTZ   NOT NULL DEFAULT NOW(),
    updated_at       TIMESTAMPTZ   NOT NULL DEFAULT NOW()
);

ALTER TABLE reconciliation_rules
    ADD CONSTRAINT rr_tolerance_range CHECK (amount_tolerance_pct >= 0 AND amount_tolerance_pct < 5) NOT VALID;
ALTER TABLE reconciliation_rules
    ADD CONSTRAINT rr_time_window_non_negative CHECK (time_window_minutes >= 0) NOT VALID;
ALTER TABLE reconciliation_rules
    ADD CONSTRAINT rr_sla_positive CHECK (sla_hours > 0) NOT VALID;

CREATE UNIQUE INDEX rr_scope_asset_uq
    ON reconciliation_rules (scope, COALESCE(asset_code, ''));
CREATE INDEX rr_scope_idx
    ON reconciliation_rules (scope, enabled);
```

**down():** `Schema::dropIfExists('reconciliation_rules')`.

---

## 2. ReconciliationRecord (Normalized DTO)

**File:** `app/Domain/Reconciliation/ReconciliationRecord.php`

```php
namespace App\Domain\Reconciliation;

use App\Domain\Reconciliation\Enums\Direction;

final class ReconciliationRecord
{
    public function __construct(
        public readonly string    $source,       // 'ledger' | 'wallet' | 'blockchain_deposit' | ...
        public readonly string    $sourceRef,    // PK or unique reference in the source table
        public readonly string    $amount,       // BCMath decimal string; NEVER float
        public readonly string    $assetCode,    // currencies.code
        public readonly Direction $direction,    // Direction::DR or Direction::CR
        public readonly string    $status,       // source-specific status string
        public readonly \DateTimeInterface $timestamp,  // event time (created_at or booked_at etc.)
        public readonly array     $metadata = [], // evidence array; NO PII
    ) {}

    // Named constructor helpers
    public static function fromLedgerPosting(array $row): self { ... }
    public static function fromWallet(array $row): self        { ... }
    public static function fromBlockchainDeposit(array $row): self { ... }
    // etc.
}
```

**Enums:**
- `app/Domain/Reconciliation/Enums/Direction.php` — `enum Direction: string { case DR = 'DR'; case CR = 'CR'; }`
- `app/Domain/Reconciliation/Enums/ReconciliationScope.php` — string-backed enum listing all scope constants

**Constraints:**
- `amount` is a string; passes `bccomp()` and `bcadd()` correctly at scale 8.
- `metadata` must not include any user PII fields (`email`, `name`, `phone`, `address`, `password`, `two_factor_secret`, `raw_body` of webhook payloads).
- `sourceRef` is the textual identifier from the source, e.g. `"ledger_posting:{id}"`, `"blockchain_deposit:{id}"`.

---

## 3. ReconciliationSourceInterface

**File:** `app/Domain/Reconciliation/Contracts/ReconciliationSourceInterface.php`

```php
namespace App\Domain\Reconciliation\Contracts;

use App\Domain\Reconciliation\DateRange;
use App\Domain\Reconciliation\ReconciliationRecord;

interface ReconciliationSourceInterface
{
    /**
     * Fetch reconciliation records for a time range.
     *
     * @param  DateRange  $range
     * @param  array      $filters  Optional: ['asset_code' => ..., 'currency_id' => ...]
     * @return ReconciliationRecord[]
     */
    public function fetch(DateRange $range, array $filters = []): array;

    public function sourceName(): string;
}
```

**DateRange DTO:** `app/Domain/Reconciliation/DateRange.php`

```php
final class DateRange
{
    public function __construct(
        public readonly \Carbon\Carbon $from,
        public readonly \Carbon\Carbon $to,
    ) {}
}
```

---

### 3.1 Real Source Implementations

All live in `app/Domain/Reconciliation/Sources/`.

#### LedgerSource

**Purpose:** Provides all `ledger_postings` in the date range, keyed by `journal_entries.booked_at`.

**DB query:**
```sql
SELECT lp.id, lp.debit, lp.credit, lp.currency_id, lp.journal_entry_id,
       lp.dim_user_id, je.booked_at, je.entry_kind, je.reference_type, je.reference_id,
       c.code AS asset_code
FROM ledger_postings lp
JOIN journal_entries je ON je.id = lp.journal_entry_id
JOIN currencies c ON c.id = lp.currency_id
WHERE je.booked_at >= :from AND je.booked_at < :to
  AND je.engine = 'v2'
ORDER BY je.booked_at ASC, lp.id ASC
```
Chunk size: 500. Direction: `debit > 0` → `DR`, `credit > 0` → `CR`. Metadata: `{journal_entry_id, entry_kind, reference_type, reference_id, line_no}`.

#### WalletBalanceSource

**Purpose:** Returns one record per wallet representing its current balance and the sum of wallet_transactions.

**DB query:**
```sql
SELECT w.id, w.balance, w.user_id, w.currency_id,
       COALESCE(SUM(wt.amount), '0') AS tx_sum,
       c.code AS asset_code
FROM wallets w
JOIN currencies c ON c.id = w.currency_id
LEFT JOIN wallet_transactions wt ON wt.wallet_id = w.id
    AND wt.created_at >= :from AND wt.created_at < :to
WHERE w.user_id IS NOT NULL  -- guest wallets excluded: no custodial balance
GROUP BY w.id, w.balance, w.user_id, w.currency_id, c.code
```
No PII: `user_id` is stored in metadata only as a numeric id, not email/name. Direction: always `CR` (represents a balance liability).

#### BlockchainDepositSource

**Purpose:** Returns confirmed blockchain deposits in the date range.

**DB query:**
```sql
SELECT bd.id, bd.tx_hash, bd.network_identifier, bd.amount, bd.status,
       bd.order_id, bd.confirmed_at, bd.raw_amount_units, bd.asset_decimals,
       c.code AS asset_code
FROM blockchain_deposits bd
JOIN orders o ON o.id = bd.order_id
JOIN currencies c ON c.id = o.sell_currency_id
WHERE bd.confirmed_at >= :from AND bd.confirmed_at < :to
  AND bd.status = 'confirmed'
ORDER BY bd.confirmed_at ASC
```
Direction: `CR` (funds received). Metadata: `{tx_hash, network_identifier, block_height, evidence_source}`.

#### BlockchainPayoutSource

**Purpose:** Returns blockchain payouts (completed) in the date range.

**DB query:**
```sql
SELECT bp.id, bp.tx_hash, bp.network_identifier, bp.amount, bp.status,
       bp.order_id, bp.confirmed_at,
       c.code AS asset_code
FROM blockchain_payouts bp
JOIN orders o ON o.id = bp.order_id
JOIN currencies c ON c.id = o.buy_currency_id
WHERE bp.confirmed_at >= :from AND bp.confirmed_at < :to
  AND bp.status = 'confirmed'
ORDER BY bp.confirmed_at ASC
```
Direction: `DR` (funds sent). Metadata: `{tx_hash, network_identifier, block_height}`.

#### ProviderApiLogSource

**Purpose:** Returns provider HTTP responses from `provider_responses` (the M06 "provider_api_logs" equivalent; see D1 in baseline).

**DB query:**
```sql
SELECT pr.id, pr.uuid, pr.provider_id, pr.order_id, pr.provider_execution_id,
       pr.direction, pr.operation, pr.http_status, pr.is_error,
       pr.recorded_at
FROM provider_responses pr
WHERE pr.recorded_at >= :from AND pr.recorded_at < :to
ORDER BY pr.recorded_at ASC
```
No monetary amounts directly — this source is used for parity checks (e.g. "execution exists but no response recorded"). `amount` is set to `'0'` for parity-only records. Direction: `CR` for inbound (deposit), `DR` for outbound (payout), fallback `CR`.

#### WebhookEventSource

**Purpose:** Returns webhook events in the date range, used for parity checks.

**DB query:**
```sql
SELECT we.id, we.provider_id, we.event_type, we.status,
       we.created_at, we.processed_at
FROM webhook_events we
WHERE we.created_at >= :from AND we.created_at < :to
ORDER BY we.created_at ASC
```
`amount` set to `'0'`. Direction: `CR`. Metadata: `{event_type, status, provider_id}`. No `payload` or `raw_body` in metadata (PII constraint).

---

### 3.2 Stub Source Implementations

These exist as named classes with a `fetch()` returning `[]` and a `TODO` comment explaining what data source they will read when the upstream milestone delivers it. Each stub MUST implement `ReconciliationSourceInterface`.

| Stub class | Future data source | Blocked by |
|---|---|---|
| `TatumSource` | Tatum API chain queries for confirmed txns | Q8 / M06 on-chain verification |
| `LiquidityProviderSource` | Provider-reported balances via adapter | Q3 / M12 provider balance API |
| `LocalPaymentSource` | BDT/MFS payment records | M13 MFS adapter |
| `BankSettlementSource` | Bank statement line imports | M12 treasury |
| `ProviderFeeSource` | Provider fee lines from `provider_responses` | M12 treasury |
| `NetworkFeeSource` | Network fees from `blockchain_payouts.network_fee` | M12 treasury |

---

## 4. ReconciliationMatcher Service

**File:** `app/Domain/Reconciliation/ReconciliationMatcher.php`

The matcher takes two arrays of `ReconciliationRecord[]` (left side = internal, right side = external or secondary internal) and returns `MatchResult[]`.

### 4.1 MatchResult DTO

```php
final class MatchResult
{
    public function __construct(
        public readonly string  $matchType,       // 'exact' | 'provider_reference' | 'blockchain_hash' | 'amount_time_window' | 'unmatched'
        public readonly float   $confidenceScore, // 0.0–1.0; always a PHP float for the score only (not money)
        public readonly array   $evidence,        // array of source_ref strings from both sides
        public readonly ?string $leftRef,         // source_ref of left-side record
        public readonly ?string $rightRef,        // source_ref of right-side record (null if unmatched)
        public readonly ?string $discrepancyNote, // human-readable note when score < 1.0
    ) {}
}
```

**Rule: confidence < 1.0 → result MUST NOT be auto-posted; it creates a ReconciliationCase for human review. This is enforced in `ReconciliationService::_processMatchResults()`.**

### 4.2 Four Matching Strategies

Strategies are applied in priority order: ExactMatcher first, then ProviderReferenceMatcher, then BlockchainHashMatcher, then AmountTimeWindowMatcher. The first strategy that returns `confidence = 1.0` wins and the records are removed from the unmatched pool. Records not matched by any strategy become `MatchResult` with `matchType = 'unmatched'` and `confidence = 0.0`.

#### ExactMatcher
- Match key: `(source_ref, amount, asset_code)` after `bccomp($a, $b, 8) === 0`
- Confidence: `1.0` when all three agree exactly
- Use case: internal-vs-internal ledger cross-check (debit == credit per asset)

#### ProviderReferenceMatcher
- Match key: `provider_reference` field extracted from `metadata['provider_execution_id']` or `metadata['reference']`
- Confidence: `1.0` when provider_reference matches exactly and amounts agree; `0.8` when reference matches but amounts differ within tolerance
- Use case: matching `provider_responses` rows to `blockchain_deposits`/`orders`

#### BlockchainHashMatcher
- Match key: `metadata['tx_hash']` (hex string, case-insensitive compare)
- Confidence: `1.0` when tx_hash matches and amounts agree (within `numeric(40,8)` scale); `0.9` when hash matches but amount differs (possible fee deduction)
- Use case: matching `blockchain_deposits` to `blockchain_payouts` and `external_statement_lines`

#### AmountTimeWindowMatcher
- Match key: fuzzy match where:
  - Amount within `X%` of each other (configurable via `reconciliation_rules.amount_tolerance_pct`; default `0.0001%` to allow for decimal normalisation rounding only)
  - Timestamp within `Y` minutes (configurable via `reconciliation_rules.time_window_minutes`; default `0` = disabled; set by rule per scope/asset)
- Confidence: `max(0.5, 1.0 - (pct_diff * 10) - (minute_diff * 0.001))`; capped at `0.99` (never 1.0 for fuzzy matches — always requires human review)
- Use case: bank statement matching, MFS settlement matching

#### One-to-Many / Many-to-One (settlement batch grouping)
- When a single external statement line matches a sum of multiple internal records, the matcher groups them: `SUM(internal amounts)` compared to external using `bccomp`.
- Confidence: `1.0` only when exact. Result `matchType = 'batch_exact'`.
- Used for: bank batch settlement where one bank credit covers multiple user deposits.

---

## 5. ReconciliationService API

**File:** `app/Services/ReconciliationService.php` (extend existing; do not create a parallel class)

### 5.1 New public methods

```php
/**
 * Run a named reconciliation type over a period.
 * Checks config('fintech.reconciliation.enabled') first.
 * Creates a reconciliation_run row, runs all relevant scopes for the type,
 * commits snapshots and cases as they go (not in one giant transaction).
 * Marks run completed or failed.
 *
 * @param  string          $type         e.g. 'daily_full', 'hourly_critical', 'wallet_vs_ledger'
 * @param  Carbon          $periodFrom
 * @param  Carbon          $periodTo
 * @param  int|string      $initiatedBy  user_id (int) or 'system' (string)
 * @param  array           $options      ['dry_run' => bool, 'asset_codes' => string[], 'wallet_ids' => int[]]
 * @return ReconciliationRun
 */
public function run(
    string $type,
    Carbon $periodFrom,
    Carbon $periodTo,
    int|string $initiatedBy,
    array $options = []
): ReconciliationRun;

/**
 * Dry run: compute discrepancies and return a summary array; no DB writes
 * except the reconciliation_run row (marked is_dry_run = true).
 * Checks config('fintech.reconciliation.enabled') first.
 *
 * @return array{
 *   run_uuid: string,
 *   total_checked: int,
 *   total_matched: int,
 *   total_breaks: int,
 *   breaks_by_scope: array<string, int>,
 *   critical_breaks: array
 * }
 */
public function runDry(
    string $type,
    Carbon $periodFrom,
    Carbon $periodTo
): array;

/**
 * Extend the existing reconcileWalletBalances to also compare wallet.balance
 * against the double-entry ledger customer account (gap 8.1 primary item).
 *
 * @param  int[]  $walletIds  empty = all wallets
 * @return array{checked: int, matched: int, breaks: int, cases_opened: int}
 */
public function reconcileWalletBalances(array $walletIds = []): array;
```

### 5.2 Transaction Strategy

The service does NOT wrap the entire run in one database transaction. Strategy by step:

| Step | Transaction scope |
|---|---|
| Create `reconciliation_run` row | Small single-row transaction |
| Fetch source records (read-only) | No transaction; use a read connection |
| Write each `reconciliation_snapshot` batch | Per-chunk small transaction (500 rows) |
| Write each `reconciliation_item` or `ReconciliationCase` | Per-item small transaction (prevents one failure aborting the whole run) |
| Emit outbox events | In the same small transaction as the run-completed update |
| Update `reconciliation_run` status at end | Single-row transaction |

**Rationale:** A run over millions of rows with a single transaction would hold locks, consume WAL space, and risk timeout. Per-item commits mean a partial run is queryable and retryable. The `ReconciliationRun.status = 'running'` is the idempotency guard; a rerun must check for existing open items before creating duplicates (AT-M08-02).

### 5.3 INV-REC-1 Compliance

The existing `reconcileWalletBalances` and all new scope methods MUST NOT call:
- `Wallet::update()` or any equivalent wallet balance write
- `DB::table('wallets')->update(...)` 
- `LedgerService::postJournal()` or any posting method
- Any `balance_holds` mutation

The static test (AT-M08-06) uses a grep assertion: `grep -rn 'wallets.*update\|postJournal\|balance_holds.*update' app/Domain/Reconciliation/ app/Services/ReconciliationService.php` must return 0 matches.

---

## 6. Admin API Contract

All endpoints require the `can:reconcile` permission, which is a stub returning `true` until M09a adds real permission enforcement. Every endpoint checks `config('fintech.reconciliation.enabled')` first and returns `503` if disabled.

### 6.1 `GET /api/admin/reconciliation/runs`

**Request params:** `?scope=wallet_vs_ledger&status=completed&from=2026-12-01&to=2026-12-31&per_page=25`

**Response:**
```json
{
  "data": [
    {
      "uuid": "9d4e1f2a-...",
      "type": "daily_full",
      "scope": "wallet_vs_ledger",
      "status": "completed",
      "period_from": "2026-12-01T00:00:00Z",
      "period_to": "2026-12-02T00:00:00Z",
      "total_checked": 1842,
      "total_matched": 1840,
      "total_breaks": 2,
      "is_dry_run": false,
      "started_at": "2026-12-01T01:00:12Z",
      "completed_at": "2026-12-01T01:03:44Z"
    }
  ],
  "meta": { "current_page": 1, "total": 14 }
}
```

### 6.2 `GET /api/admin/reconciliation/runs/{uuid}`

**Response:** Single run object with `breaks_by_scope` summary and links to items.

```json
{
  "uuid": "9d4e1f2a-...",
  "type": "daily_full",
  "scope": "wallet_vs_ledger",
  "status": "completed",
  "period_from": "2026-12-01T00:00:00Z",
  "period_to": "2026-12-02T00:00:00Z",
  "total_checked": 1842,
  "total_matched": 1840,
  "total_breaks": 2,
  "is_dry_run": false,
  "items_url": "/api/admin/reconciliation/runs/9d4e1f2a-.../items",
  "started_at": "2026-12-01T01:00:12Z",
  "completed_at": "2026-12-01T01:03:44Z"
}
```

### 6.3 `GET /api/admin/reconciliation/runs/{uuid}/items`

**Request params:** `?status=investigation&severity=critical&per_page=50`

**Response:**
```json
{
  "data": [
    {
      "id": 1234,
      "scope": "wallet_vs_ledger",
      "reference_type": "wallet",
      "reference_id": 42,
      "break_type": "wallet_drift",
      "severity": "high",
      "status": "investigation",
      "expected_value": "1000.00000000",
      "actual_value": "999.99000000",
      "difference": "-0.01000000",
      "asset_code": "USDT-TRC20",
      "sla_due_at": "2026-12-02T01:03:44Z",
      "description": "Wallet 42: balance=999.99 ledger=1000.00 diff=-0.01"
    }
  ],
  "meta": { "current_page": 1, "total": 2 }
}
```

### 6.4 `GET /api/admin/reconciliation/cases`

**Request params:** `?status=open&severity=critical&case_type=wallet_ledger_drift&per_page=25`

**Response:**
```json
{
  "data": [
    {
      "uuid": "7c3b1a...",
      "case_type": "wallet_ledger_drift",
      "severity": "high",
      "status": "open",
      "asset_code": "USDT-TRC20",
      "amount_a": "1000.00000000",
      "amount_b": "999.99000000",
      "difference_amount": "-0.01000000",
      "owner_id": null,
      "sla_due_at": "2026-12-02T01:03:44Z",
      "created_at": "2026-12-01T01:03:44Z"
    }
  ],
  "meta": { "current_page": 1, "total": 1 }
}
```

### 6.5 `POST /api/admin/reconciliation/runs` (trigger a run)

**Request body:**
```json
{
  "type": "daily_full",
  "period_from": "2026-12-01T00:00:00Z",
  "period_to": "2026-12-02T00:00:00Z",
  "dry_run": false
}
```

**Response:** `202 Accepted`
```json
{
  "run_uuid": "9d4e1f2a-...",
  "status": "running",
  "message": "Reconciliation run enqueued."
}
```

The endpoint dispatches a `RunReconciliation` queued job. It does NOT run synchronously.

### 6.6 `POST /api/admin/reconciliation/statements` (import an external statement)

**Request body:** `multipart/form-data` with fields `source`, `asset_code`, `period_from`, `period_to`, and `file` (CSV/XLSX/JSON).

**Response:** `201 Created`
```json
{
  "uuid": "5a1b2c...",
  "source": "bank",
  "asset_code": "BDT",
  "file_name": "bank_statement_2026_12.csv",
  "file_hash": "e3b0c44298...",
  "line_count": 142,
  "status": "imported"
}
```

**Validation:** File is hashed (SHA-256) before storage. If a file with the same hash already exists, return `409 Conflict` (AT-M08-07). No file content is returned. `file_name` stored only, not PII. File stored to a non-public disk outside the web root.

**Auth:** `can:reconcile`.

---

## 7. Artisan Commands

### 7.1 `fintech:reconcile`

**File:** `app/Console/Commands/FintechReconcile.php`

```
php artisan fintech:reconcile {type} {--from=} {--to=} {--dry-run}
```

- `{type}`: required; e.g. `daily_full`, `hourly_critical`, `wallet_vs_ledger`
- `--from=`: optional ISO datetime; default = yesterday midnight
- `--to=`: optional ISO datetime; default = today midnight
- `--dry-run`: if set, calls `runDry()` instead of `run()`

**Expected output format:**
```
Reconciliation run started [type=daily_full from=2026-12-01 to=2026-12-02 dry=false]
  scope wallet_vs_ledger     checked=1842 matched=1840 breaks=2
  scope holds_verifier       checked=312  matched=312  breaks=0
  scope trial_balance        checked=8    matched=8    breaks=0
  scope duplicate_postings   checked=4821 matched=4821 breaks=0
  ...
Run completed [uuid=9d4e1f2a...] total_breaks=2 elapsed=3.4s
  2 break(s) written to reconciliation_items
  1 case(s) opened
```

On `--dry-run`:
```
[DRY RUN] No DB writes (except the run row). Results not persisted.
  ...
```

Exits `0` on clean, `1` if `total_breaks > 0`, `2` if the run itself failed.

Checks `config('fintech.reconciliation.enabled')` and exits with error if disabled:
```
Reconciliation is disabled. Set FINTECH_RECONCILIATION_ENABLED=true to enable.
```

### 7.2 `fintech:reconciliation-status`

**File:** `app/Console/Commands/FintechReconciliationStatus.php`

```
php artisan fintech:reconciliation-status
```

**Expected output:**
```
Reconciliation Status
=====================
Feature flag:        DISABLED (FINTECH_RECONCILIATION_ENABLED=false)
Last full run:       2026-12-01 01:03:44 UTC  [completed, 2 breaks]
Last hourly run:     2026-12-01 09:00:12 UTC  [completed, 0 breaks]
Open cases:          3  (1 critical, 1 high, 1 medium)
Overdue SLAs:        1  (case uuid=7c3b1a...)
Dead-man status:     OK (last run was 2h 14m ago; threshold=25h)

[SHADOW MODE: flag is OFF. These are simulated results only.]
```

Exits `0` always (status command).

---

## 8. Outbox Integration

Both events are emitted via the existing `outbox_events` table (M07 schema). They are written in the same transaction as the `reconciliation_run` completion update or case creation. The outbox relay (H9/M07) delivers them to RabbitMQ as usual.

### 8.1 `reconciliation.run.completed`

Emitted when: `ReconciliationRun.status` transitions to `completed` or `failed`.

**Payload:**
```json
{
  "event_type": "reconciliation.run.completed",
  "schema_version": "1.0",
  "aggregate_type": "reconciliation_run",
  "aggregate_id": "{run_uuid}",
  "payload": {
    "run_id": "9d4e1f2a-...",
    "type": "daily_full",
    "status": "completed",
    "total_checked": 1842,
    "total_matched": 1840,
    "total_breaks": 2,
    "is_dry_run": false,
    "period_from": "2026-12-01T00:00:00Z",
    "period_to": "2026-12-02T00:00:00Z",
    "completed_at": "2026-12-01T01:03:44Z"
  }
}
```

No PII. `total_breaks` is a count, not amounts.

### 8.2 `reconciliation.case.critical`

Emitted when: a `ReconciliationCase` is created with `severity = 'critical'` **or** when an existing case's `sla_due_at` passes (swept by the daily dead-man command).

**Payload:**
```json
{
  "event_type": "reconciliation.case.critical",
  "schema_version": "1.0",
  "aggregate_type": "reconciliation_case",
  "aggregate_id": "{case_uuid}",
  "payload": {
    "case_id": "7c3b1a...",
    "case_type": "wallet_ledger_drift",
    "severity": "critical",
    "asset_code": "USDT-TRC20",
    "difference_amount": "-0.01000000",
    "sla_due_at": "2026-12-02T01:03:44Z",
    "created_at": "2026-12-01T01:03:44Z"
  }
}
```

No PII. `difference_amount` is a decimal string.

**Implementation note:** Use `OutboxEventFactory` or the M07 fluent builder. Write the outbox row in the same transaction as the case row or the run-completed row.

---

## 9. Feature Flag

**Config key:** `config/fintech.php` → `reconciliation.enabled`

Add the following block to `config/fintech.php`:

```php
// Financial reconciliation engine (FE-M08). Shadow-only.
// Set FINTECH_RECONCILIATION_ENABLED=true to enable.
// Every entry point (ReconciliationService, Artisan commands, Admin API routes,
// scheduled jobs) checks this flag before doing any work.
// ReconciliationService::run() and runDry() throw ReconciliationDisabledException
// when this is false. Admin API routes return 503. Commands exit with an error.
'reconciliation' => [
    'enabled' => (bool) env('FINTECH_RECONCILIATION_ENABLED', false),

    // Dead-man switch: how many hours before we alert if no full run has completed.
    'dead_man_threshold_hours' => (int) env('FINTECH_RECONCILIATION_DEAD_MAN_HOURS', 25),

    // SLA hours by severity level (used when no reconciliation_rules row exists for the scope/asset)
    'default_sla_hours' => [
        'critical' => 4,
        'high'     => 12,
        'medium'   => 24,
        'low'      => 72,
    ],

    // Matching tolerances (applied when no reconciliation_rules row overrides them)
    'default_amount_tolerance_pct'  => '0.0000',
    'default_time_window_minutes'   => 0,
],
```

**All check points:**
1. `ReconciliationService::run()` / `runDry()` — throw `ReconciliationDisabledException` immediately
2. `FintechReconcile::handle()` — check and exit with message
3. `FintechReconciliationStatus::handle()` — show `[DISABLED]` but continue (status command)
4. Admin routes in `routes/api.php` — middleware closure or controller constructor check
5. Scheduled jobs `RunReconciliation`, `ReconcileWalletBalances` (extend existing) — check at top of `handle()`

---

## 10. Test Plan

All tests live in `tests/Feature/Reconciliation/` (new directory) and `tests/Unit/Reconciliation/`.

### AT-M08-01 — Seeded discrepancy detected exactly once

**Test class:** `Tests\Feature\Reconciliation\DiscrepancyDetectionTest`
**Method:** `test_wallet_ledger_drift_is_detected_and_creates_one_item`

**Setup:**
1. Create a `Wallet` with `balance = '100.00000000'`
2. Create a `LedgerAccount` for the same user+currency with posted credit of `'99.99000000'` (using `LedgerPostingService` or factory)
3. Call `ReconciliationService::run('wallet_vs_ledger', $from, $to, 'system')`

**Assertion:**
- `ReconciliationItem::where('reference_type', 'wallet')->where('reference_id', $wallet->id)->count()` === 1
- `difference_decimal` === `-0.01000000`
- Run status = `completed`, `total_breaks` = 1

---

### AT-M08-02 — Reruns are idempotent

**Test class:** `Tests\Feature\Reconciliation\IdempotencyTest`
**Method:** `test_rerun_does_not_double_open_a_break`

**Setup:** Same wallet drift as AT-M08-01. Run twice with the same period.

**Assertion:** `ReconciliationItem::where('reference_id', $wallet->id)->count()` === 1 after the second run. The second run finds the existing open item and skips creation (checks for existing `investigation` status items with same reference before inserting).

---

### AT-M08-03 — Tolerance edge cases per asset

**Test class:** `Tests\Unit\Reconciliation\ToleranceTest`
**Method:** `test_amount_within_tolerance_does_not_create_a_break`
**Method:** `test_amount_outside_tolerance_creates_a_break`

**Setup:** Insert a `ReconciliationRule` with `amount_tolerance_pct = '0.01'` for scope `external_statement`. Build two `ReconciliationRecord` objects with amounts differing by exactly 0.01%.

**Assertion:** `AmountTimeWindowMatcher::match()` returns `confidence = 0.99` (fuzzy match, requires human review) for within-tolerance. Returns `matchType = 'unmatched'` for outside tolerance.

---

### AT-M08-04 — Resolving a case never changes a balance

**Test class:** `Tests\Feature\Reconciliation\CaseResolutionTest`
**Method:** `test_case_resolution_does_not_alter_wallet_balance`

**Setup:** Create an open `ReconciliationCase` of type `wallet_ledger_drift`. Record initial `wallet.balance`.

**Assertion:** Call the resolution flow (mark case `resolved` with notes). `Wallet::find($id)->balance` equals the initial value. No `wallet_transactions` row was created. No `journal_entries` row of type `adjustment` was created without an `approver_id`.

---

### AT-M08-05 — Missed run fires the dead-man alert

**Test class:** `Tests\Feature\Reconciliation\DeadManTest`
**Method:** `test_no_completed_run_in_threshold_triggers_alert`

**Setup:** No `ReconciliationRun` with `status = completed` exists in the last 25 hours. Run `FintechReconciliationStatus` artisan command.

**Assertion:** `OperatorAlert::once(...)` was called (or the command output contains `OVERDUE`). The alert payload does not contain PII.

---

### AT-M08-06 — Static test: INV-REC-1

**Test class:** `Tests\Unit\Reconciliation\InvRec1StaticTest`
**Method:** `test_no_balance_write_in_reconciliation_service`

**Setup:** None.

**Assertion:** Use PHP tokenizer or `exec('grep ...')` on `app/Domain/Reconciliation/` and `app/Services/ReconciliationService.php`. Assert zero matches for `wallets.*->update`, `balance_holds.*->update`, `postJournal`, `LedgerService::post`, `DB::table('wallets')->update`. This is a CI-friendly static check.

---

### AT-M08-07 — Statement import rejects a modified file by hash

**Test class:** `Tests\Feature\Reconciliation\StatementImportTest`
**Method:** `test_modified_file_import_is_rejected_as_duplicate`
**Method:** `test_same_file_import_twice_is_rejected_409`

**Setup:** Import a small CSV statement. Then attempt to import with one byte changed (new hash). Then attempt to import the original again.

**Assertion:** First import returns `201`. Same-hash re-import returns `409`. Modified file is a new hash, so returns `201` (different file treated as new). After import, `ExternalStatement::where('file_hash', $hash)->exists()` is true.

---

### AT-M08-08 — Wallet-vs-ledger scope detects seeded drift

**Test class:** `Tests\Feature\Reconciliation\WalletVsLedgerTest`
**Method:** `test_seeded_drift_between_wallet_and_ledger_is_detected`

**Setup:** Create a `Wallet` with `balance = '500.00000000'`. Create a `LedgerAccount` with posted credit sum of `'500.00000000'`. Run `wallet_vs_ledger` scope: assert `total_breaks = 0`. Then directly update `wallets.balance = '501.00000000'` via `DB::table` (simulating a past bug). Run the scope again.

**Assertion:** `total_breaks = 1`. `ReconciliationItem` has `break_type = 'wallet_drift'`, `difference_decimal = '1.00000000'`, `severity = 'high'`.

---

### AT-M08-09 — Feature flag blocks all entry points when disabled

**Test class:** `Tests\Feature\Reconciliation\FeatureFlagTest`
**Method:** `test_run_throws_when_flag_is_disabled`
**Method:** `test_admin_api_returns_503_when_flag_is_disabled`

**Setup:** Ensure `config('fintech.reconciliation.enabled') === false`.

**Assertion:** `ReconciliationService::run(...)` throws `ReconciliationDisabledException`. `GET /api/admin/reconciliation/runs` returns `503`. Artisan command exits with error message.

---

### AT-M08-10 — No PII in snapshots or case metadata

**Test class:** `Tests\Unit\Reconciliation\NoPiiTest`
**Method:** `test_snapshot_metadata_contains_no_pii_fields`

**Setup:** Create a `ReconciliationSnapshot` from a seeded wallet (user has email, name, etc.).

**Assertion:** `$snapshot->metadata` does not contain keys `email`, `name`, `phone`, `address`, `password`, `two_factor_secret`, `raw_body`.

---

### AT-M08-11 — Outbox events emitted on run completion

**Test class:** `Tests\Feature\Reconciliation\OutboxIntegrationTest`
**Method:** `test_outbox_event_emitted_on_run_completed`
**Method:** `test_outbox_event_emitted_on_critical_case_created`

**Setup:** Run `ReconciliationService::run(...)` with a seeded break. Check `outbox_events` table.

**Assertion:** One `outbox_events` row with `event_type = 'reconciliation.run.completed'` exists. If a critical case was opened, one with `event_type = 'reconciliation.case.critical'` also exists. Payloads have no PII.

---

### AT-M08-12 — Dry run does not write items or cases

**Test class:** `Tests\Feature\Reconciliation\DryRunTest`
**Method:** `test_dry_run_writes_no_items_or_cases`

**Setup:** Seed wallet drift. Call `runDry(...)`.

**Assertion:** `ReconciliationItem::count()` = 0. `ReconciliationCase::count()` = 0. One `ReconciliationRun` row with `is_dry_run = true` and `status = completed` exists. Summary array contains `total_breaks > 0`.

---

### AT-M08-13 — Guest regression

**Test class:** `Tests\Feature\GuestLiveOrderTest` (existing — must stay green)
**Method:** All 19 existing tests.

**Setup:** Run the full existing guest order test suite after M08 changes.

**Assertion:** All 19 tests pass. No guest file touched. Guest `orders.user_id IS NULL` records appear in reconciliation snapshots (read-only), never in write paths.

---

## 11. File Map

### New files to create

| Path | Purpose |
|---|---|
| `app/Domain/Reconciliation/ReconciliationRecord.php` | Normalized DTO |
| `app/Domain/Reconciliation/DateRange.php` | Immutable date range DTO |
| `app/Domain/Reconciliation/Contracts/ReconciliationSourceInterface.php` | Source interface |
| `app/Domain/Reconciliation/Enums/Direction.php` | DR/CR enum |
| `app/Domain/Reconciliation/Enums/ReconciliationScope.php` | Scope constants enum |
| `app/Domain/Reconciliation/Sources/LedgerSource.php` | Ledger postings source |
| `app/Domain/Reconciliation/Sources/WalletBalanceSource.php` | Wallet balance source |
| `app/Domain/Reconciliation/Sources/BlockchainDepositSource.php` | Blockchain deposit source |
| `app/Domain/Reconciliation/Sources/BlockchainPayoutSource.php` | Blockchain payout source |
| `app/Domain/Reconciliation/Sources/ProviderApiLogSource.php` | Provider responses source |
| `app/Domain/Reconciliation/Sources/WebhookEventSource.php` | Webhook events source |
| `app/Domain/Reconciliation/Sources/TatumSource.php` | Stub |
| `app/Domain/Reconciliation/Sources/LiquidityProviderSource.php` | Stub |
| `app/Domain/Reconciliation/Sources/LocalPaymentSource.php` | Stub |
| `app/Domain/Reconciliation/Sources/BankSettlementSource.php` | Stub |
| `app/Domain/Reconciliation/Sources/ProviderFeeSource.php` | Stub |
| `app/Domain/Reconciliation/Sources/NetworkFeeSource.php` | Stub |
| `app/Domain/Reconciliation/MatchResult.php` | Match result DTO |
| `app/Domain/Reconciliation/ReconciliationMatcher.php` | Matcher service with 4 strategies |
| `app/Domain/Reconciliation/Matchers/ExactMatcher.php` | Exact match strategy |
| `app/Domain/Reconciliation/Matchers/ProviderReferenceMatcher.php` | Provider reference strategy |
| `app/Domain/Reconciliation/Matchers/BlockchainHashMatcher.php` | Blockchain hash strategy |
| `app/Domain/Reconciliation/Matchers/AmountTimeWindowMatcher.php` | Fuzzy match strategy |
| `app/Domain/Reconciliation/Exceptions/ReconciliationDisabledException.php` | Feature flag exception |
| `app/Console/Commands/FintechReconcile.php` | Artisan reconcile command |
| `app/Console/Commands/FintechReconciliationStatus.php` | Artisan status command |
| `app/Jobs/RunReconciliation.php` | Queued job dispatched by Admin API and scheduler |
| `app/Http/Controllers/Api/Admin/ReconciliationController.php` | Admin API controller (6 endpoints) |
| `app/Http/Requests/Admin/TriggerReconciliationRequest.php` | FormRequest for POST run |
| `app/Http/Requests/Admin/ImportStatementRequest.php` | FormRequest for POST statement |
| `app/Models/ExternalStatement.php` | Eloquent model |
| `app/Models/ExternalStatementLine.php` | Eloquent model |
| `app/Models/ReconciliationSnapshot.php` | Eloquent model |
| `app/Models/ReconciliationRule.php` | Eloquent model |
| `database/migrations/2026_xx_xx_000001_extend_reconciliation_runs_for_m08.php` | Extend runs table |
| `database/migrations/2026_xx_xx_000002_create_reconciliation_snapshots_table.php` | Snapshots table |
| `database/migrations/2026_xx_xx_000003_extend_reconciliation_cases_for_m08.php` | Extend cases table |
| `database/migrations/2026_xx_xx_000004_extend_reconciliation_items_for_m08.php` | Extend items table |
| `database/migrations/2026_xx_xx_000005_create_external_statements_table.php` | External statements |
| `database/migrations/2026_xx_xx_000006_create_external_statement_lines_table.php` | Statement lines |
| `database/migrations/2026_xx_xx_000007_create_reconciliation_rules_table.php` | Rules/tolerances |
| `tests/Feature/Reconciliation/DiscrepancyDetectionTest.php` | AT-M08-01 |
| `tests/Feature/Reconciliation/IdempotencyTest.php` | AT-M08-02 |
| `tests/Unit/Reconciliation/ToleranceTest.php` | AT-M08-03 |
| `tests/Feature/Reconciliation/CaseResolutionTest.php` | AT-M08-04 |
| `tests/Feature/Reconciliation/DeadManTest.php` | AT-M08-05 |
| `tests/Unit/Reconciliation/InvRec1StaticTest.php` | AT-M08-06 |
| `tests/Feature/Reconciliation/StatementImportTest.php` | AT-M08-07 |
| `tests/Feature/Reconciliation/WalletVsLedgerTest.php` | AT-M08-08 |
| `tests/Feature/Reconciliation/FeatureFlagTest.php` | AT-M08-09 |
| `tests/Unit/Reconciliation/NoPiiTest.php` | AT-M08-10 |
| `tests/Feature/Reconciliation/OutboxIntegrationTest.php` | AT-M08-11 |
| `tests/Feature/Reconciliation/DryRunTest.php` | AT-M08-12 |

### Existing files to modify

| Path | Modification scope |
|---|---|
| `app/Services/ReconciliationService.php` | Add `run()`, `runDry()` methods; extend existing `reconcileWalletBalances()` to compare vs ledger (gap 8.1); add feature flag check at top of `runAll()` and `runScope()` |
| `config/fintech.php` | Add `reconciliation` block (Section 9) |
| `routes/api.php` | Add 6 admin reconciliation routes under `can:admin` middleware group; add feature-flag check closure |
| `routes/console.php` | Add scheduler entries for `fintech:reconcile daily_full` (daily) and `fintech:reconcile hourly_critical` (hourly); dead-man check daily |
| `app/Http/Controllers/Api/Admin/ReconciliationController.php` | **New file** (listed above); modify only the routing registration in `routes/api.php` |
| `docs/fintech/milestone-reports/FE-M08-REPORT.md` | Create after implementation run (not part of this design) |

---

## 12. Implementation Sequence

### Phase 1: impl-schema (database and configuration)

Ordered by dependency. All migrations are additive (no column drops, no existing data changed).

| Step | Work | Dependency |
|---|---|---|
| 1 | Add `reconciliation` block to `config/fintech.php` | None |
| 2 | Migration: `extend_reconciliation_runs_for_m08` (widen scope enum, add metadata columns) | Existing `reconciliation_runs` table |
| 3 | Migration: `create_reconciliation_snapshots_table` | Step 2 (`run_id` FK) |
| 4 | Migration: `extend_reconciliation_cases_for_m08` (new columns, new case_types) | Existing `reconciliation_cases` table |
| 5 | Migration: `extend_reconciliation_items_for_m08` (severity, SLA, numeric columns) | Existing `reconciliation_items` table |
| 6 | Migration: `create_external_statements_table` | None |
| 7 | Migration: `create_external_statement_lines_table` | Step 6 (`statement_id` FK) and Step 3 (`matched_snapshot_id` FK) |
| 8 | Migration: `create_reconciliation_rules_table` | None |
| 9 | Eloquent models: `ReconciliationSnapshot`, `ReconciliationRule`, `ExternalStatement`, `ExternalStatementLine` | Steps 2–8 |
| 10 | Verify: run `php artisan migrate --database=testing`; confirm all 7 migrations apply cleanly and their `down()` methods execute without error on the test database | Steps 1–9 |

### Phase 2: impl-service (domain, service, API, commands, tests)

Ordered by dependency. Each step leaves the codebase buildable.

| Step | Work | Dependency |
|---|---|---|
| 11 | DTO layer: `ReconciliationRecord`, `DateRange`, `MatchResult`, `Direction` enum, `ReconciliationScope` enum, `ReconciliationDisabledException` | Phase 1 complete |
| 12 | Source interface and 6 real source implementations (`LedgerSource`, `WalletBalanceSource`, `BlockchainDepositSource`, `BlockchainPayoutSource`, `ProviderApiLogSource`, `WebhookEventSource`) | Step 11 |
| 13 | 6 stub source implementations (`TatumSource`, `LiquidityProviderSource`, `LocalPaymentSource`, `BankSettlementSource`, `ProviderFeeSource`, `NetworkFeeSource`) | Step 11 |
| 14 | 4 matcher classes (`ExactMatcher`, `ProviderReferenceMatcher`, `BlockchainHashMatcher`, `AmountTimeWindowMatcher`) + `ReconciliationMatcher` orchestrator | Step 11 |
| 15 | Extend `ReconciliationService`: add feature flag check; add `run()`, `runDry()`, extend `reconcileWalletBalances()` to include ledger comparison; wire in matcher and snapshot writes | Steps 12–14, Phase 1 |
| 16 | `RunReconciliation` queued job | Step 15 |
| 17 | Artisan commands: `FintechReconcile`, `FintechReconciliationStatus` | Step 15 |
| 18 | Outbox event emission in `run()` completion and critical case creation | Step 15; existing `OutboxEventFactory` or M07 builder |
| 19 | Admin API: `ReconciliationController`, `TriggerReconciliationRequest`, `ImportStatementRequest`, route registrations | Step 15 |
| 20 | Register scheduler entries in `routes/console.php` | Step 16 |
| 21 | Tests: Unit tests first (`ToleranceTest`, `InvRec1StaticTest`, `NoPiiTest`), then Feature tests in dependency order (AT-M08-09 feature flag first, then AT-M08-08 wallet-vs-ledger, then remaining) | Steps 11–20 |
| 22 | Guest regression: run `GuestLiveOrderTest` (19 tests); confirm all pass | Step 21 |
| 23 | Full suite: run `php artisan test`; confirm zero new failures; record counts in `FE-M08-REPORT.md` | Step 22 |

**Ordering dependencies:**
- Step 15 requires Steps 12–14 and Phase 1 (models must exist).
- Step 18 requires M07 outbox schema (already migrated on branch).
- Step 19 requires Step 15 (service must exist before controller calls it).
- Steps 21–23 require all implementation steps.

**Flags that must remain `false` throughout M08:**
- `fintech.reconciliation.enabled` — M08 ships dark; operator turns it on after shadow validation
- All M09a-gated flags (unchanged from M07 baseline)

---

## Appendix: Design Decisions

| # | Decision | Rationale |
|---|---|---|
| D-M08-1 | Extend `ReconciliationService` rather than creating a new class | Roadmap rule §3: "No new framework (D-09). Reuse existing components." The existing service already has `runAll()`, `runScope()`, and 5 scope methods. M08 adds public `run()` and `runDry()` methods and extends `reconcileWalletBalances()`. |
| D-M08-2 | `reconciliation_runs.scope` extended via CHECK constraint drop-and-replace | Same pattern as `2026_09_29_000007`. Switching to unconstrained `varchar` would lose the data integrity guarantee. |
| D-M08-3 | Parallel numeric columns on `reconciliation_items` rather than dropping string columns | Baseline decision Q5: existing code reads the string columns. Adding `expected_value_decimal` etc. alongside avoids breaking existing queries. The service writes both. |
| D-M08-4 | Snapshots committed in per-chunk transactions (not one giant transaction) | A single transaction over millions of rows would hold locks and risk timeout. Per-chunk commits make partial runs queryable. The `run_id` FK and `status = 'running'` guard against incomplete reads. |
| D-M08-5 | Confidence < 1.0 → human review only, never auto-post | INV-REC-1: reconciliation never auto-corrects. The matcher returns a score; the service enforces this rule by refusing to post any adjustment for a fuzzy match. |
| D-M08-6 | `provider_responses` is used as the ProviderApiLog source | Baseline decision D1: "provider_api_logs = provider_responses". M06 created this table as the evidence store. No rename needed. |
| D-M08-7 | External statement file stored to a non-public disk; only hash + metadata in DB | PII/security constraint: raw statement files may contain bank account numbers. Store to `storage/app/reconciliation/statements/` (outside web root), not in the DB column. |
| D-M08-8 | `agio_finding` case_type added to `reconciliation_cases` | INV-AGIO-1: AGIO may propose cases but never modify balances. M11 will use this type. Adding it in M08 avoids a schema migration in M11. |

---

*Design document complete. No application code, migration, or test file was created or modified to produce this document.*
