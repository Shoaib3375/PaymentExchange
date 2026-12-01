<?php

namespace Tests\Unit\Architecture;

use App\Domain\Ledger\ActorRules;
use App\Domain\Ledger\Exceptions\NonAuthoritativeActorException;
use PHPUnit\Framework\TestCase;

/**
 * FE-M02 architectural guard (INV-LEDGER-2): new code must not write ledger tables or financial
 * balances directly. Only LedgerPostingService (app/Domain/Ledger) may write the v2 ledger.
 *
 * The existing live writers are a FROZEN BASELINE (technical debt for FE-M04/FE-M05). The test
 * fails when a file outside the baseline matches a rule, and also when a baseline entry no longer
 * matches (so the list cannot rot). To regenerate the baseline after an owner-approved change run
 *   ARCH_BASELINE_WRITE=1 php artisan test tests/Unit/Architecture
 * and review the diff. Guest Exchange files appear in the baseline only if they already wrote
 * balances before FE-M02; they are never edited by this milestone.
 *
 * Plain PHPUnit: no application boot, no database.
 */
class NoDirectBalanceUpdateTest extends TestCase
{
    private const BASELINE = __DIR__ . '/baseline_balance_writers.txt';

    /** Files that may write ledger tables. */
    private const LEDGER_WRITERS = [
        'app/Services/LedgerService.php',          // legacy engine, frozen
        'app/Models/JournalEntry.php',
        'app/Models/LedgerPosting.php',
        'app/Models/LedgerAccount.php',
        'app/Models/LedgerAuditEvent.php',
        'app/Models/AccountingPeriod.php',
    ];

    /** Files outside app/Domain/Ledger that may reference the posting service (empty in FE-M02). */
    private const POSTING_SERVICE_CALLERS = [];

    private const RULES = [
        'ledger_table_write' => [
            '/\b(LedgerPosting|JournalEntry|LedgerAccount|AccountingPeriod|LedgerAuditEvent)::(create|insert|upsert|updateOrCreate|firstOrCreate|query\(\)->(update|delete|insert|create|upsert))\b/',
            '/DB::table\(\s*[\'"](ledger_postings|journal_entries|ledger_accounts|accounting_periods|ledger_audit_events)[\'"]\s*\)(?:(?!;).)*?->\s*(insert|insertGetId|update|delete|upsert|truncate|insertOrIgnore|increment|decrement)\b/s',
            '/\b(INSERT\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(\s+TABLE)?)\s+(ledger_postings|journal_entries|ledger_accounts|accounting_periods|ledger_audit_events)\b/i',
            '/LedgerAccount::findOrCreateFor\b/',
        ],
        'balance_write' => [
            '/->\s*(increment|decrement)\(\s*[\'"][a-z_]*balance[a-z_]*[\'"]/i',
            '/->\s*update\(\s*\[(?:(?!\]\s*\)).)*[\'"]((?:[a-z]+_)?balance)[\'"]\s*=>/s',
            '/forceFill\(\s*\[(?:(?!\]\s*\)).)*[\'"]((?:[a-z]+_)?balance)[\'"]\s*=>/s',
            '/->\s*((?:[a-z]+_)?balance)\s*=(?!=)/',
            '/DB::table\(\s*[\'"](wallets|provider_accounts)[\'"]\s*\)(?:(?!;).)*?balance/s',
            '/\bUPDATE\s+(wallets|provider_accounts)\b/i',
        ],
    ];

    // ── scanner ──────────────────────────────────────────────────────────────

    /** @return list<string> rule names matched by the (comment-stripped) PHP source */
    public static function scan(string $source): array
    {
        $code = self::stripComments($source);
        $hits = [];
        foreach (self::RULES as $rule => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $code) === 1) {
                    $hits[] = $rule;
                    break;
                }
            }
        }

        return $hits;
    }

    private static function stripComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $out .= $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    /** @return array<string,string> relative path => source, for every PHP file under app/ */
    private static function appFiles(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @return list<string> "path | rule" lines */
    private static function currentViolations(): array
    {
        $lines = [];
        foreach (self::appFiles() as $path => $source) {
            foreach (self::scan($source) as $rule) {
                if ($rule === 'ledger_table_write' && (in_array($path, self::LEDGER_WRITERS, true) || str_starts_with($path, 'app/Domain/Ledger/'))) {
                    continue;
                }
                $lines[] = "{$path} | {$rule}";
            }
        }
        sort($lines);

        return $lines;
    }

    // ── tests ────────────────────────────────────────────────────────────────

    public function test_scanner_flags_known_violations_and_ignores_comments(): void
    {
        $violations = [
            ['<?php DB::table("ledger_postings")->insert([]);', 'ledger_table_write'],
            ['<?php DB::table(\'journal_entries\')' . "\n" . '->where(\'id\', 1)->update([\'status\' => \'x\']);', 'ledger_table_write'],
            ['<?php LedgerPosting::create([]);', 'ledger_table_write'],
            ['<?php DB::statement("DELETE FROM ledger_accounts");', 'ledger_table_write'],
            ['<?php $wallet->increment(\'balance\', 5);', 'balance_write'],
            ['<?php $wallet->update([\'balance\' => 1]);', 'balance_write'],
            ['<?php $wallet->balance = 5;', 'balance_write'],
            ['<?php DB::table(\'wallets\')->where(\'id\', 1)->update([\'x\' => DB::raw(\'balance + 1\')]);', 'balance_write'],
        ];
        foreach ($violations as [$code, $rule]) {
            $this->assertContains($rule, self::scan($code), $code);
        }
        $this->assertSame([], self::scan('<?php // DB::table("ledger_postings")->insert([]); $w->balance = 1;' . "\n" . '/** UPDATE wallets */ if ($a->balance == 1) {}'));
        $this->assertSame([], self::scan('<?php $total = DB::table(\'ledger_postings\')->sum(\'debit\');'));
    }

    public function test_new_code_does_not_write_ledger_tables_or_balances_outside_the_frozen_baseline(): void
    {
        $current = self::currentViolations();
        if (getenv('ARCH_BASELINE_WRITE') === '1') {
            file_put_contents(self::BASELINE, "# Generated by the architecture scan. Frozen legacy writers (technical debt for FE-M04/FE-M05).\n# Do not add lines by hand. Regenerate with ARCH_BASELINE_WRITE=1 after owner approval.\n" . implode("\n", $current) . "\n");
            $this->markTestSkipped('Baseline written.');
        }
        $this->assertFileExists(self::BASELINE, 'Generate the baseline first (ARCH_BASELINE_WRITE=1).');
        $baseline = array_values(array_filter(
            array_map('trim', file(self::BASELINE, FILE_IGNORE_NEW_LINES)),
            static fn (string $l) => $l !== '' && ! str_starts_with($l, '#'),
        ));
        sort($baseline);

        $new = array_diff($current, $baseline);
        $stale = array_diff($baseline, $current);
        $this->assertSame([], array_values($new), "New direct ledger/balance writers found. Use App\\Domain\\Ledger\\LedgerPostingService instead:\n" . implode("\n", $new));
        $this->assertSame([], array_values($stale), "Baseline entries no longer match (remove them consciously):\n" . implode("\n", $stale));
    }

    public function test_only_the_ledger_domain_references_the_posting_service(): void
    {
        $offenders = [];
        foreach (self::appFiles() as $path => $source) {
            if (str_starts_with($path, 'app/Domain/Ledger/') || in_array($path, self::POSTING_SERVICE_CALLERS, true)) {
                continue;
            }
            if (preg_match('/\bLedgerPostingService\b/', self::stripComments($source)) === 1) {
                $offenders[] = $path;
            }
        }
        $this->assertSame([], $offenders, 'No controller, job, webhook or adapter may call the new ledger in FE-M02. A later milestone must add its caller to POSTING_SERVICE_CALLERS consciously (needs M09a and owner approval).');
    }

    public function test_ledger_domain_is_isolated_from_holds_wallet_models_and_guest_exchange(): void
    {
        $offenders = [];
        foreach (self::appFiles() as $path => $source) {
            if (! str_starts_with($path, 'app/Domain/Ledger/')) {
                continue;
            }
            $code = self::stripComments($source);
            if (preg_match('/balance_holds|BalanceHold|Models\\\\Wallet\b|ExchangeService|ExchangeRequest|use App\\\\(?!Domain\\\\Ledger|Domain\\\\Money|Domain\\\\Assets|Models\\\\(Currency|LedgerAccount|LedgerAccountType|LedgerAccountMapping|LedgerAuditEvent|AccountingPeriod|JournalEntry|LedgerPosting|OutboxEvent))[A-Za-z\\\\]*/', $code) === 1) {
                $offenders[] = $path;
            }
            foreach (self::scan($source) as $rule) {
                if ($rule === 'balance_write') {
                    $offenders[] = "{$path} (balance write)";
                }
            }
        }
        $this->assertSame([], $offenders);
    }

    public function test_the_two_commands_are_read_only_and_do_not_use_the_posting_service(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['LedgerTrialBalance', 'LedgerShadowCompare'] as $name) {
            $code = self::stripComments((string) file_get_contents("{$root}/app/Console/Commands/{$name}.php"));
            $this->assertDoesNotMatchRegularExpression('/->\s*(insert|update|delete|upsert|truncate|create|save|increment|decrement)\s*\(/', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/DB::(insert|update|delete)\s*\(/', $code, $name);
            $this->assertDoesNotMatchRegularExpression('/LedgerPostingService|AccountingPeriodService/', $code, $name);
            $this->assertStringNotContainsString('DB::statement(\'INSERT', $code);
        }
    }

    public function test_agio_is_never_an_authoritative_actor(): void
    {
        $this->assertSame([], preg_grep('/agio/i', ActorRules::TYPES));
        foreach (['agio', 'AGIO', 'agio-agent', 'my_agio_bot'] as $actor) {
            try {
                ActorRules::assert($actor, 1, 'actor');
                $this->fail("{$actor} must be rejected");
            } catch (NonAuthoritativeActorException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
