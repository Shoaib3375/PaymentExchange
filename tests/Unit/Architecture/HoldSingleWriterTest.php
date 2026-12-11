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
    ];

    /** @return list<string> labels of matched write patterns */
    public static function scan(string $source): array
    {
        $code = preg_replace('#/\*.*?\*/#s', '', $source);
        $code = preg_replace('#(^|[^:\'"])//[^\n]*#', '$1', (string) $code);
        $hits = [];
        foreach (self::WRITE_PATTERNS as $label => $regex) {
            if (preg_match($regex, (string) $code)) {
                $hits[] = $label;
            }
        }

        return $hits;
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

    public function test_scanner_would_catch_a_new_offender_file(): void
    {
        $fake = "<?php\nnamespace App\\Http;\nclass Sneaky { public function go(\$id) { DB::table('balance_holds')->where('id', \$id)->update(['state' => 'RELEASED']); } }";
        $this->assertNotSame([], self::scan($fake));
    }
}
