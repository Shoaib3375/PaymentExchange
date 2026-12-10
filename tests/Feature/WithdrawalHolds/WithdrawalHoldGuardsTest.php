<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Exceptions\Fintech\GuestExchangeHoldException;
use App\Services\Fintech\HoldService;
use PHPUnit\Framework\Attributes\Group;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Static guards for the Phase 2 change set: no float money, no direct hold writes, no balance_holds,
 * guest isolation, no flag enabled by any shipped default.
 */
#[Group('withdrawal-holds')]
class WithdrawalHoldGuardsTest extends TestCase
{
    /** Files added or changed by Phase 2 that handle money. */
    private const MONEY_FILES = [
        'app/Services/Fintech/WithdrawalHoldCoordinator.php',
        'app/Services/Fintech/ManualHoldReleaseService.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsStatusCommand.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsRollbackCheckCommand.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsExpiryMonitorCommand.php',
        'app/Console/Commands/Fintech/WalletIntegrityCheckCommand.php',
        'app/Console/Commands/Fintech/DetectOrphanHoldsCommand.php',
        'app/Http/Controllers/Admin/WalletHoldReleaseController.php',
        'app/Http/Resources/WalletResource.php',
        'app/Http/Controllers/Api/Admin/WithdrawRequestController.php',
        'database/migrations/2027_06_01_000001_add_funds_reserved_at_to_withdraw_requests.php',
        'database/migrations/2027_06_01_000002_extend_approval_requests_operation_type_manual_hold_release.php',
    ];

    private const NEW_FILES = [
        'app/Services/Fintech/WithdrawalHoldCoordinator.php',
        'app/Services/Fintech/ManualHoldReleaseService.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsStatusCommand.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsRollbackCheckCommand.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsExpiryMonitorCommand.php',
        'app/Http/Controllers/Admin/WalletHoldReleaseController.php',
        'app/Exceptions/Fintech/ManualHoldReleaseException.php',
    ];

    private function src(string $rel): string
    {
        return (string) file_get_contents(base_path($rel));
    }

    public function test_no_float_money_math_in_changed_files(): void
    {
        foreach (self::MONEY_FILES as $rel) {
            $code = preg_replace('#/\*.*?\*/|//[^\n]*|\#[^\n]*#s', '', $this->src($rel));
            $this->assertDoesNotMatchRegularExpression('/\b(floatval|doubleval|round|floor|ceil|number_format)\s*\(|\(\s*(float|double)\s*\)/', (string) $code, "float math in {$rel}");
        }
    }

    public function test_withdrawal_submit_controller_has_no_float_math(): void
    {
        $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $this->src('app/Http/Controllers/Api/WalletWithdrawalController.php'));
        $this->assertDoesNotMatchRegularExpression('/\b(floatval|doubleval|round|floor|ceil|number_format)\s*\(|\(\s*(float|double)\s*\)/', (string) $code);
    }

    public function test_only_hold_service_creates_wallet_hold_rows(): void
    {
        $offenders = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'HoldService.php')) {
                continue;
            }
            if (preg_match('/WalletHold::(create|insert|forceCreate|firstOrCreate|updateOrCreate)\s*\(|table\([\'"]wallet_holds[\'"]\)\s*->\s*(insert|update|delete)/', (string) file_get_contents($file->getPathname()))) {
                $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
            }
        }
        $this->assertSame([], $offenders, 'direct wallet_holds writes outside HoldService');
    }

    public function test_new_code_never_references_balance_holds_or_wallet_hold_writes(): void
    {
        foreach (self::NEW_FILES as $rel) {
            $this->assertStringNotContainsString('balance_holds', $this->src($rel), $rel);
            $this->assertStringNotContainsString('BalanceHold', $this->src($rel), $rel);
            $this->assertDoesNotMatchRegularExpression('/WalletHold::(create|insert|forceCreate)/', $this->src($rel), $rel);
        }
    }

    public function test_guest_code_never_references_holds_or_the_withdrawal_coordinator(): void
    {
        $offenders = [];
        foreach (['app', 'routes'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($dir), RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($it as $file) {
                $path = str_replace('\\', '/', $file->getPathname());
                if ($file->getExtension() !== 'php' || ! preg_match('#guest#i', $path)) {
                    continue;
                }
                // Code only: a docblock that says "no HoldService" is not a reference.
                $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($path));
                if (preg_match('/HoldService|WithdrawalHoldCoordinator|WalletHold\b|ManualHoldRelease/', $code)) {
                    $offenders[] = $path;
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function test_hold_service_still_refuses_guest_exchange_holds(): void
    {
        config(['fintech.wallet.holds_enabled' => true]);
        $this->expectException(GuestExchangeHoldException::class);
        app(HoldService::class)->reserve(1, 1, 1, '1', 'WITHDRAWAL', 'guest_exchange', '1', null, 0);
    }

    public function test_no_shipped_default_enables_any_flag(): void
    {
        $this->assertFalse(config('fintech.wallet.holds_enabled'));
        $this->assertFalse(config('fintech.wallet.withdrawal_holds.enabled'));
        $this->assertFalse((bool) config('fintech.governance.enforce'));
        $this->assertFalse((bool) config('fintech.ledger.authoritative', false));
        foreach (['.env.example', '.env.docker.example'] as $env) {
            if (is_file(base_path($env))) {
                $this->assertDoesNotMatchRegularExpression('/^FINTECH_WALLET_(WITHDRAWAL_)?HOLDS_ENABLED\s*=\s*(true|1)/mi', $this->src($env), $env);
            }
        }
        $this->assertStringContainsString("env('FINTECH_WALLET_WITHDRAWAL_HOLDS_ENABLED', false)", $this->withdrawalHoldsConfigBlock());
    }

    private function withdrawalHoldsConfigBlock(): string
    {
        preg_match("/'withdrawal_holds'\s*=>\s*\[.*?\n        \],/s", $this->src('config/fintech.php'), $m);

        return $m[0] ?? '';
    }
}
