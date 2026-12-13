<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Console;

use App\Domain\PrivateSend\PrivateSendFlags;
use App\Domain\PrivateSend\PrivateSendReadiness;
use Illuminate\Console\Command;

class PrivateSendReadinessCommand extends Command
{
    protected $signature = 'private-send:readiness';

    protected $description = 'Print the Private Send readiness checklist (read-only). Nothing is enabled by this command.';

    public function handle(PrivateSendReadiness $readiness): int
    {
        $this->line('enabled='.(PrivateSendFlags::enabled() ? 'true' : 'false')
            .' mode='.PrivateSendFlags::mode()
            .' live_create_enabled='.(PrivateSendFlags::liveCreateEnabled() ? 'true' : 'false')
            .' guests_enabled='.(PrivateSendFlags::guestsEnabled() ? 'true' : 'false'));

        $rows = array_map(fn (array $i) => [$i['key'], $i['status'], $i['detail']], $readiness->checks());
        $this->table(['check', 'status', 'detail'], $rows);
        $this->line('production_allowed='.($readiness->productionAllowed() ? 'true' : 'false'));

        return self::SUCCESS;
    }
}
