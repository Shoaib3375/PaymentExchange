<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\IdentityDocuments\LegacyIdentityDocumentEvents;
use App\Services\IdentityDocuments\LegacyIdentityDocumentStore;
use App\Services\IdentityDocuments\LegacyIdentityDocumentToolGate;
use Illuminate\Console\Command;
use Throwable;

/**
 * fintech:guest-documents-purge. DRY-RUN BY DEFAULT (eligible COUNTS only).
 *
 * Deletes only FILES that are older than fintech.guest.identity_documents.retention_days (null = refuse), not under
 * legal hold, and only with --execute + --confirm=<token> + tools_enabled=true. It never alters database rows
 * (it records deletions in guest_document_events). Columns such as national_id_number are handled by a separate
 * documented procedure, not by this command. Retention values need qualified legal approval.
 */
final class GuestDocumentsPurgeCommand extends Command
{
    protected $signature = 'fintech:guest-documents-purge {--execute} {--confirm=}';

    protected $description = 'Dry-run (default) or execute deletion of expired legacy identity document files.';

    private const TOOL = 'guest-documents-purge';

    public function handle(LegacyIdentityDocumentStore $store, LegacyIdentityDocumentEvents $events, LegacyIdentityDocumentToolGate $gate): int
    {
        $retention = $store->retentionDays();
        $referenced = $store->referencedPaths();
        $now = time();
        $eligible = [];
        $held = 0;
        $notDue = 0;
        foreach ($store->files() as $f) {
            if ($retention === null) {
                $notDue++;

                continue;
            }
            if ($store->isUnderLegalHold($f['path'], $referenced)) {
                $held++;

                continue;
            }
            if (($now - $f['mtime']) / 86400 > $retention) {
                $eligible[] = $f['path'];
            } else {
                $notDue++;
            }
        }
        $plan = ['eligible' => count($eligible), 'legal_hold' => $held, 'not_due' => $notDue, 'retention_days' => $retention];
        $token = $gate->token(self::TOOL, $plan);
        $execute = (bool) $this->option('execute');

        $this->line($retention === null
            ? 'Retention undecided (retention_days is null): nothing is eligible. Needs qualified legal approval.'
            : 'Plan: '.json_encode($plan));

        if (! $execute) {
            $events->record(self::TOOL, 'dry_run_summary', 'dry_run', null, $plan);
            $this->info('Dry run only. Nothing was deleted.');
            $this->line('To execute: --execute --confirm='.$token.' (also needs tools_enabled=true and retention_days set).');

            return self::SUCCESS;
        }

        if ($retention === null) {
            $this->error('Refused: retention_days is null (retention undecided).');

            return self::FAILURE;
        }
        if ($refusal = $gate->refusal(self::TOOL, $plan, true, (string) $this->option('confirm'))) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $disk = $store->disk();
        $deleted = 0;
        $failed = 0;
        foreach ($eligible as $path) {
            try {
                $disk->delete($path);
                $events->record(self::TOOL, 'file_deleted', 'execute', $store->hash($path), ['retention_days' => $retention]);
                $deleted++;
            } catch (Throwable) {
                $events->record(self::TOOL, 'file_delete_failed', 'execute', $store->hash($path));
                $failed++;
            }
        }
        $events->record(self::TOOL, 'execute_summary', 'execute', null, ['deleted' => $deleted, 'failed' => $failed]);
        $this->info("Deleted {$deleted} file(s), failed {$failed}. Database rows were not changed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
