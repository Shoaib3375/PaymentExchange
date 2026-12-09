<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\IdentityDocuments\LegacyExchangeSunsetReadiness;
use Illuminate\Console\Command;

/**
 * fintech:guest-legacy-exchange-readiness
 *
 * Read-only checklist (PASS / FAIL / NEEDS_OWNER). Exit 1 until every item is PASS. Never changes a flag.
 * Flipping GUEST_LEGACY_EXCHANGE_ENABLED=false or GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET=true is the
 * "stop new document collection" step and stays an owner decision.
 */
final class GuestLegacyExchangeReadinessCommand extends Command
{
    protected $signature = 'fintech:guest-legacy-exchange-readiness';

    protected $description = 'Read-only readiness gate for retiring the legacy guest/exchange create endpoint (exit 1 until READY).';

    public function handle(LegacyExchangeSunsetReadiness $readiness): int
    {
        $s = $readiness->switches();
        $this->line('Switches:');
        $this->line('  GUEST_LEGACY_EXCHANGE_ENABLED='.($s['enabled'] ? 'true' : 'false'));
        $this->line('  GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET='.($s['retire_after_sunset'] ? 'true' : 'false'));
        $this->line('  sunset_at='.($s['sunset_at'] ?? 'null'));
        $this->line('  effective behavior: '.$s['effective']);

        $checks = $readiness->checks();
        $this->table(['Item', 'Status', 'Detail'], array_map(fn (array $c) => [$c['key'], $c['status'], $c['detail']], $checks));

        if (! $readiness->isReady($checks)) {
            $this->warn('NOT READY. Do not flip the retirement switch or flag until every item is PASS and the owner approves.');

            return self::FAILURE;
        }
        $this->info('READY. Retiring the endpoint remains the owner\'s written decision.');

        return self::SUCCESS;
    }
}
