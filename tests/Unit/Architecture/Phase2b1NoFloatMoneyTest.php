<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Phase 2B-1: static scan. Money is a BCMath decimal string. The files that move, settle, repair or
 * report hold money must contain no float cast, float function or float literal in code (comments are
 * ignored).
 */
#[Group('phase2b1')]
class Phase2b1NoFloatMoneyTest extends TestCase
{
    private const FILES = [
        'app/Services/Fintech/RepairWithdrawalHold.php',
        'app/Services/Fintech/HoldService.php',
        'app/Services/Fintech/HoldStore.php',
        'app/Support/Fintech/PhaseTwoRollbackGuard.php',
        'app/Console/Commands/Fintech/WithdrawalHoldsRepairCommand.php',
        'app/Console/Commands/Fintech/MigrationRollbackPreflightCommand.php',
        'app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php',
        'app/Http/Controllers/Admin/WalletHoldRepairController.php',
        'app/Exceptions/Fintech/HoldRepairException.php',
        'database/migrations/2027_06_02_000002_extend_approval_requests_operation_type_hold_repair.php',
        'database/migrations/2027_06_02_000003_extend_reconciliation_cases_case_type_hold_repair.php',
    ];

    /** @return array<string,array{0:string}> */
    public static function files(): array
    {
        return array_combine(self::FILES, array_map(fn ($f) => [$f], self::FILES));
    }

    /** @return list<string> offending snippets */
    public static function floatUses(string $source): array
    {
        $bad = [];
        $tokens = token_get_all($source);
        foreach ($tokens as $i => $t) {
            if (! is_array($t)) {
                continue;
            }
            [$id, $text] = $t;
            if (in_array($id, [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($id === T_DOUBLE_CAST) {
                $bad[] = $text;
            } elseif ($id === T_DNUMBER) {
                $bad[] = 'float literal '.$text;
            } elseif ($id === T_STRING && in_array(strtolower($text), ['floatval', 'doubleval', 'round', 'floor', 'ceil', 'number_format', 'fdiv', 'intdiv'], true)) {
                $next = $tokens[$i + 1] ?? null;
                if ($next === '(') {
                    $bad[] = $text.'()';
                }
            }
        }

        return $bad;
    }

    #[DataProvider('files')]
    public function test_no_float_money_in_phase2b1_files(string $file): void
    {
        $path = dirname(__DIR__, 3).'/'.$file;
        $this->assertFileExists($path);
        $this->assertSame([], self::floatUses((string) file_get_contents($path)), "{$file} must use BCMath strings only");
    }

    public function test_scanner_flags_float_use_and_ignores_comments(): void
    {
        $this->assertSame(['(float)'], self::floatUses('<?php $a = (float) $x;'));
        $this->assertSame(['float literal 1.5', 'round()'], self::floatUses('<?php $a = 1.5; $b = round($a);'));
        $this->assertSame(['floatval()'], self::floatUses('<?php return floatval("1");'));
        $this->assertSame([], self::floatUses('<?php // (float) 1.5 round(1) '."\n".'/* floatval(2.5) */ $a = bcadd("1", "2", 8);'));
    }
}
