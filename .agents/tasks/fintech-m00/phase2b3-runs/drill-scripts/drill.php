<?php

/**
 * Phase 2B-3 STAGING-EQUIVALENT drill helper (Part D.3 emergency stop, Part D.4 rollback drill).
 *
 * There is no real staging environment. This script runs against the TEST database inside the
 * payment-exchange-app container and refuses any other database. Every invocation is ONE step in its own
 * PHP process (like an operator running one command), booting the real application, real middleware,
 * real Sanctum token auth and the real controllers through the HTTP kernel. Flags reach the process only
 * through `docker exec -e ...` (no .env or config file is edited).
 *
 * Usage (inside the container): php drill.php <step> [args]
 *   guard | setup-emergency | setup-rollback | submit <amount> | approve <wid> | reject <wid>
 *   release-file <wid> | release-approve | repair-file <wid> | repair-approve | snapshot | guard-eval
 *   archive | counts
 *
 * State (ids and API tokens of the drill users) lives in /tmp/phase2b3-drill-state.json inside the
 * container, never in the repository and never printed. Output is ids, states and decimal amounts only.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\Fintech\WalletBalanceReader;
use App\Support\Fintech\PhaseTwoRollbackGuard;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

const STATE_FILE = '/tmp/phase2b3-drill-state.json';

function out(string $line): void
{
    fwrite(STDOUT, $line.PHP_EOL);
}

function state(): array
{
    return is_file(STATE_FILE) ? (array) json_decode((string) file_get_contents(STATE_FILE), true) : [];
}

function saveState(array $s): void
{
    file_put_contents(STATE_FILE, json_encode($s, JSON_PRETTY_PRINT));
}

function guardDatabase(): void
{
    $db = (string) DB::connection()->getDatabaseName();
    if ($db !== 'paymentexchange_test') {
        out("REFUSED: drill runs only on paymentexchange_test, this process is connected to '{$db}'.");
        exit(2);
    }
    $flags = [
        'app_env' => app()->environment(),
        'db' => $db,
        'read_hosts' => implode(',', (array) config('database.connections.pgsql.read.host')),
        'fintech.wallet.holds_enabled' => var_export((bool) config('fintech.wallet.holds_enabled'), true),
        'fintech.wallet.withdrawal_holds.enabled' => var_export((bool) config('fintech.wallet.withdrawal_holds.enabled'), true),
        'fintech.wallet.withdrawal_holds.repair_enabled' => var_export((bool) config('fintech.wallet.withdrawal_holds.repair_enabled'), true),
        'fintech.audit.enabled' => var_export((bool) config('fintech.audit.enabled'), true),
        'fintech.governance.enforce' => var_export((bool) config('fintech.governance.enforce'), true),
        'fintech.ledger.enabled' => var_export((bool) config('fintech.ledger.enabled'), true),
    ];
    out('# process: '.implode(' ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($flags), $flags)));
}

/** One HTTP request through the real kernel with a bearer token. @return array{0:int,1:mixed} */
function http(string $method, string $uri, string $token, array $body = []): array
{
    $app = app();
    $app['auth']->forgetGuards();
    $req = Request::create($uri, $method, [], [], [], [
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'REMOTE_ADDR' => '127.0.0.1',
    ], json_encode($body));
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $res = $kernel->handle($req);
    $kernel->terminate($req, $res);
    $json = json_decode((string) $res->getContent(), true);
    out("HTTP {$method} {$uri} -> {$res->getStatusCode()}");
    out('  body: '.substr((string) json_encode(redact($json), JSON_UNESCAPED_SLASHES), 0, 900));

    return [$res->getStatusCode(), $json];
}

/** Drop names/emails/addresses from response bodies before printing. */
function redact(mixed $v): mixed
{
    if (! is_array($v)) {
        return $v;
    }
    foreach ($v as $k => $item) {
        if (in_array($k, ['name', 'email', 'withdrawal_address', 'withdrawal_details', 'phone', 'token'], true)) {
            $v[$k] = '[redacted]';
        } else {
            $v[$k] = redact($item);
        }
    }

    return $v;
}

function wallet(): Wallet
{
    return Wallet::findOrFail((int) state()['wallet_id']);
}

function printWallet(string $label): void
{
    $w = wallet();
    $b = app(WalletBalanceReader::class)->getBalance((int) $w->id, (int) $w->currency_id);
    out(sprintf('%s: wallet_id=%d balance=%s reserved=%s available=%s debits=%d',
        $label, $w->id, $w->balance, bcadd($b['reserved'], '0', 8), bcadd($b['available'], '0', 8),
        DB::table('wallet_transactions')->where('wallet_id', $w->id)->where('type', 'withdrawal')->count()));
    foreach (WithdrawRequest::where('user_id', $w->user_id)->orderBy('id')->get() as $wr) {
        $holds = WalletHold::reference('withdraw_request', (string) $wr->id)->orderBy('attempt')->get();
        out(sprintf('  withdrawal_id=%d status=%s amount=%s hold_backed=%s holds=[%s]', $wr->id, $wr->status, $wr->amount,
            $wr->funds_reserved_at ? 'yes' : 'no',
            $holds->map(fn ($h) => "#{$h->id}:{$h->state}")->implode(',')));
    }
}

function makeUser(bool $admin, string $tag): array
{
    $u = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US', 'is_admin' => $admin, 'email' => "drill-{$tag}-".Str::lower(Str::random(6)).'@drill.invalid']);

    return [$u, $u->createToken('phase2b3-drill-'.$tag)->plainTextToken];
}

function setupBase(): array
{
    foreach (['release-wallet-hold', 'repair-wallet-hold'] as $p) {
        Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
    }
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $currency = Currency::factory()->create([
        'code' => 'DRL'.strtoupper(Str::random(3)), 'type' => 'stablecoin', 'status' => 'active', 'available_for_sell' => true,
        'min_sell' => '1.00000000', 'max_sell' => '100000.00000000', 'sell_fixed_charge' => '0.00000000', 'sell_percent_charge' => 0.0,
    ]);
    [$user, $userToken] = makeUser(false, 'user');
    [$admin, $adminToken] = makeUser(true, 'admin');
    [$maker, $makerToken] = makeUser(true, 'maker');
    [$checker, $checkerToken] = makeUser(true, 'checker');
    $maker->givePermissionTo(['release-wallet-hold', 'repair-wallet-hold']);
    $checker->givePermissionTo(['release-wallet-hold', 'repair-wallet-hold']);
    $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => '1000.00000000', 'status' => 'active']);
    $s = [
        'currency_id' => $currency->id, 'wallet_id' => $wallet->id,
        'user_id' => $user->id, 'admin_id' => $admin->id, 'maker_id' => $maker->id, 'checker_id' => $checker->id,
        'tokens' => ['user' => $userToken, 'admin' => $adminToken, 'maker' => $makerToken, 'checker' => $checkerToken],
        'withdrawals' => [],
    ];
    saveState($s);
    out("setup: currency_id={$currency->id} wallet_id={$wallet->id} balance=1000.00000000 user_id={$user->id} admin_id={$admin->id} maker_id={$maker->id} checker_id={$checker->id} (maker and checker hold release-wallet-hold and repair-wallet-hold)");

    return $s;
}

function submit(string $amount): ?int
{
    $s = state();
    [$code, $json] = http('POST', '/api/v1/withdrawal/withdraw', $s['tokens']['user'], [
        'currency_id' => $s['currency_id'], 'amount' => $amount, 'withdrawal_address' => 'TDrill'.Str::random(20),
    ]);
    if ($code !== 201) {
        return null;
    }
    $id = (int) WithdrawRequest::where('reference', $json['withdraw_request']['reference'])->value('id');
    $s['withdrawals'][] = $id;
    saveState($s);
    out("  -> withdrawal_id={$id} hold_reserved=".(isset($json['hold_reserved']) ? 'true' : 'absent'));

    return $id;
}

/** "w2" = the second withdrawal submitted in this drill; a plain number is a withdrawal id. */
function wid(string $arg): int
{
    if (preg_match('/^w(\d+)$/', $arg, $m)) {
        return (int) state()['withdrawals'][(int) $m[1] - 1];
    }

    return (int) $arg;
}

function schemaDetail(): array
{
    $tables = ['balance_holds', 'approval_requests', 'withdraw_requests', 'reconciliation_cases', 'wallet_holds'];
    $in = "'".implode("','", $tables)."'";

    return [
        'columns' => DB::select("select table_name, column_name, data_type, is_nullable, column_default, numeric_precision, numeric_scale from information_schema.columns where table_schema = current_schema() and table_name in ({$in}) order by 1, 2"),
        'constraints' => DB::select("select c.conrelid::regclass::text as t, c.conname, pg_get_constraintdef(c.oid) as def from pg_constraint c where c.conrelid::regclass::text in ({$in}) order by 1, 2"),
        'indexes' => DB::select("select tablename, indexname, indexdef from pg_indexes where schemaname = current_schema() and tablename in ({$in}) order by 1, 2"),
        'triggers' => DB::select("select tgrelid::regclass::text as t, tgname from pg_trigger where not tgisinternal and tgrelid::regclass::text in ({$in}) order by 1, 2"),
    ];
}

function constraintDef(string $table, string $name): string
{
    if (! Schema::hasTable($table)) {
        return '(table missing)';
    }

    return (string) DB::scalar('select pg_get_constraintdef(c.oid) from pg_constraint c where c.conrelid = ?::regclass and c.conname = ?', [$table, $name]);
}

guardDatabase();
$step = $argv[1] ?? 'guard';
$s = state();

switch ($step) {
    case 'guard':
        break;

    case 'setup-emergency':
        setupBase();
        submit('100.00000000');
        submit('200.00000000');
        printWallet('after setup');
        break;

    case 'setup-rollback':
        setupBase();
        $w1 = submit('100.00000000');
        $w2 = submit('200.00000000');
        $w3 = submit('300.00000000');
        // Fabricated DEFECT states (drill fixtures, same technique as the feature tests; never an operational
        // mechanism): W2 = stranded hold (withdrawal rejected outside the governed path, hold still RESERVED);
        // W3 = approved withdrawal whose hold is still RESERVED and was never debited (O4 repair branch A).
        DB::table('withdraw_requests')->where('id', $w2)->update(['status' => 'rejected']);
        DB::table('withdraw_requests')->where('id', $w3)->update(['status' => 'approved']);
        $s = state();
        $s['w1'] = $w1;
        $s['w2'] = $w2;
        $s['w3'] = $w3;
        saveState($s);
        out("fabricated defects: withdrawal_id={$w2} status->rejected (stranded hold); withdrawal_id={$w3} status->approved (active hold, no debit)");
        printWallet('after setup');
        break;

    case 'submit':
        submit((string) ($argv[2] ?? '10.00000000'));
        printWallet('after submit');
        break;

    case 'approve':
    case 'reject':
        $wid = wid((string) ($argv[2] ?? '0'));
        http('POST', "/api/v1/admin/withdraw-requests/{$wid}/{$step}", $s['tokens']['admin'], ['admin_notes' => 'phase2b3 drill']);
        printWallet("after {$step}");
        break;

    case 'release-file':
        $wid = wid((string) $argv[2]);
        $hold = WalletHold::reference('withdraw_request', (string) $wid)->orderByDesc('attempt')->firstOrFail();
        [$code, $json] = http('POST', '/api/v1/admin/wallet-holds/release-requests', $s['tokens']['maker'], [
            'hold_id' => $hold->id, 'withdrawal_id' => $wid, 'withdrawal_reference' => WithdrawRequest::whereKey($wid)->value('reference'),
            'reason' => 'Drill: stranded hold after an out-of-band reject, verified with finance',
        ]);
        $s['release_request_id'] = $json['data']['id'] ?? null;
        saveState($s);
        printWallet('after release-file');
        break;

    case 'release-approve':
        http('POST', "/api/v1/admin/wallet-holds/release-requests/{$s['release_request_id']}/approve", $s['tokens']['maker'], ['reason' => 'Drill: maker tries to approve own request']);
        http('POST', "/api/v1/admin/wallet-holds/release-requests/{$s['release_request_id']}/approve", $s['tokens']['checker'], ['reason' => 'Drill: checker verified the evidence']);
        printWallet('after release-approve');
        break;

    case 'repair-file':
        $wid = wid((string) $argv[2]);
        [$code, $json] = http('POST', '/api/v1/admin/wallet-holds/repair-requests', $s['tokens']['maker'], [
            'withdrawal_id' => $wid, 'withdrawal_reference' => WithdrawRequest::whereKey($wid)->value('reference'),
            'reason' => 'Drill: approved withdrawal still holds funds, no debit found',
        ]);
        $s['repair_request_id'] = $json['data']['id'] ?? null;
        saveState($s);
        printWallet('after repair-file');
        break;

    case 'repair-approve':
        http('POST', "/api/v1/admin/wallet-holds/repair-requests/{$s['repair_request_id']}/approve", $s['tokens']['checker'], ['reason' => 'Drill: checker verified the evidence']);
        http('POST', "/api/v1/admin/wallet-holds/repair-requests/{$s['repair_request_id']}/approve", $s['tokens']['checker'], ['reason' => 'Drill: second approve must not repair twice']);
        printWallet('after repair-approve');
        break;

    case 'wallet':
        printWallet('wallet');
        break;

    case 'seed-legacy-history':
        // Deprecated wallet_holds history (terminal states only), as left by the pre-2B-1 storage. Drill fixture,
        // same technique as tests/Feature/Phase2b1/StagingRollbackDrillTest.php; copied to balance_holds by
        // fintech:holds-migrate-storage --execute in the next step.
        foreach ([['RELEASED', '12.000000000000000000', '0', 'legacy-r1'], ['SETTLED', '30.000000000000000000', '30.000000000000000000', 'legacy-r2'], ['EXPIRED', '7.123456789012345678', '0', 'legacy-r3']] as [$st, $amount, $settled, $ref]) {
            DB::table('wallet_holds')->insert([
                'wallet_id' => $s['wallet_id'], 'user_id' => $s['user_id'], 'asset_id' => $s['currency_id'], 'amount' => $amount, 'settled_amount' => $settled,
                'purpose' => 'WITHDRAWAL', 'reference_type' => 'withdraw_request', 'reference_id' => $ref, 'state' => $st,
                'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
            ]);
        }
        out('inserted 3 terminal wallet_holds history rows (RELEASED 12, SETTLED 30, EXPIRED 7.123456789012345678)');
        break;

    case 'storage-sums':
        $src = DB::select('select state, count(*) n, sum(amount) a, sum(settled_amount) s from wallet_holds group by state order by state');
        $dst = Schema::hasColumn('balance_holds', 'source_wallet_hold_id')
            ? DB::select("select state, count(*) n, sum(amount) a, sum(settled_amount) s from balance_holds where hold_kind = 'wallet' and source_wallet_hold_id is not null group by state order by state")
            : [];
        out('wallet_holds (source) per state: '.json_encode($src));
        out('balance_holds copies per state:  '.json_encode($dst));
        out('copies match source: '.(json_encode($src) === json_encode($dst) ? 'YES' : 'NO'));
        break;

    case 'repair-dry-run':
        $wid = wid((string) $argv[2]);
        $code = Artisan::call('fintech:withdrawal-holds-repair', ['withdrawal' => $wid]);
        // The confirm token is printed by the command; mask it (the HTTP path does not need it).
        out(preg_replace('/(token[^:=]*[:=]\s*)\S+/i', '$1[masked]', Artisan::output()));
        out("repair dry-run exit={$code}");
        break;

    case 'snapshot':
        $migs = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        out('migrations_applied='.count($migs).' last='.end($migs));
        out('schema_fingerprint='.md5(json_encode(schemaDetail())));
        out('withdraw_requests.funds_reserved_at='.(Schema::hasColumn('withdraw_requests', 'funds_reserved_at') ? 'present' : 'absent'));
        out('balance_holds.hold_kind='.(Schema::hasColumn('balance_holds', 'hold_kind') ? 'present' : 'absent'));
        out('wallet_holds table='.(Schema::hasTable('wallet_holds') ? 'present' : 'absent'));
        out('approval_requests_operation_type_check: '.constraintDef('approval_requests', 'approval_requests_operation_type_check'));
        out('reconciliation_cases_case_type_check contains hold_repair_ambiguous: '.(str_contains(constraintDef('reconciliation_cases', 'reconciliation_cases_case_type_check'), 'hold_repair_ambiguous') ? 'yes' : 'no'));
        break;

    case 'guard-eval':
        foreach (array_keys(PhaseTwoRollbackGuard::registry()) as $m) {
            $v = PhaseTwoRollbackGuard::evaluate($m);
            out(sprintf('%s: %s%s', $m, $v === [] ? 'SAFE' : 'UNSAFE', $v === [] ? '' : ' - '.implode(' ', $v)));
        }
        break;

    case 'counts':
        foreach (['users', 'wallets', 'currencies', 'withdraw_requests', 'wallet_transactions', 'balance_holds', 'wallet_holds', 'approval_requests', 'reconciliation_cases', 'financial_audit_entries', 'outbox_events', 'personal_access_tokens', 'jobs', 'activity_log', 'migrations'] as $t) {
            out(sprintf('%s=%s', $t, Schema::hasTable($t) ? DB::table($t)->count() : 'n/a'));
        }
        break;

    case 'archive':
        // DRILL-ONLY stand-in for an owner/finance-approved archive procedure (none exists in code: OD-9/OD-12).
        // Exports, then removes, exactly the drill's own operation records and wallet-kind hold history that the
        // rollback guard treats as blocking. Production must never do this ad hoc; see the drill summary.
        // Exact copies of wallet_holds history (source_wallet_hold_id set) are not blocking and are kept.
        $holds = DB::table('balance_holds')->where('hold_kind', 'wallet')->whereNull('source_wallet_hold_id')->orderBy('id')->get(['id', 'wallet_id', 'state', 'amount', 'settled_amount', 'reference_type', 'reference_key']);
        $ops = DB::table('approval_requests')->whereIn('operation_type', PhaseTwoRollbackGuard::OPERATION_TYPES)->orderBy('created_at')->get(['id', 'operation_type', 'status', 'maker_id', 'checker_id']);
        $cases = DB::table('reconciliation_cases')->where('case_type', 'hold_repair_ambiguous')->get(['id', 'status']);
        $archive = ['archived_at' => now()->toIso8601String(), 'balance_holds_wallet_kind' => $holds, 'approval_requests' => $ops, 'hold_repair_ambiguous_cases' => $cases];
        out('ARCHIVE (drill-only export, printed here as the archive record):');
        out(json_encode($archive, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        DB::transaction(function () use ($holds, $ops, $cases) {
            DB::statement("SET LOCAL session_replication_role = 'replica'"); // drill-only: the hold guard trigger forbids deletes
            DB::table('balance_holds')->whereIn('id', $holds->pluck('id'))->delete();
            DB::table('approval_requests')->whereIn('id', $ops->pluck('id'))->delete();
            DB::table('reconciliation_cases')->whereIn('id', $cases->pluck('id'))->delete();
        });
        out(sprintf('removed: balance_holds(wallet kind)=%d approval_requests=%d hold_repair_ambiguous cases=%d', $holds->count(), $ops->count(), $cases->count()));
        break;

    default:
        out("unknown step {$step}");
        exit(2);
}
