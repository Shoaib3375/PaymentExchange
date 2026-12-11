<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * O1: HoldService is the only application-level writer of hold lifecycle state.
 *
 * Scans app/ (comments stripped) for any write to balance_holds / WalletHold. The allow-list is explicit
 * and justified. The DB trigger enforces terminal/identity immutability but cannot prove WHO wrote, so
 * this test is the O1 enforcement. The scanner has its own self-test below.
 */
#[Group('phase2b1')]
class HoldSingleWriterTest extends TestCase
{
    /** path suffix => justification */
    private const ALLOW = [
        'app/Services/Fintech/HoldService.php' => 'the single lifecycle writer',
        'app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php' => 'explicit data migration: inserts historical wallet_holds rows verbatim, never transitions state',
        'app/Services/LedgerService.php' => 'legacy ledger-account holds (hold_kind=ledger_account); wallet rows are invisible to it and DB-guarded',
        'app/Models/BalanceHold.php' => 'legacy ledger-account model (global scope hold_kind=ledger_account)',
        'app/Models/WalletHold.php' => 'model definition only (booted() hooks set defaults on creating)',
    ];

    private const WRITE_PATTERNS = [
        'query builder write' => '/(?:DB::table|HoldStore::wallet)\(\s*[\'"]?balance_holds[\'"]?[^;]*->\s*(insert|insertGetId|insertOrIgnore|update|updateOrInsert|upsert|delete|truncate|increment|decrement)\s*\(/is',
        'query builder write via store' => '/HoldStore::wallet\([^;]*->\s*(insert|insertGetId|update|upsert|delete|truncate|increment|decrement)\s*\(/is',
        'raw sql write' => '/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|TRUNCATE(?:\s+TABLE)?|ALTER\s+TABLE)\s+[\'"]?balance_holds\b/i',
        'WalletHold static write' => '/\bWalletHold::\s*(create|insert|forceCreate|firstOrCreate|updateOrCreate|upsert|destroy|truncate|query\(\)\s*->\s*(update|delete|insert))\b/i',
        'BalanceHold static write' => '/\bBalanceHold::\s*(create|insert|forceCreate|firstOrCreate|updateOrCreate|upsert|destroy|truncate)\b/i',
        'WalletHold instance write' => '/\$\w*[hH]old\w*\s*->\s*(save|saveQuietly|update|delete|forceDelete|push|increment|decrement)\s*\(/',
        'WalletHold property assignment' => '/\$\w*[hH]old\w*\s*->\s*(state|settled_amount|released_at|released_reason|settled_at|expires_at)\s*=(?!=)/',
        // Phase 2B-2 follow-up (a): builder chains that start from the model class, e.g.
        // WalletHold::where(...)->update(), WalletHold::whereKey($id)->lockForUpdate()->delete().
        'WalletHold builder chain write' => '/\bWalletHold::\s*\w+\s*\([^;]*->\s*(update|updateOrInsert|delete|forceDelete|increment|decrement|incrementEach|decrementEach|upsert|insert|insertGetId|insertOrIgnore|save|touch|restore)\s*\(/is',
        // Relation writes: $model->holds()->create(...), $wallet->walletHolds()->where(...)->update(...).
        'hold relation write' => '/->\s*(holds|walletHolds|balanceHolds)\s*\(\s*\)\s*(?:->[^;]*?)?->\s*(create|createMany|createQuietly|forceCreate|firstOrCreate|updateOrCreate|update|delete|forceDelete|insert|upsert|save|saveMany|increment|decrement)\s*\(/is',
    ];

    /**
     * Builders assigned to a variable (or returned by an arrow fn stored in a variable) and written later:
     * $q = HoldStore::wallet(); ... $q->update(...), $base = fn () => WalletHold::query(); ... $base()->delete().
     */
    private const BUILDER_ASSIGNMENT = '/(\$\w+)\s*=\s*(?:(?:static\s+)?fn\s*\([^)]*\)\s*=>\s*)?(?:HoldStore::wallet\s*\(|WalletHold::\s*\w+\s*\(|DB::table\(\s*[\'"]balance_holds\b)/i';

    private const BUILDER_WRITE_VERBS = 'insert|insertGetId|insertOrIgnore|update|updateOrInsert|upsert|delete|forceDelete|truncate|increment|decrement';

    /** Anonymous function bodies (balanced braces) are collapsed so a chain that passes a closure is one statement. */
    private const CLOSURE_BODY = '/\bfunction\s*\([^)]*\)\s*(?:use\s*\([^)]*\)\s*)?(?::\s*\??[\w\\\\|]+\s*)?(\{(?:[^{}]++|(?1))*\})/s';

    /** @return list<string> labels of matched write patterns */
    public static function scan(string $source): array
    {
        $code = preg_replace('#/\*.*?\*/#s', '', $source);
        $code = (string) preg_replace('#(^|[^:\'"])//[^\n]*#', '$1', (string) $code);
        // Phase 2B-2 follow-up (a): also scan a copy with closure bodies collapsed, so builder chains split
        // across lines AND across closures (->where(function ($q) { ...; })->update()) stay one statement.
        $flat = preg_replace(self::CLOSURE_BODY, 'function(){}', $code);
        $variants = $flat === null || $flat === $code ? [$code] : [$code, $flat];

        $hits = [];
        foreach (self::WRITE_PATTERNS as $label => $regex) {
            foreach ($variants as $variant) {
                if (preg_match($regex, $variant)) {
                    $hits[] = $label;

                    break;
                }
            }
        }

        foreach ($variants as $variant) {
            if (self::assignedBuilderIsWritten($variant)) {
                $hits[] = 'assigned hold builder write';

                break;
            }
        }

        return $hits;
    }

    private static function assignedBuilderIsWritten(string $code): bool
    {
        if (! preg_match_all(self::BUILDER_ASSIGNMENT, $code, $m)) {
            return false;
        }
        foreach (array_unique($m[1]) as $var) {
            $write = '/'.preg_quote($var, '/').'\b\s*(?:\(\s*\))?\s*(?:->[^;]*?)?->\s*('.self::BUILDER_WRITE_VERBS.')\s*\(/is';
            if (preg_match($write, $code)) {
                return true;
            }
        }

        return false;
    }

    public function test_only_allow_listed_files_in_app_write_hold_state(): void
    {
        $offenders = [];
        $root = dirname(__DIR__, 3);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            if (isset(self::ALLOW[$rel])) {
                continue;
            }
            $hits = self::scan((string) file_get_contents($file->getPathname()));
            if ($hits !== []) {
                $offenders[$rel] = $hits;
            }
        }
        $this->assertSame([], $offenders, 'only HoldService (and the allow-listed legacy/migration files) may write hold state');
    }

    public function test_allow_list_entries_exist_and_are_justified(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::ALLOW as $rel => $why) {
            $this->assertFileExists($root.'/'.$rel);
            $this->assertNotSame('', trim($why));
        }
    }

    /** Scanner self-test: the scanner must flag each known write shape and ignore reads/comments. */
    public function test_scanner_flags_every_write_shape_and_ignores_reads_and_comments(): void
    {
        $writes = [
            'query builder write' => "DB::table('balance_holds')->where('id', 1)->update(['state' => 'X']);",
            'query builder write via store' => 'HoldStore::wallet()->where("id", 1)->delete();',
            'raw sql write' => "DB::statement('UPDATE balance_holds SET state = 1');",
            'WalletHold static write' => 'WalletHold::create([]);',
            'BalanceHold static write' => 'BalanceHold::forceCreate([]);',
            'WalletHold instance write' => '$hold->save();',
            'WalletHold property assignment' => "\$lockedHold->state = 'RELEASED';",
        ];
        foreach ($writes as $label => $src) {
            $this->assertContains($label, self::scan("<?php\n".$src), "scanner must flag: {$label}");
        }
        $this->assertContains('raw sql write', self::scan('<?php DB::statement("INSERT INTO balance_holds (id) VALUES (1)");'));
        $this->assertContains('raw sql write', self::scan('<?php DB::statement("TRUNCATE balance_holds");'));

        $safe = [
            "<?php \$n = DB::table('balance_holds')->where('x', 1)->count();",
            '<?php $rows = HoldStore::wallet()->where("state", "RESERVED")->get();',
            '<?php $h = WalletHold::where("id", 1)->first();',
            '<?php // $hold->save(); DB::table("balance_holds")->delete();',
            '<?php /* WalletHold::create([]); */ return 1;',
            '<?php $sql = "SELECT * FROM balance_holds";',
        ];
        foreach ($safe as $src) {
            $this->assertSame([], self::scan($src), 'scanner must not flag: '.$src);
        }
    }

    /**
     * Phase 2B-2 follow-up (a): the blind spots named in review-phase2b1.md issue 2. One write sample per
     * new shape, plus the read shapes used in app/ today, which must stay unflagged.
     */
    #[Group('phase2b2')]
    public function test_scanner_flags_model_builder_relation_multiline_and_assigned_builder_writes(): void
    {
        $writes = [
            'WalletHold builder chain write' => [
                "WalletHold::where('id', 1)->update(['state' => 'RELEASED']);",
                'WalletHold::whereKey($id)->lockForUpdate()->delete();',
                "WalletHold::whereIn('id', [1, 2])->increment('settled_amount', 1);",
                'WalletHold::lockForUpdate()->whereKey($id)->forceDelete();',
                "WalletHold::query()->where('state', 'RESERVED')->upsert([], ['id']);",
                "WalletHold::where('id', 1)->decrement('amount');",
                "WalletHold::where(fn (\$q) => \$q->where('a', 1))\n    ->where('b', 2)\n    ->update(['state' => 'X']);",
                "WalletHold::query()->where(function (\$q) { \$q->where('a', 1); })->update(['state' => 'X']);",
            ],
            'hold relation write' => [
                '$wallet->holds()->create([]);',
                "\$model->walletHolds()->where('state', 'RESERVED')->update(['state' => 'RELEASED']);",
                '$account->balanceHolds()->delete();',
                '$wallet->holds()->createMany([[], []]);',
            ],
            'query builder write' => [
                // split across lines and across a closure that contains a statement
                "DB::table('balance_holds')\n    ->where(function (\$q) { \$q->where('id', 1); \$q->orWhere('id', 2); })\n    ->update(['state' => 'X']);",
            ],
            'query builder write via store' => [
                "HoldStore::wallet()\n    ->whereIn('id', function (\$s) { \$s->select('id')->from('x'); })\n    ->delete();",
            ],
            'assigned hold builder write' => [
                "\$q = HoldStore::wallet();\n\$q->where('id', 1);\n\$q->update(['state' => 'RELEASED']);",
                "\$builder = WalletHold::query();\n\$builder->where('id', 1)->delete();",
                "\$base = fn () => HoldStore::wallet('h');\n\$base()->where('h.id', 1)->update(['state' => 'X']);",
                "\$t = DB::table('balance_holds as h');\n\$t->where('h.id', 1)->increment('settled_amount');",
            ],
        ];
        foreach ($writes as $label => $samples) {
            foreach ($samples as $src) {
                $this->assertContains($label, self::scan("<?php\n".$src), "scanner must flag ({$label}): {$src}");
            }
        }

        // Read shapes used in app/ today (FinanceDashboardController, ManualHoldReleaseService,
        // DetectOrphanHoldsCommand, WithdrawalHoldsExpiryMonitorCommand, LedgerAccount, WalletHoldsController).
        $safe = [
            "<?php \$holds = HoldStore::wallet()\n    ->join('currencies', 'balance_holds.asset_id', '=', 'currencies.id')\n    ->whereIn('balance_holds.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])\n    ->select('currencies.code as asset_code', DB::raw('SUM(balance_holds.amount - balance_holds.settled_amount) as total_held'))\n    ->groupBy('currencies.code')\n    ->get();",
            '<?php $hold = $holdRaw === null ? null : WalletHold::whereKey($holdId)->lockForUpdate()->first();',
            '<?php $hold = WalletHold::find($holdId);',
            "<?php WalletHold::query()\n    ->whereIn('state', WalletHold::ACTIVE_STATES)\n    ->chunkById(200, function (\$holds) use (&\$count) {\n        foreach (\$holds as \$hold) {\n            \$count++;\n            Log::warning('x', ['hold_id' => \$hold->id]);\n        }\n    });",
            "<?php \$base = fn () => HoldStore::wallet('h')->whereIn('h.state', WalletHold::ACTIVE_STATES);\n\$rows = \$base()->where('h.expires_at', '<=', \$now)->get();",
            "<?php \$total = \$this->holds()->whereIn('state', ['ACTIVE'])->sum('amount');",
            "<?php \$query = WalletHold::with(['asset', 'actor'])->where('wallet_id', \$id);\n\$page = \$query->orderByDesc('id')->paginate(25);",
            "<?php \$q = DB::table('balance_holds as h')->where('h.hold_kind', 'wallet');\n\$rows = \$q->orderBy('h.id')->get();",
        ];
        foreach ($safe as $src) {
            $this->assertSame([], self::scan($src), 'scanner must not flag: '.$src);
        }
    }

    /** Phase 2B-2 follow-up (a): the allow-list stays explicit (same five files, no wildcard, no directory). */
    #[Group('phase2b2')]
    public function test_allow_list_is_explicit_and_unchanged(): void
    {
        $this->assertSame([
            'app/Services/Fintech/HoldService.php',
            'app/Console/Commands/Fintech/HoldsMigrateStorageCommand.php',
            'app/Services/LedgerService.php',
            'app/Models/BalanceHold.php',
            'app/Models/WalletHold.php',
        ], array_keys(self::ALLOW));
        foreach (array_keys(self::ALLOW) as $rel) {
            $this->assertStringEndsWith('.php', $rel);
            $this->assertStringNotContainsString('*', $rel);
        }
    }

    public function test_scanner_would_catch_a_new_offender_file(): void
    {
        $fake = "<?php\nnamespace App\\Http;\nclass Sneaky { public function go(\$id) { DB::table('balance_holds')->where('id', \$id)->update(['state' => 'RELEASED']); } }";
        $this->assertNotSame([], self::scan($fake));
    }
}
