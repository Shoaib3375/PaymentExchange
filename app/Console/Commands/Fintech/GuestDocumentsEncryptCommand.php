<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\IdentityDocuments\LegacyIdentityDocumentCrypto;
use App\Services\IdentityDocuments\LegacyIdentityDocumentEvents;
use App\Services\IdentityDocuments\LegacyIdentityDocumentStore;
use App\Services\IdentityDocuments\LegacyIdentityDocumentToolGate;
use Illuminate\Console\Command;
use Throwable;

/**
 * fintech:guest-documents-encrypt. DRY-RUN BY DEFAULT (plan only, contents never opened).
 *
 * --execute additionally needs --confirm=<token from the dry run>, tools_enabled=true and a configured
 * dedicated key. Each file is encrypted copy-verify-replace: write a temp copy, decrypt it back and compare
 * checksums, and only then replace the original. Any failure leaves the original untouched.
 * Rollback: decrypt with the same key (the read path already decrypts transparently); documented in
 * docs/fintech/GUEST_IDENTITY_DOCUMENTS_GOVERNANCE.md.
 */
final class GuestDocumentsEncryptCommand extends Command
{
    protected $signature = 'fintech:guest-documents-encrypt {--execute} {--confirm=}';

    protected $description = 'Plan (dry-run) or execute per-file encryption of legacy identity documents.';

    private const TOOL = 'guest-documents-encrypt';

    public function handle(
        LegacyIdentityDocumentStore $store,
        LegacyIdentityDocumentEvents $events,
        LegacyIdentityDocumentToolGate $gate,
        LegacyIdentityDocumentCrypto $crypto,
    ): int {
        $done = array_flip($events->subjectsWith(self::TOOL, 'file_encrypted'));
        $todo = [];
        foreach ($store->files() as $f) {
            if (! isset($done[$store->hash($f['path'])])) {
                $todo[] = $f['path'];
            }
        }
        $plan = ['to_encrypt' => count($todo), 'already_encrypted' => count($done)];
        $token = $gate->token(self::TOOL, $plan);
        $execute = (bool) $this->option('execute');

        $this->line('Plan: '.json_encode($plan).'  key configured: '.($crypto->isConfigured() ? 'yes' : 'no'));

        if (! $execute) {
            $events->record(self::TOOL, 'dry_run_summary', 'dry_run', null, $plan);
            $this->info('Dry run only. Nothing was changed.');
            $this->line('To execute: --execute --confirm='.$token.' (also needs tools_enabled=true and a configured key).');

            return self::SUCCESS;
        }

        if ($refusal = $gate->refusal(self::TOOL, $plan, true, (string) $this->option('confirm'))) {
            $this->error($refusal);

            return self::FAILURE;
        }
        if (! $crypto->isConfigured()) {
            $this->error('Refused: encryption key / key id are not configured.');

            return self::FAILURE;
        }

        $disk = $store->disk();
        $ok = 0;
        $failed = 0;
        foreach ($todo as $path) {
            $h = $store->hash($path);
            $tmp = $path.'.enc-tmp';
            try {
                $plain = (string) $disk->get($path);
                if ($crypto->isEncrypted($plain)) {
                    $events->record(self::TOOL, 'file_encrypted', 'execute', $h, ['note' => 'already_encrypted']);
                    $ok++;

                    continue;
                }
                $sum = hash('sha256', $plain);
                $disk->put($tmp, $crypto->encrypt($plain));
                if (hash('sha256', $crypto->decrypt((string) $disk->get($tmp))) !== $sum) {
                    throw new \RuntimeException('checksum mismatch');
                }
                $disk->put($path, (string) $disk->get($tmp));
                $disk->delete($tmp);
                $events->record(self::TOOL, 'file_encrypted', 'execute', $h, ['key_id' => $crypto->keyId()]);
                $ok++;
            } catch (Throwable) {
                try {
                    $disk->delete($tmp);
                } catch (Throwable) {
                }
                $events->record(self::TOOL, 'file_encrypt_failed', 'execute', $h);
                $failed++;
            }
        }
        $events->record(self::TOOL, 'execute_summary', 'execute', null, ['encrypted' => $ok, 'failed' => $failed]);
        $this->info("Encrypted {$ok}, failed {$failed} (originals of failed files are untouched).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
