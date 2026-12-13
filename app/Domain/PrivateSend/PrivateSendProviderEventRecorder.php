<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Dto\ProviderCallOutcome;
use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one redacted row to private_send_provider_events. Request and response go through the redactor, the raw
 * body is kept only as a keyed HMAC. A failure to write never breaks the money flow: it logs a class name only.
 */
final class PrivateSendProviderEventRecorder
{
    public function __construct(
        private readonly PrivateSendCallContext $context,
        private readonly PrivateSendAddressHasher $hasher,
    ) {}

    /**
     * @param  array<string, mixed>|null  $request  request parameters (addresses allowed, they are redacted here)
     * @param  list<string|null>  $knownValues  in-flight recipient, refund and memo values to scrub from text
     */
    public function record(ProviderCallOutcome $outcome, ?array $request = null, ?string $rawBody = null, array $knownValues = []): void
    {
        try {
            $redactor = new PrivateSendRedactor($knownValues, $this->hasher);

            $response = null;
            if ($rawBody !== null && $rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                $response = is_array($decoded)
                    ? $redactor->redactArray($decoded)
                    : ['body' => $redactor->scrubText(substr($rawBody, 0, 200))];
            }

            PrivateSendProviderEvent::create([
                'transfer_id' => $this->context->transferId,
                'quote_id' => $this->context->quoteId,
                'operation' => $outcome->operation,
                'provider_mode' => PrivateSendFlags::mode(),
                'http_status' => $outcome->httpStatus,
                'outcome' => $outcome->outcome,
                'error_kind' => $outcome->errorKind?->value,
                'latency_ms' => $outcome->latencyMs,
                'provider_status_raw' => $outcome->providerStatusRaw,
                'redacted_request' => $request === null ? null : $redactor->redactArray($request),
                'redacted_response' => $response,
                'response_hmac' => $rawBody === null ? null : $this->hasher->hmac(PrivateSendAddressHasher::CONTEXT_RESPONSE, $rawBody),
                'request_id' => $outcome->requestId,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::error('private send provider event could not be recorded', ['error_class' => $e::class]);
        }
    }
}
