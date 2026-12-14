<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Services\OperatorAlert;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Opens reconciliation records (the open-cases queue) and raises operator alerts. Details are redacted here, so a
 * caller cannot leak an address by accident. A repeated detection of the same open case is a no-op.
 */
final class PrivateSendReconciliationService
{
    public function __construct(private readonly PrivateSendAddressHasher $hasher) {}

    /** @param array<string, mixed> $details */
    public function open(PrivateSendTransfer $transfer, ReconciliationKind $kind, string $severity, array $details = [], bool $alert = true): ?PrivateSendReconciliationRecord
    {
        $open = PrivateSendReconciliationRecord::query()
            ->where('transfer_id', $transfer->id)->where('kind', $kind->value)
            ->whereIn('status', ['open', 'investigating'])->first();
        if ($open !== null) {
            return $open;
        }

        $redactor = new PrivateSendRedactor([], $this->hasher);
        try {
            $record = DB::transaction(fn () => PrivateSendReconciliationRecord::create([
                'transfer_id' => $transfer->id,
                'kind' => $kind->value,
                'severity' => $severity,
                'status' => 'open',
                'details' => $redactor->redactArray($details),
                'opened_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // A concurrent detection won the race: the case is already open.
            return null;
        }

        if ($alert) {
            $this->alert($transfer, $kind, $severity);
        }

        return $record;
    }

    /** Close every open case of a kind for a transfer with an operator resolution. Returns how many were closed. */
    public function resolveOpen(PrivateSendTransfer $transfer, ReconciliationKind $kind, string $by, string $code, ?string $note = null, ?string $providerTransferIdFound = null): int
    {
        return PrivateSendReconciliationRecord::query()
            ->where('transfer_id', $transfer->id)->where('kind', $kind->value)
            ->whereIn('status', ['open', 'investigating'])
            ->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolved_by' => mb_substr($by, 0, 64),
                'resolution_code' => mb_substr($code, 0, 48),
                'resolution_note' => $note === null ? null : mb_substr($note, 0, 500),
                'provider_transfer_id_found' => $providerTransferIdFound === null ? null : mb_substr($providerTransferIdFound, 0, 64),
                'updated_at' => now(),
            ]);
    }

    public function alert(PrivateSendTransfer $transfer, ReconciliationKind $kind, string $severity): void
    {
        $context = [
            'transfer_uuid' => (string) $transfer->uuid,
            'asset' => (string) $transfer->asset_code,
            'network' => (string) $transfer->network_code,
            'state' => (string) $transfer->state,
        ];
        try {
            $alerts = app(OperatorAlert::class);
            in_array($severity, ['critical', 'high'], true)
                ? $alerts->critical('private_send.'.$kind->value, $context)
                : $alerts->warning('private_send.'.$kind->value, $context);
        } catch (Throwable $e) {
            Log::error('private send operator alert failed', ['error_class' => $e::class]);
        }
    }
}
