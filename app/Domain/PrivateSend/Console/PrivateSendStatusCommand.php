<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Console;

use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendFlags;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only operations view. Counts by state and open cases, or one transfer (never prints an address). */
class PrivateSendStatusCommand extends Command
{
    protected $signature = 'private-send:status {uuid? : Show one transfer instead of the summary}';

    protected $description = 'Show Private Send counts by state and open reconciliation cases (read-only, no addresses).';

    public function handle(): int
    {
        $uuid = $this->argument('uuid');
        if (is_string($uuid) && $uuid !== '') {
            return $this->one($uuid);
        }

        $this->line('mode='.PrivateSendFlags::mode().' create_enabled='.(PrivateSendFlags::createEnabled() ? 'true' : 'false'));
        $states = DB::table('private_send_transfers')->select('state', DB::raw('count(*) as n'))->groupBy('state')->orderBy('state')->get();
        $this->table(['state', 'transfers'], $states->map(fn ($r) => [$r->state, $r->n])->all());
        $cases = DB::table('private_send_reconciliation_records')->whereIn('status', ['open', 'investigating'])
            ->select('kind', 'severity', DB::raw('count(*) as n'))->groupBy('kind', 'severity')->orderBy('kind')->get();
        $this->table(['open case', 'severity', 'count'], $cases->map(fn ($r) => [$r->kind, $r->severity, $r->n])->all());
        $this->line('needs_review='.PrivateSendTransfer::query()->where('needs_review', true)->count());

        return self::SUCCESS;
    }

    private function one(string $uuid): int
    {
        $t = PrivateSendTransfer::query()->where('uuid', $uuid)->first();
        if ($t === null) {
            $this->error('No transfer with that uuid.');

            return self::FAILURE;
        }
        $this->table(['field', 'value'], [
            ['state', $t->state],
            ['asset', $t->asset_code.'/'.$t->network_code],
            ['mode', $t->provider_mode],
            ['provider_transfer_id', $t->provider_transfer_id ?? '-'],
            ['recipient', '...'.$t->recipient_last4],
            ['needs_review', $t->needs_review ? 'yes' : 'no'],
            ['sync_errors', (string) $t->sync_error_count],
            ['last_synced_at', (string) ($t->last_synced_at ?? '-')],
            ['next_sync_at', (string) ($t->next_sync_at ?? '-')],
            ['open_cases', (string) PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->whereIn('status', ['open', 'investigating'])->count()],
        ]);

        return self::SUCCESS;
    }
}
