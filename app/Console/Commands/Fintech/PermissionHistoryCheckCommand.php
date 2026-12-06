<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\Governance\PermissionHistoryHealth;
use Illuminate\Console\Command;

/**
 * fintech:permission-history-check
 *
 * Verifies that permission change history can actually be written: the Spatie events
 * flag is on and PermissionChangeListener is registered exactly once per Spatie event.
 * Exit code 1 when a problem is found. --self-test additionally performs one grant on
 * an existing user inside a transaction that is always rolled back.
 */
class PermissionHistoryCheckCommand extends Command
{
    protected $signature = 'fintech:permission-history-check
                            {--self-test : Also grant one permission inside a rolled-back transaction and confirm a history row appears}';

    protected $description = 'Verify permission_changes history is wired (flag + listener registration). Exit 1 on problem.';

    public function handle(PermissionHistoryHealth $health): int
    {
        $problems = $health->problems();

        $this->line('permission.events_enabled: ' . (config('permission.events_enabled') ? 'true' : 'false'));
        $this->line('fintech.governance.enforce: ' . (config('fintech.governance.enforce') ? 'true' : 'false'));

        foreach (PermissionHistoryHealth::EVENTS as $event => $method) {
            $this->line(sprintf('%s: %d registration(s)', class_basename($event), $health->registrations($event, $method)));
        }

        foreach ($problems as $code => $message) {
            $this->error("[{$code}] {$message}");
        }

        $failed = $problems !== [];

        if ($this->option('self-test')) {
            $result = $health->selfTest();
            $line = "self-test {$result['status']}: {$result['detail']}";
            $result['status'] === 'failed' ? $this->error($line) : $this->line($line);
            $failed = $failed || $result['status'] === 'failed';
        }

        if (! $failed) {
            $this->info('Permission history is wired correctly.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
