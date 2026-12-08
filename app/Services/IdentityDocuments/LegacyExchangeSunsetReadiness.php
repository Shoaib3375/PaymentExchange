<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Readiness gate for retiring the legacy POST guest/exchange create endpoint (read-only).
 *
 * PASS / FAIL / NEEDS_OWNER. It never changes a flag, a file or a row. Production traffic cannot be verified from
 * local data: without a configured production log source the usage check is NEEDS_OWNER, never a guess.
 * Docs: docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md
 */
final class LegacyExchangeSunsetReadiness
{
    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    public const NEEDS_OWNER = 'NEEDS_OWNER';

    public const LOG_MARKER = 'guest.legacy_exchange.create';

    public const CONSUMER_AUDIT_DOC = '.agents/tasks/fintech-m00/legacy-guest-consumers.md';

    /**
     * 
ational_id_number (not the bare 
ational_id) because the logged-in user KYC page legitimately uses the
     * 
ational_id document type; the legacy guest field is 
ational_id_number.
     *
     * @var list<string>
     */
    public const FRONTEND_PATTERNS = ['guest/exchange', 'national_id_number', 'id_document'];

    public function __construct(
        private readonly LegacyIdentityDocumentStore $store,
        private readonly LegacyIdentityDocumentCrypto $crypto,
        private readonly ?string $frontendDir = null,
        private readonly ?array $logFiles = null,
    ) {}

    /** @return list<array{key:string,status:string,detail:string}> */
    public function checks(): array
    {
        return [
            $this->sunsetDate(),
            $this->usageEvidence(),
            $this->internalConsumers(),
            $this->externalNotification(),
            $this->documentInventory(),
            $this->retentionDecision(),
            $this->toolingPresent(),
            $this->wantsAccountDecision(),
        ];
    }

    /** @return array{enabled:bool,retire_after_sunset:bool,sunset_at:?string,effective:string} */
    public function switches(?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $enabled = (bool) config('fintech.guest.legacy_exchange.enabled', true);
        $after = (bool) config('fintech.guest.legacy_exchange.retire_after_sunset', false);
        $sunset = config('fintech.guest.legacy_exchange.sunset_at');
        $sunset = is_string($sunset) && trim($sunset) !== '' ? $sunset : null;
        $past = false;
        try {
            $past = $sunset !== null && $now->greaterThanOrEqualTo(Carbon::parse($sunset));
        } catch (Throwable) {
        }
        $effective = ! $enabled
            ? 'RETIRED (switch off): POST guest/exchange answers 410'
            : ($after && $past
                ? 'RETIRED (retire_after_sunset and sunset passed): POST guest/exchange answers 410'
                : 'ACTIVE: legacy create still collects identity documents');

        return ['enabled' => $enabled, 'retire_after_sunset' => $after, 'sunset_at' => $sunset, 'effective' => $effective];
    }

    public function isReady(array $checks): bool
    {
        foreach ($checks as $c) {
            if ($c['status'] !== self::PASS) {
                return false;
            }
        }

        return true;
    }

    private function row(string $key, string $status, string $detail): array
    {
        return ['key' => $key, 'status' => $status, 'detail' => $detail];
    }

    private function sunsetDate(): array
    {
        $s = $this->switches();
        if ($s['sunset_at'] === null) {
            return $this->row('sunset_date', self::FAIL, 'No sunset date configured.');
        }
        try {
            $at = Carbon::parse($s['sunset_at']);
        } catch (Throwable) {
            return $this->row('sunset_date', self::FAIL, 'Sunset date is not parsable.');
        }

        return $at->isFuture()
            ? $this->row('sunset_date', self::PASS, 'Sunset '.$at->utc()->toDateString().' is in the future (owner-PROPOSED date).')
            : $this->row('sunset_date', self::FAIL, 'Sunset '.$at->utc()->toDateString().' is not in the future.');
    }

    private function usageEvidence(): array
    {
        $days = max(1, (int) config('fintech.guest.legacy_exchange.readiness.window_days', 30));
        $since = Carbon::now()->subDays($days);
        $local = $this->countHits($this->localLogFiles(), $since);
        $counter = (int) Cache::get('metrics:guest_legacy_exchange:create_total', 0);
        $prod = (string) config('fintech.guest.legacy_exchange.readiness.production_log_path', '');
        $facts = "local log hits in last {$days}d (newest 64 MB of each log file): {$local}; cache counter (since last cache clear): {$counter}.";
        if ($prod === '') {
            return $this->row('usage_evidence', self::NEEDS_OWNER, $facts.' No production log source configured, so production traffic cannot be verified from local data.');
        }
        if (! is_file($prod)) {
            return $this->row('usage_evidence', self::FAIL, $facts.' Configured production log path does not exist.');
        }
        $hits = $this->countHits([$prod], $since);

        return $hits === 0
            ? $this->row('usage_evidence', self::PASS, $facts." Production log export: 0 hits in last {$days}d.")
            : $this->row('usage_evidence', self::FAIL, $facts." Production log export: {$hits} hit(s) in last {$days}d.");
    }

    /** @return list<string> */
    private function localLogFiles(): array
    {
        return $this->logFiles ?? (glob(storage_path('logs/*.log')) ?: []);
    }

    /** Only the last 64 MB of each file are scanned (logs can be many GB); older lines are not counted. */
    public const MAX_SCAN_BYTES = 67108864;

    /** Streams each file; only lines holding the marker are parsed. */
    private function countHits(array $files, Carbon $since): int
    {
        $n = 0;
        foreach ($files as $file) {
            $h = @fopen($file, 'rb');
            if (! $h) {
                continue;
            }
            $size = (int) @filesize($file);
            if ($size > self::MAX_SCAN_BYTES) {
                fseek($h, $size - self::MAX_SCAN_BYTES);
                fgets($h); // drop the partial first line
            }
            while (($line = fgets($h)) !== false) {
                if (! str_contains($line, self::LOG_MARKER)) {
                    continue;
                }
                if (preg_match('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})/', $line, $m) === 1) {
                    try {
                        if (Carbon::parse($m[1])->lt($since)) {
                            continue;
                        }
                    } catch (Throwable) {
                    }
                }
                $n++;
            }
            fclose($h);
        }

        return $n;
    }

    private function internalConsumers(): array
    {
        if (! is_file(base_path(self::CONSUMER_AUDIT_DOC))) {
            return $this->row('internal_consumers', self::NEEDS_OWNER, 'Consumer audit document '.self::CONSUMER_AUDIT_DOC.' not found in this environment.');
        }
        $dir = $this->frontendDir ?? base_path('frontend');
        if (! is_dir($dir)) {
            return $this->row('internal_consumers', self::NEEDS_OWNER, 'Audit document present; frontend/ not available to re-grep here.');
        }
        $consumers = [];
        $adminRead = 0;
        $finder = Finder::create()->files()->in($dir)->name('/\.(tsx?|jsx?)$/')->notName('/\.(test|spec)\./')
            ->exclude(['node_modules', '.next', '__tests__', '__mocks__', 'coverage']);
        foreach ($finder as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            foreach (preg_split('/\R/', $file->getContents()) ?: [] as $line) {
                $t = ltrim($line);
                if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*')) {
                    continue;
                }
                foreach (self::FRONTEND_PATTERNS as $p) {
                    if (str_contains($line, $p)) {
                        if (str_contains($path, '(admin)') || str_contains($path, '/admin')) {
                            $adminRead++;
                        } else {
                            $consumers[$path] = true;
                        }
                        break;
                    }
                }
            }
        }
        $detail = 'Audit doc present; frontend re-grep: '.count($consumers).' non-admin consumer file(s), '.$adminRead.' admin read-side reference(s) (historical data display, expected until retention is decided).';
        if ($consumers !== []) {
            return $this->row('internal_consumers', self::FAIL, $detail.' Files: '.implode(', ', array_slice(array_keys($consumers), 0, 5)));
        }

        return $this->row('internal_consumers', self::PASS, $detail);
    }

    private function externalNotification(): array
    {
        $ref = trim((string) config('fintech.guest.legacy_exchange.readiness.consumer_notification_ref', ''));

        return $ref !== ''
            ? $this->row('external_consumer_notification', self::PASS, 'Owner attestation recorded (reference configured).')
            : $this->row('external_consumer_notification', self::NEEDS_OWNER, 'No attestation that external consumers were notified. Set GUEST_LEGACY_EXCHANGE_CONSUMER_NOTIFICATION_REF after notifying.');
    }

    private function documentInventory(): array
    {
        $file = storage_path('app/'.trim((string) config('fintech.guest.identity_documents.report_dir', 'reports'), '/').'/guest-documents-inventory-latest.json');
        if (! is_file($file)) {
            return $this->row('document_inventory', self::NEEDS_OWNER, 'No inventory report yet. Run php artisan fintech:guest-documents-inventory.');
        }
        $r = json_decode((string) file_get_contents($file), true);

        return is_array($r)
            ? $this->row('document_inventory', self::PASS, 'Last report '.($r['generated_at'] ?? '?').': files='.($r['total_files'] ?? '?').', rows='.($r['guest_exchanges_rows_with_document'] ?? '?').', orphans='.($r['orphan_files_without_row'] ?? '?').' (this environment only).')
            : $this->row('document_inventory', self::FAIL, 'Inventory report is unreadable.');
    }

    private function retentionDecision(): array
    {
        return $this->store->retentionDays() === null
            ? $this->row('retention_decision', self::NEEDS_OWNER, 'retention_days is null (undecided). Needs qualified legal approval.')
            : $this->row('retention_decision', self::PASS, 'retention_days is set; confirm it carries the recorded legal approval.');
    }

    private function toolingPresent(): array
    {
        $missing = [];
        foreach (['App\Console\Commands\Fintech\GuestDocumentsInventoryCommand', 'App\Console\Commands\Fintech\GuestDocumentsEncryptCommand', 'App\Console\Commands\Fintech\GuestDocumentsPurgeCommand'] as $c) {
            if (! class_exists($c)) {
                $missing[] = class_basename($c);
            }
        }
        if (! Schema::hasTable('guest_document_events')) {
            $missing[] = 'guest_document_events table (run migrations)';
        }

        return $missing === []
            ? $this->row('encryption_deletion_tooling', self::PASS, 'Inventory, encrypt and purge commands and the events table exist (tools_enabled='.(config('fintech.guest.identity_documents.tools_enabled') ? 'true' : 'false').'; key configured: '.($this->crypto->isConfigured() ? 'yes' : 'no').').')
            : $this->row('encryption_deletion_tooling', self::FAIL, 'Missing: '.implode(', ', $missing));
    }

    private function wantsAccountDecision(): array
    {
        $ref = trim((string) config('fintech.guest.legacy_exchange.readiness.wants_account_decision_ref', ''));

        return $ref !== ''
            ? $this->row('wants_account_decision', self::PASS, 'Owner decision recorded (reference configured).')
            : $this->row('wants_account_decision', self::NEEDS_OWNER, 'Owner has not recorded whether wants_account needs a replacement on guest/orders (it has none today).');
    }
}
