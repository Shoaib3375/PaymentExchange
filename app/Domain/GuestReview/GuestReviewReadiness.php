<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use App\Services\OrderManualReviewService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Read-only readiness checklist for enabling GUEST_MANUAL_REVIEW_ENABLED. Nothing here enables anything.
 *
 * Statuses: PASS, FAIL (engineering can fix it), NEEDS_OWNER (a staffing, policy or legal decision that is the
 * owner's; no value is invented). Items that rest on an owner attestation read a config/env reference and stay
 * NEEDS_OWNER while it is empty.
 */
final class GuestReviewReadiness
{
    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const NEEDS_OWNER = 'NEEDS_OWNER';

    public const SOP_PATH = 'docs/fintech/GUEST_MANUAL_REVIEW_SOP.md';

    /** @return list<array{key: string, status: string, detail: string}> */
    public function checks(): array
    {
        $items = $this->nonFlagChecks();
        $notReady = collect($items)->contains(fn (array $i) => $i['status'] !== self::PASS);

        $flagOn = OrderManualReviewService::enabled();
        $flag = ! $flagOn
            ? ['key' => 'flag', 'status' => self::PASS, 'detail' => 'GUEST_MANUAL_REVIEW_ENABLED is false (keep it false until every other item is PASS).']
            : ($notReady
                ? ['key' => 'flag', 'status' => self::FAIL, 'detail' => 'GUEST_MANUAL_REVIEW_ENABLED is TRUE while other readiness items are not PASS.']
                : ['key' => 'flag', 'status' => self::PASS, 'detail' => 'GUEST_MANUAL_REVIEW_ENABLED is true and every other item is PASS.']);

        return array_merge([$flag], $items);
    }

    /** @return list<array{key: string, status: string, detail: string}> */
    public function nonFlagChecks(): array
    {
        $out = [];
        $out[] = $this->schema();
        $out[] = $this->rolesExist();
        foreach ((array) config('fintech.guest.manual_review.readiness.min_per_role', []) as $role => $min) {
            $out[] = $this->staffing((string) $role, (int) $min);
        }
        $out[] = file_exists(base_path(self::SOP_PATH))
            ? $this->item('sop', self::PASS, self::SOP_PATH.' is present (presence only; owner approval of its content is a separate decision).')
            : $this->item('sop', self::FAIL, self::SOP_PATH.' is missing.');
        $out[] = $this->sla();
        $out[] = $this->auditChain();
        $out[] = (bool) config('fintech.guest.manual_review.sod.strict', true)
            ? $this->item('sod_strict', self::PASS, 'fintech.guest.manual_review.sod.strict is on.')
            : $this->item('sod_strict', self::FAIL, 'fintech.guest.manual_review.sod.strict is off.');
        $out[] = $this->attestation('notification_channel', 'readiness.notification_channel', 'on-call/notification channel');
        $out[] = $this->attestation('tests_passed', 'readiness.tests_attestation', 'test-suite groups passed (reference to the recorded run)');
        $out[] = $this->attestation('refund_policy', 'readiness.refund_policy_ref', 'refund policy document');
        $out[] = $this->attestation('legal_review', 'readiness.legal_review_ref', 'qualified legal/compliance review of operator procedures');

        return $out;
    }

    public function allPass(): bool
    {
        return collect($this->checks())->every(fn (array $i) => $i['status'] === self::PASS);
    }

    /** @return array{key: string, status: string, detail: string} */
    private function item(string $key, string $status, string $detail): array
    {
        return ['key' => $key, 'status' => $status, 'detail' => $detail];
    }

    private function schema(): array
    {
        $missing = array_values(array_filter(
            ['guest_review_cases', 'guest_review_transitions', 'guest_review_sla_markers', 'guest_review_audit_entries'],
            fn (string $t) => ! Schema::hasTable($t),
        ));

        return $missing === []
            ? $this->item('schema', self::PASS, 'Case, transition, SLA marker and audit tables exist.')
            : $this->item('schema', self::FAIL, 'Missing tables: '.implode(', ', $missing).'. Run the migrations.');
    }

    private function rolesExist(): array
    {
        $needed = array_keys((array) config('fintech.guest.manual_review.readiness.min_per_role', []));
        $missing = array_values(array_filter($needed, fn (string $r) => ! Role::where('name', $r)->where('guard_name', 'web')->exists()));

        return $missing === []
            ? $this->item('roles', self::PASS, 'Roles exist: '.implode(', ', $needed).'.')
            : $this->item('roles', self::FAIL, 'Missing roles: '.implode(', ', $missing).'. Run the roles and permissions seeder.');
    }

    private function staffing(string $role, int $min): array
    {
        $key = "staffing_{$role}";
        if (! Role::where('name', $role)->where('guard_name', 'web')->exists()) {
            return $this->item($key, self::FAIL, "Role {$role} does not exist.");
        }
        $count = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', $role)->where('roles.guard_name', 'web')->distinct()->count('model_has_roles.model_id');

        return $count >= $min
            ? $this->item($key, self::PASS, "{$count} user(s) hold {$role} (minimum {$min}).")
            : $this->item($key, self::NEEDS_OWNER, "{$count} user(s) hold {$role}, minimum is {$min}. Staffing is the owner's decision.");
    }

    private function sla(): array
    {
        $i = (int) config('fintech.guest.manual_review.sla.initial_review_minutes', 0);
        $r = (int) config('fintech.guest.manual_review.sla.resolution_minutes', 0);

        return ($i > 0 && $r >= $i)
            ? $this->item('sla', self::PASS, "Initial review {$i} min, resolution {$r} min (the owner's PROPOSED initial targets; confirm them).")
            : $this->item('sla', self::FAIL, "SLA values are not valid (initial {$i}, resolution {$r}).");
    }

    private function auditChain(): array
    {
        if (! Schema::hasTable('guest_review_audit_entries')) {
            return $this->item('audit_chain', self::FAIL, 'Audit table is missing.');
        }
        $r = (new GuestReviewAuditVerifier)->verify();

        return $r['ok']
            ? $this->item('audit_chain', self::PASS, "Audit chain verifies ({$r['entries']} entries).")
            : $this->item('audit_chain', self::FAIL, 'Audit chain is broken: '.($r['errors'][0] ?? 'unknown'));
    }

    private function attestation(string $key, string $configKey, string $what): array
    {
        $ref = trim((string) config('fintech.guest.manual_review.'.$configKey, ''));

        return $ref !== ''
            ? $this->item($key, self::PASS, "Owner reference recorded for {$what}.")
            : $this->item($key, self::NEEDS_OWNER, "No owner reference recorded for {$what}. Engineering does not supply one.");
    }
}
