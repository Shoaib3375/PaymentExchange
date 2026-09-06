<?php

namespace App\Console\Commands;

use App\Models\Currency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class BackfillSimpleSwapImagesCommand extends Command
{
    protected $signature   = 'simpleswap:backfill-images {--force : Re-download even if local file already exists}';
    protected $description = 'Download and store locally the SimpleSwap CDN images for currencies that still have a full URL in image_path';

    public function handle(): int
    {
        // Find all SimpleSwap currencies that have a full HTTP URL in image_path
        $currencies = Currency::where('instruction', 'like', '%SimpleSwap%')
            ->where(function ($q) {
                $q->where('image_path', 'like', 'http://%')
                  ->orWhere('image_path', 'like', 'https://%')
                  ->orWhereNull('image_path')
                  ->orWhere('image_path', '');
            })
            ->get();

        $total   = $currencies->count();
        $updated = 0;
        $failed  = 0;

        if ($total === 0) {
            $this->info('No currencies need backfilling — all images are already local.');
            return self::SUCCESS;
        }

        $this->info("Backfilling images for {$total} SimpleSwap currencies…");
        $bar = $this->output->createProgressBar($total);
        $bar->start();

        foreach ($currencies as $currency) {
            $bar->advance();

            $imageUrl = $currency->image_path;

            // If no URL at all, try to re-derive from SimpleSwap CDN using the ticker
            if (empty($imageUrl) || !str_starts_with($imageUrl, 'http')) {
                // We can't re-derive without the original URL — skip
                $failed++;
                continue;
            }

            $localPath = $this->downloadAndStore($imageUrl, $currency);

            if ($localPath) {
                $currency->update(['image_path' => $localPath]);
                $updated++;
            } else {
                $failed++;
            }
        }

        $bar->finish();
        $this->newLine();
        $this->info("Done. Updated: {$updated}  Failed/skipped: {$failed}  Total: {$total}");

        return self::SUCCESS;
    }

    private function downloadAndStore(string $url, Currency $currency): ?string
    {
        try {
            $ext      = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'svg';
            // Build a stable filename from the currency code
            $slug     = strtolower(preg_replace('/[^a-zA-Z0-9]/', '_', $currency->code));
            $filename = 'ss_' . $slug . '.' . $ext;
            $localPath = 'currencies/' . $filename;

            // Skip download if file already exists and --force not set
            if (! $this->option('force') && Storage::disk('public')->exists($localPath)) {
                return $localPath;
            }

            $response = Http::timeout(10)->get($url);

            if (! $response->successful() || empty($response->body())) {
                return null;
            }

            Storage::disk('public')->put($localPath, $response->body());

            return $localPath;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
