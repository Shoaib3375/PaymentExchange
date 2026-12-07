# D2 closeout: reconciliation_cases status CHECK migration evidence

Migration: `database/migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php` (local Docker DB only, container payment-exchange-app).

## Migration code (up/down)

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 1 hardening, decision 2 — extend reconciliation_cases_status_check.
 *
 * The M08 admin API (PATCH reconciliation-engine/cases/{id}/status) accepts
 * awaiting_provider, awaiting_approval, rejected and escalated, but the CHECK
 * constraint only allowed the legacy statuses, so those requests failed with a
 * database error (HTTP 500).
 *
 * up():   drop + recreate the CHECK allowing the five legacy values AND the four
 *         new lowercase values. Purely additive: no row can violate the wider list.
 * down(): restores the legacy list, but ONLY when no row uses a new value.
 *         Otherwise it aborts; data is never deleted or rewritten.
 *
 * Idempotent in both directions. PostgreSQL only (other drivers have no named
 * CHECK on this table to alter).
 */
return new class extends Migration
{
    private const CONSTRAINT = 'reconciliation_cases_status_check';

    private const LEGACY = ['open', 'investigating', 'action_required', 'resolved', 'auto_resolved'];

    private const ADDED = ['awaiting_provider', 'awaiting_approval', 'rejected', 'escalated'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $this->replaceConstraint(array_merge(self::LEGACY, self::ADDED));
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $inUse = DB::table('reconciliation_cases')->whereIn('status', self::ADDED)->count();

        if ($inUse > 0) {
            throw new \RuntimeException(
                "Cannot restore the previous reconciliation_cases_status_check: {$inUse} row(s) use one of ("
                . implode(', ', self::ADDED) . '). Move those cases to a legacy status first; no data was changed.'
            );
        }

        $this->replaceConstraint(self::LEGACY);
    }

    /** @param list<string> $values */
    private function replaceConstraint(array $values): void
    {
        $list = implode(', ', array_map(fn (string $v) => "'" . $v . "'", $values));

        DB::transaction(function () use ($list) {
            DB::statement('ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS ' . self::CONSTRAINT);
            DB::statement(
                'ALTER TABLE reconciliation_cases ADD CONSTRAINT ' . self::CONSTRAINT
                . " CHECK (status::text IN ({$list})) NOT VALID"
            );
            DB::statement('ALTER TABLE reconciliation_cases VALIDATE CONSTRAINT ' . self::CONSTRAINT);
        });
    }
};

```

## Command outputs

### 1. migrate:status before (tail)

```
  2027_01_21_000001_add_status_expires_at_index_to_approval_requests  [12] Ran  
  2027_01_22_000001_extend_reconciliation_cases_status_check ......... Pending
```

### 2. CHECK definition before

```
CHECK (((status)::text = ANY (ARRAY['open'::text, 'investigating'::text, 'action_required'::text, 'resolved'::text, 'auto_resolved'::text])))
```

### 3. migrate --pretend (printed SQL)

```

   INFO  Running migrations.  

  2027_01_22_000001_extend_reconciliation_cases_status_check .................  
  Γçé ALTER TABLE reconciliation_cases DROP CONSTRAINT IF EXISTS reconciliation_cases_status_check  
  Γçé ALTER TABLE reconciliation_cases ADD CONSTRAINT reconciliation_cases_status_check CHECK (status::text IN ('open', 'investigating', 'action_required', 'resolved', 'auto_resolved', 'awaiting_provider', 'awaiting_approval', 'rejected', 'escalated')) NOT VALID  
  Γçé ALTER TABLE reconciliation_cases VALIDATE CONSTRAINT reconciliation_cases_status_check
```

### 4. migrate (up)

```

   INFO  Running migrations.  

  2027_01_22_000001_extend_reconciliation_cases_status_check .... 90.77ms DONE
```

### 5. CHECK definition after up

```
CHECK (((status)::text = ANY (ARRAY['open'::text, 'investigating'::text, 'action_required'::text, 'resolved'::text, 'auto_resolved'::text, 'awaiting_provider'::text, 'awaiting_approval'::text, 'rejected'::text, 'escalated'::text])))
```

### 6. migrate:status after up (tail)

```
  2027_01_22_000001_extend_reconciliation_cases_status_check ........ [13] Ran
```

### 7. migrate:rollback --step=1 (down; no row uses new statuses)

```

   INFO  Rolling back migrations.  

  2027_01_22_000001_extend_reconciliation_cases_status_check ... 128.39ms DONE
```

### 8. CHECK definition after rollback

```
CHECK (((status)::text = ANY (ARRAY['open'::text, 'investigating'::text, 'action_required'::text, 'resolved'::text, 'auto_resolved'::text])))
```

### 9. Re-apply: migrate

```

   INFO  Running migrations.  

  2027_01_22_000001_extend_reconciliation_cases_status_check .... 90.09ms DONE
```

### 10. CHECK definition after re-apply

```
CHECK (((status)::text = ANY (ARRAY['open'::text, 'investigating'::text, 'action_required'::text, 'resolved'::text, 'auto_resolved'::text, 'awaiting_provider'::text, 'awaiting_approval'::text, 'rejected'::text, 'escalated'::text])))
```

### 11. Insert test row (status=escalated, marker uuid 00000000-0000-4000-8000-0000d2e01d01)

```
1
INSERT 0 1
```

### 12. migrate:rollback --step=1 with that row present (expected: refusal)

```

   INFO  Rolling back migrations.  

  2027_01_22_000001_extend_reconciliation_cases_status_check ... 182.27ms FAIL
{"message":"Cannot restore the previous reconciliation_cases_status_check: 1 row(s) use one of (awaiting_provider, awaiting_approval, rejected, escalated). Move those cases to a legacy status first; no data was changed.","context":{"exception":{"class":"RuntimeException","message":"Cannot restore the previous reconciliation_cases_status_check: 1 row(s) use one of (awaiting_provider, awaiting_approval, rejected, escalated). Move those cases to a legacy status first; no data was changed.","code":0,"file":"/app/database/migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php:48"}},"level":400,"level_name":"ERROR","channel":"local","datetime":"2026-12-05T08:04:59.245884+00:00","extra":{}}

   RuntimeException 

  Cannot restore the previous reconciliation_cases_status_check: 1 row(s) use one of (awaiting_provider, awaiting_approval, rejected, escalated). Move those cases to a legacy status first; no data was changed.

  at database/migrations/2027_01_22_000001_extend_reconciliation_cases_status_check.php:48
     44Γûò 
     45Γûò         $inUse = DB::table('reconciliation_cases')->whereIn('status', self::ADDED)->count();
     46Γûò 
     47Γûò         if ($inUse > 0) {
  Γ₧£  48Γûò             throw new \RuntimeException(
     49Γûò                 "Cannot restore the previous reconciliation_cases_status_check: {$inUse} row(s) use one of ("
     50Γûò                 . implode(', ', self::ADDED) . '). Move those cases to a legacy status first; no data was changed.'
     51Γûò             );
     52Γûò         }

      [2m+26 vendor frames [22m

  27  artisan:16
      Illuminate\Foundation\Application::handleCommand(Object(Symfony\Component\Console\Input\ArgvInput))
```

### 13. CHECK unchanged and migration still Ran

```
CHECK (((status)::text = ANY (ARRAY['open'::text, 'investigating'::text, 'action_required'::text, 'resolved'::text, 'auto_resolved'::text, 'awaiting_provider'::text, 'awaiting_approval'::text, 'rejected'::text, 'escalated'::text])))
  2027_01_22_000001_extend_reconciliation_cases_status_check ........ [13] Ran
```

### 14. Test row intact after refusal

```
1|escalated
```

### 15. Cleanup: delete ONLY the test row inserted in step 11

```
DELETE 1
```

### 16. reconciliation_cases row count after cleanup

```
0
```

### 17. Final migrate:status (tail)

```
  2027_01_22_000001_extend_reconciliation_cases_status_check ........ [13] Ran
```

