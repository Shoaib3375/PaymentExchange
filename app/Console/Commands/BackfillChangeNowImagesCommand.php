<?php

namespace App\Console\Commands;

use App\Models\Currency;
use App\Services\CacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Downloads ChangeNOW currency icons for all live ChangeNOW currencies
 * that currently have no image_path stored.
 *
 * Image source: https://changenow.io/data/currencies/all
 *   - Public endpoint, no API key required.
 *   - Returns an array of groups, each with an "items" array.
 *   - Each item has: ticker (unique combined id like "usdttrc20"), network,
 *     currentTicker (base asset), icon.url (the CDN image URL).
 *
 * Matching strategy:
 *   We build a lookup map from the web endpoint:
 *     key = normalizeNetworkTag(currentTicker, network) → internalCode
 *   This mirrors exactly how SyncChangeNowCurrencies builds DB codes.
 *
 * Usage:
 *   php artisan changenow:backfill-images
 *   php artisan changenow:backfill-images --force    # re-download even if file exists
 *   php artisan changenow:backfill-images --dry-run  # preview only, no writes
 */
class BackfillChangeNowImagesCommand extends Command
{
    protected $signature = 'changenow:backfill-images
                            {--force    : Re-download even if a local file already exists}
                            {--dry-run  : Preview what would be updated without making any changes}';

    protected $description = 'Download ChangeNOW currency icons for all live currencies missing an image';

    /** Mirrors SyncChangeNowCurrencies::normalizeNetworkTag() exactly */
    private const NETWORK_MAP = [
        'ETH'      => 'ERC20',
        'BSC'      => 'BEP20',
        'TRX'      => 'TRC20',
        'SOL'      => 'SOL',
        'MATIC'    => 'MATIC',
        'ARBITRUM' => 'ARB',
        'OP'       => 'OP',
        'AVAXC'    => 'AVAX',
        'BASE'     => 'BASE',
        'ZKSYNC'   => 'ZKSYNC',
        'TON'      => 'TON',
        'ALGO'     => 'ALGO',
    ];

    public function handle(): int
    {
        $isDryRun = $this->option('dry-run');
        $isForce  = $this->option('force');

        // ── Step 1: Fetch the ChangeNOW web catalogue ──────────────────────
        $this->info('Fetching ChangeNOW currency catalogue (changenow.io/data/currencies/all)…');

        try {
            $response = Http::timeout(30)
                ->withHeaders(['Accept' => 'application/json'])
                ->get('https://changenow.io/data/currencies/all');
        } catch (\Exception $e) {
            $this->error("HTTP request failed: {$e->getMessage()}");
            return self::FAILURE;
        }

        if (! $response->successful()) {
            $this->error("Endpoint returned HTTP {$response->status()}");
            return self::FAILURE;
        }

        $groups = $response->json();

        if (! is_array($groups)) {
            $this->error('Unexpected response format.');
            return self::FAILURE;
        }

        // ── Step 2: Flatten groups → build internalCode → imageUrl map ────
        // The endpoint returns:
        //   [ { groupName: "...", items: [ { ticker, currentTicker, network, icon: { url } } ] } ]
        //
        // "ticker"        = ChangeNOW's unique combined id  (e.g. "usdttrc20", "ethbase")
        // "currentTicker" = base asset ticker               (e.g. "usdt", "eth")
        // "network"       = network string                  (e.g. "trx", "base", "btc")
        // "icon.url"      = CDN image URL
        //
        // We build TWO keys per item so we can match however the DB code was created:
        //   1. normalised from currentTicker + network  (matches SyncChangeNowCurrencies logic)
        //   2. raw ticker uppercased                    (fallback for unusual combined tickers)

        $imageMap = [];   // internalCode → imageUrl (string)

        foreach ($groups as $group) {
            $items = $group['items'] ?? [];
            foreach ($items as $item) {
                $imageUrl = $item['icon']['url'] ?? null;
                if (empty($imageUrl)) {
                    continue;
                }

                $rawTicker      = strtoupper(trim($item['ticker']        ?? ''));
                $currentTicker  = strtoupper(trim($item['currentTicker'] ?? $rawTicker));
                $network        = strtoupper(trim($item['network']        ?? ''));

                // Key 1 — normalised internal code (primary match)
                $networkTag   = $this->normalizeNetworkTag($currentTicker, $network);
                $primaryCode  = $networkTag ? "{$currentTicker}-{$networkTag}" : $currentTicker;
                $primaryCode  = substr($primaryCode, 0, 30);
                $imageMap[$primaryCode] = $imageUrl;

                // Key 2 — raw ticker uppercased (fallback)
                if ($rawTicker !== $primaryCode) {
                    $imageMap[substr($rawTicker, 0, 30)] = $imageUrl;
                }
            }
        }

        $this->info('Catalogue loaded. ' . count($imageMap) . ' image entries indexed.');

        // ── Step 3: Find ChangeNOW currencies missing images ───────────────
        $query = Currency::where('source', 'live')
            ->where('instruction', 'like', '%ChangeNOW%');

        if (! $isForce) {
            $query->where(function ($q) {
                $q->whereNull('image_path')->orWhere('image_path', '');
            });
        }

        $currencies = $query->orderBy('code')->get();
        $total      = $currencies->count();

        if ($total === 0) {
            $this->info('All ChangeNOW currencies already have images. Use --force to re-download.');
            return self::SUCCESS;
        }

        $this->info("Found {$total} currencies to process.");

        if ($isDryRun) {
            $this->warn('[DRY RUN] No files will be written or DB rows updated.');
        }

        $bar = $this->output->createProgressBar($total);
        $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% — %message%');
        $bar->start();

        $updated = 0;
        $missing = 0;
        $failed  = 0;

        foreach ($currencies as $currency) {
            $bar->setMessage($currency->code);
            $bar->advance();

            $imageUrl = $imageMap[$currency->code] ?? null;

            if (empty($imageUrl)) {
                $missing++;
                continue;
            }

            if ($isDryRun) {
                $updated++;
                continue;
            }

            $localPath = $this->downloadAndStore($imageUrl, $currency->code, $isForce);

            if ($localPath) {
                $currency->update(['image_path' => $localPath]);
                $updated++;
            } else {
                $failed++;
            }
        }

        $bar->finish();
        $this->newLine(2);

        if ($isDryRun) {
            $this->info("[DRY RUN] Would update: {$updated}  No image in catalogue: {$missing}  Total: {$total}");
        } else {
            $this->info("Done.  Updated: {$updated}  Not in catalogue: {$missing}  Download failed: {$failed}  Total: {$total}");
            if ($missing > 0) {
                $this->warn("{$missing} currencies had no matching image in the ChangeNOW catalogue.");
                $this->warn('These may be delisted, network variants with unusual tickers, or SimpleSwap-only assets.');
            }
        }

        // Flush the currencies cache so the updated image_paths are served immediately.
        if (! $isDryRun && $updated > 0) {
            CacheService::flushCurrencies();
            $this->info('Currency cache flushed — updated images will appear on next API request.');
        }

        return self::SUCCESS;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Download an image and save it to storage/app/public/currencies/.
     * Filename: cn_{code_slug}.{ext}  e.g. cn_usdt_trc20.svg
     *
     * Returns relative path on success, null on failure.
     */
    private function downloadAndStore(string $url, string $internalCode, bool $force): ?string
    {
        try {
            $ext      = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'svg';
            $slug     = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $internalCode));
            $filename  = 'cn_' . $slug . '.' . $ext;
            $localPath = 'currencies/' . $filename;

            // If not forcing and file already exists, just update the DB pointer
            if (! $force && Storage::disk('public')->exists($localPath)) {
                return $localPath;
            }

            $response = Http::timeout(10)->get($url);

            if (! $response->successful() || empty($response->body())) {
                Log::debug("BackfillChangeNowImages: empty/failed response for {$internalCode} ({$url})");
                return null;
            }

            Storage::disk('public')->put($localPath, $response->body());

            return $localPath;
        } catch (\Throwable $e) {
            Log::debug("BackfillChangeNowImages: exception for {$internalCode} — {$e->getMessage()}");
            return null;
        }
    }

    /**
     * Mirrors SyncChangeNowCurrencies::normalizeNetworkTag() exactly.
     * Must stay in sync whenever that method changes.
     */
    private function normalizeNetworkTag(string $ticker, string $network): ?string
    {
        if (empty($network)) {
            return null;
        }

        $tag = self::NETWORK_MAP[$network] ?? $network;

        // Don't append if tag equals ticker (e.g. ETH on ETH network)
        if ($ticker === $tag) {
            return null;
        }

        return $tag;
    }
}
