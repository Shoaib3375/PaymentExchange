<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Models\WithdrawRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;

/**
 * Shared Phase 2B-3 fixtures. Flags are only ever set inside a test through config(); nothing is
 * enabled by default. Failure injection is a real database failure: a BEFORE INSERT trigger on
 * financial_audit_entries created inside the test transaction (rolled back with it). No production hook.
 */
trait Phase2b3Fixtures
{
    use WithdrawalHoldFixtures;

    protected function auditOn(): void
    {
        config(['fintech.audit.enabled' => true]);
    }

    /**
     * Every INSERT into financial_audit_entries raises, or only rows whose "entity_type:entity_id" equals
     * $entity. Lives until the end of the test transaction.
     */
    protected function failAuditWrites(?string $entity = null): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION phase2b3_fail_audit() RETURNS trigger AS $$
BEGIN
    IF COALESCE(current_setting('phase2b3.fail_entity', true), '') = '' OR (NEW.entity_type || ':' || NEW.entity_id) = current_setting('phase2b3.fail_entity', true) THEN
        RAISE EXCEPTION 'phase2b3 injected audit failure';
    END IF;
    RETURN NEW;
END $$ LANGUAGE plpgsql;
DROP TRIGGER IF EXISTS phase2b3_fail_audit ON financial_audit_entries;
CREATE TRIGGER phase2b3_fail_audit BEFORE INSERT ON financial_audit_entries FOR EACH ROW EXECUTE FUNCTION phase2b3_fail_audit();
SQL);
        DB::select("SELECT set_config('phase2b3.fail_entity', ?, true)", [$entity ?? '']);
    }

    /**
     * Everything a money path could change. Used to prove "no financial effect" after a refused or
     * failed operation.
     *
     * @return array<string,mixed>
     */
    protected function moneyState(): array
    {
        $json = fn (string $sql) => json_decode((string) json_encode(DB::select($sql)), true);

        return [
            'wallets' => $json('SELECT id, balance, status FROM wallets ORDER BY id'),
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
            'balance_holds' => $json('SELECT id, state, settled_amount FROM balance_holds ORDER BY id'),
            'withdraw_requests' => $json('SELECT id, status FROM withdraw_requests ORDER BY id'),
            'journal_entries' => DB::table('journal_entries')->count(),
            'ledger_postings' => DB::table('ledger_postings')->count(),
            'outbox_events' => DB::table('outbox_events')->count(),
            'approval_requests' => $json('SELECT id, status FROM approval_requests ORDER BY id'),
            'financial_audit_entries' => DB::table('financial_audit_entries')->count(),
            'model_has_roles' => DB::table('model_has_roles')->count(),
            'model_has_permissions' => DB::table('model_has_permissions')->count(),
            'reconciliation_cases' => $json('SELECT id, status FROM reconciliation_cases ORDER BY id'),
            'users' => DB::table('users')->count(),
        ];
    }

    protected function auditRows(string $action): Collection
    {
        return DB::table('financial_audit_entries')->where('action', $action)->orderBy('id')->get();
    }

    /** Exactly one row for $action (optionally for $entityId), with actor, entity, correlation id and no PII. */
    protected function assertOneAuditRow(string $action, ?string $entityId = null, ?int $actorId = null, array $pii = []): object
    {
        $rows = $this->auditRows($action)->when($entityId !== null, fn ($c) => $c->where('entity_id', $entityId))->values();
        $this->assertCount(1, $rows, "exactly one {$action} audit row".($entityId !== null ? " for {$entityId}" : ''));
        $row = $rows->first();
        $this->assertNotSame('', (string) $row->entity_type);
        $this->assertNotSame('', (string) $row->entity_id);
        $this->assertNotNull($row->correlation_id, "{$action}: correlation id");
        if ($actorId !== null) {
            $this->assertSame($actorId, (int) $row->actor_id, "{$action}: actor");
        }
        $payload = (string) $row->before_state.(string) $row->after_state;
        foreach ($pii as $value) {
            $this->assertStringNotContainsString((string) $value, $payload, "{$action}: no PII in the audit payload");
        }

        return $row;
    }

    /** An is_admin user with the plain 'admin' role and NO permission (passes the 'admin' alias only). */
    protected function bareAdmin(): User
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $u = User::factory()->create(['status' => 'active', 'is_admin' => true]);
        $u->assignRole('admin');

        return $u;
    }

    protected function grant(User $user, string ...$permissions): User
    {
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->givePermissionTo($permissions);

        return $user;
    }

    /** An APPROVED LARGE_WITHDRAWAL request bound to $w (maker != checker). */
    protected function largeApproval(WithdrawRequest $w): ApprovalRequest
    {
        $maker = $this->makeAdmin();
        $checker = $this->makeAdmin();

        return ApprovalRequest::create([
            'id' => (string) Str::uuid(), 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'APPROVED',
            'maker_id' => $maker->id, 'checker_id' => $checker->id, 'decided_at' => now(),
            'payload' => ['withdrawal_id' => (int) $w->id, 'user_id' => (int) $w->user_id, 'amount' => (string) $w->amount],
            'requires_step_up' => false, 'expires_at' => now()->addDay(),
        ]);
    }
}
