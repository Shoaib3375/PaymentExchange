<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\IdentityDocuments\LegacyIdentityDocumentEvents;
use App\Services\IdentityDocuments\LegacyIdentityDocumentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * fintech:guest-documents-inventory. READ-ONLY. Counts and sizes of legacy identity documents and proofs.
 * Never prints names, ID numbers or file names (hashes only) and never opens file contents.
 * Writes a PII-free counts report under storage/app/<report_dir> and one event row in guest_document_events.
 */
final class GuestDocumentsInventoryCommand extends Command
{
    protected $signature = 'fintech:guest-documents-inventory';

    protected $description = 'Read-only, PII-free inventory of stored legacy identity documents (counts only).';

    public function handle(LegacyIdentityDocumentStore $store, LegacyIdentityDocumentEvents $events): int
    {
        $files = $store->files();
        $referenced = $store->referencedPaths();
        $retention = $store->retentionDays();
        $now = time();

        $perDir = [];
        foreach ($store->directories() as $dir) {
            $perDir[$dir] = ['files' => 0, 'bytes' => 0];
        }
        $age = ['lt_30d' => 0, '30_90d' => 0, '90_365d' => 0, 'gt_365d' => 0];
        $orphans = [];
        $olderThanRetention = 0;
        foreach ($files as $f) {
            $perDir[$f['dir']]['files']++;
            $perDir[$f['dir']]['bytes'] += $f['size'];
            $days = (int) floor(($now - $f['mtime']) / 86400);
            $age[match (true) {
                $days < 30 => 'lt_30d',
                $days < 90 => '30_90d',
                $days < 365 => '90_365d',
                default => 'gt_365d',
            }]++;
            if (! isset($referenced[$f['path']])) {
                $orphans[] = $store->hash($f['path']);
            }
            if ($retention !== null && $days > $retention) {
                $olderThanRetention++;
            }
        }
        $onDisk = array_flip(array_column($files, 'path'));
        $rowsWithoutFile = 0;
        foreach (array_keys($referenced) as $path) {
            if (! isset($onDisk[$path])) {
                $rowsWithoutFile++;
            }
        }

        $report = [
            'generated_at' => now()->toIso8601String(),
            'directories' => $perDir,
            'total_files' => count($files),
            'guest_exchanges_rows_with_document' => $store->rowsWithDocument(),
            'orphan_files_without_row' => count($orphans),
            'rows_referencing_missing_file' => $rowsWithoutFile,
            'age_histogram' => $age,
            'retention_days' => $retention,
            'older_than_retention' => $retention === null ? 'retention undecided' : $olderThanRetention,
            'orphan_hashed_ids_sample' => array_slice($orphans, 0, 10),
        ];

        $this->info('Legacy identity document inventory (counts only; no contents opened).');
        foreach ($perDir as $dir => $d) {
            $this->line(sprintf('  %-12s files=%d bytes=%d', $dir, $d['files'], $d['bytes']));
        }
        $this->line('  rows with document: '.$report['guest_exchanges_rows_with_document']);
        $this->line('  orphan files (no row): '.$report['orphan_files_without_row']);
        $this->line('  rows referencing a missing file: '.$rowsWithoutFile);
        $this->line('  age: '.json_encode($age));
        $this->line('  older than retention: '.$report['older_than_retention']);
        if ($orphans !== []) {
            $this->line('  orphan ids (hashed): '.implode(', ', $report['orphan_hashed_ids_sample']));
        }

        $dir = storage_path('app/'.trim((string) config('fintech.guest.identity_documents.report_dir', 'reports'), '/'));
        File::ensureDirectoryExists($dir);
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        File::put($dir.'/guest-documents-inventory-'.now()->format('Ymd-His').'.json', $json);
        File::put($dir.'/guest-documents-inventory-latest.json', $json);
        $this->line('  report written to '.$dir.' (counts only)');

        $events->record('guest-documents-inventory', 'inventory_summary', 'dry_run', null, [
            'total_files' => $report['total_files'], 'rows' => $report['guest_exchanges_rows_with_document'],
            'orphans' => $report['orphan_files_without_row'],
        ]);

        return self::SUCCESS;
    }
}
