<?php

declare(strict_types=1);

namespace App\Support\Fintech;

use App\Exceptions\Fintech\AuditRequiredException;
use Illuminate\Support\Facades\Log;

/**
 * Phase 2B-3 (O6) AUDIT_REQUIRED gate.
 *
 * Violated when fintech.audit.required_for_activation is true AND fintech.audit.enabled is false AND
 * any activation flag is on: fintech.wallet.withdrawal_holds.enabled, fintech.wallet.holds_enabled,
 * fintech.governance.enforce. With all activation flags off (every default today) it is never violated
 * and no caller changes behavior.
 *
 * assertSatisfied() is called BEFORE any write by the hold paths (HoldService, withdrawal submit with
 * holds, manual release, repair) and the governance paths (enforce branches, governed.can middleware,
 * maker-checker service). It reads config only, never the database.
 */
final class AuditActivationGate
{
    private static bool $logged = false;

    public static function violated(): bool
    {
        return self::activeFlags() !== [] && (bool) config('fintech.audit.required_for_activation', true)
            && ! (bool) config('fintech.audit.enabled', false);
    }

    /** @return list<string> activation flags that are currently on */
    public static function activeFlags(): array
    {
        $on = [];
        foreach ([
            'fintech.wallet.withdrawal_holds.enabled',
            'fintech.wallet.holds_enabled',
            'fintech.governance.enforce',
        ] as $key) {
            if ((bool) config($key, false)) {
                $on[] = $key;
            }
        }

        return $on;
    }

    /** @throws AuditRequiredException */
    public static function assertSatisfied(string $path): void
    {
        if (! self::violated()) {
            return;
        }

        if (! self::$logged) {
            self::$logged = true;
            Log::critical('fintech.audit.required_refused path='.$path, [
                'path' => $path,
                'active_flags' => self::activeFlags(),
            ]);
        }

        throw new AuditRequiredException($path);
    }

    /**
     * Sub-check line for the readiness / preflight commands. FAILED makes the command's overall outcome
     * FAILED (exit 1). NOT_APPLICABLE is the "skipped" case of the COMMAND_OUTCOMES convention for this
     * sub-check (no activation flag on, the gate was not evaluated); it is not spelled SKIPPED because that
     * word is reserved for a command's overall outcome. DISABLED: the owner turned the gate off.
     * Neither NOT_APPLICABLE nor DISABLED changes the exit code.
     *
     * @return array{outcome:string, line:string} outcome PASSED | FAILED | NOT_APPLICABLE | DISABLED
     */
    public static function checkLine(): array
    {
        $flags = self::activeFlags();
        if ($flags === []) {
            return ['outcome' => 'NOT_APPLICABLE', 'line' => 'AUDIT_REQUIRED gate: NOT_APPLICABLE (no activation flag on; the gate was not evaluated)'];
        }
        if (self::violated()) {
            return ['outcome' => 'FAILED', 'line' => 'AUDIT_REQUIRED gate: FAILED ('.implode(', ', $flags).' on while fintech.audit.enabled is false)'];
        }
        if ((bool) config('fintech.audit.enabled', false)) {
            return ['outcome' => 'PASSED', 'line' => 'AUDIT_REQUIRED gate: PASSED (fintech.audit.enabled is true)'];
        }

        return ['outcome' => 'DISABLED', 'line' => 'AUDIT_REQUIRED gate: DISABLED (fintech.audit.required_for_activation=false while audit is off; not enforced)'];
    }

    /** Tests only: the critical line is logged once per process. */
    public static function resetLogState(): void
    {
        self::$logged = false;
    }
}
