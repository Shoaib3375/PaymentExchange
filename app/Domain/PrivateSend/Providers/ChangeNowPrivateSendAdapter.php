<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\Estimate;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Dto\ProviderCallOutcome;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\PrivateSendCircuitBreaker;
use App\Domain\PrivateSend\PrivateSendFlags;
use App\Domain\PrivateSend\PrivateSendProviderEventRecorder;
use App\Domain\PrivateSend\PrivateSendRedactor;
use App\Services\OperatorAlert;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Real ChangeNOW Private Transfer adapter.
 *
 * - The API key is read at call time from config('providers.changenow.api_key'), sent only in the
 *   x-changenow-api-key header, never in a URL, log or exception.
 * - estimate: GET, up to 2 retries, only for 429, 5xx and timeouts.
 * - create: ONE attempt, never retried. The live-create lock is re-checked here before any request is built.
 * - status: GET on a configurable path (ASSUMED /v2/exchange/by-id for private transfer ids).
 * - Amounts are parsed as decimal strings. JSON numbers for known amount keys are quoted before decoding so no
 *   float ever carries money.
 */
final class ChangeNowPrivateSendAdapter implements PrivateSendProviderInterface
{
    private const AMOUNT_KEYS = ['fromAmount', 'toAmount', 'amountFrom', 'amountTo', 'amountSend', 'amountReceive', 'expectedAmountFrom', 'expectedAmountTo', 'refundAmount'];

    public function __construct(
        private readonly LiveCreateLock $lock,
        private readonly ChangeNowErrorClassifier $classifier,
        private readonly ChangeNowStatusMapper $mapper,
        private readonly PrivateSendCircuitBreaker $breaker,
        private readonly PrivateSendProviderEventRecorder $recorder,
    ) {}

    public function identifier(): string
    {
        return 'changenow';
    }

    public function mode(): string
    {
        return PrivateSendFlags::MODE_LIVE;
    }

    public function estimate(EstimateRequest $request): Estimate
    {
        $retries = max(0, (int) config('private_send.provider.estimate_retries', 2));
        $attempt = 0;

        while (true) {
            $attempt++;
            try {
                return $this->estimateOnce($request);
            } catch (ProviderCallException $e) {
                $retryable = in_array($e->kind, [ProviderErrorKind::RateLimited, ProviderErrorKind::Server, ProviderErrorKind::Timeout], true);
                if (! $retryable || $attempt > $retries) {
                    throw $e;
                }
                $wait = $e->retryAfterSeconds !== null ? min(5, max(1, $e->retryAfterSeconds)) : null;
                $wait === null ? Sleep::usleep(random_int(200_000, 800_000)) : Sleep::sleep($wait);
            }
        }
    }

    public function create(CreateRequest $request): CreateResult
    {
        // Defense in depth: the resolver already checked. Nothing below runs, and no request is built, if locked.
        $this->lock->assertAllows($request->ownerUserId, $request->ownerIsGuest);

        $payload = [
            'currency' => $request->ticker,
            'network' => $request->network,
            'toAmount' => $request->toAmount,
            'address' => $request->address,
            'rateId' => $request->rateId,
        ];
        foreach (['extraId' => $request->extraId, 'refundAddress' => $request->refundAddress, 'refundExtraId' => $request->refundExtraId] as $key => $value) {
            if ($value !== null && $value !== '') {
                $payload[$key] = $value;
            }
        }

        $headers = [];
        if (config('private_send.provider.forward_end_user_ip') === true && $request->endUserIp !== null && $request->endUserIp !== '') {
            $headers['x-forwarded-for'] = $request->endUserIp;
        }

        $known = [$request->address, $request->extraId, $request->refundAddress, $request->refundExtraId, $request->rateId];
        [$response, $started] = $this->send('create', $known, fn (PendingRequest $http) => $http
            ->withHeaders($headers)->asJson()
            ->post((string) config('private_send.provider.create_path'), $payload), $payload);

        $body = $this->decode($response->body());
        $id = $body['id'] ?? null;
        $payin = $body['payinAddress'] ?? null;
        if (! is_string($id) || $id === '' || ! is_string($payin) || $payin === '') {
            $this->fail('create', ProviderErrorKind::Malformed, $response, $started, $known, $payload);
        }

        try {
            $result = new CreateResult(
                providerTransferId: substr($id, 0, 64),
                payinAddress: $payin,
                payinExtraId: is_string($body['payinExtraId'] ?? null) && $body['payinExtraId'] !== '' ? $body['payinExtraId'] : null,
                fromAmount: (string) DecimalString::parse($body['fromAmount'] ?? null, null, false),
                toAmount: (string) DecimalString::parse($body['toAmount'] ?? null, null, false),
            );
        } catch (Throwable) {
            $this->fail('create', ProviderErrorKind::Malformed, $response, $started, $known, $payload);
        }

        $this->breaker->recordSuccess();
        $this->recorder->record(
            new ProviderCallOutcome('create', 'success', $response->status(), ProviderErrorKind::Ok, $this->elapsed($started), null, $this->requestId($response)),
            $payload,
            $response->body(),
            $known,
        );

        return $result;
    }

    public function fetchStatus(string $providerTransferId): StatusSnapshot
    {
        $param = (string) config('private_send.provider.status_id_param', 'id');
        $query = [$param => $providerTransferId];
        [$response, $started, $kind] = $this->send('status', [$providerTransferId], fn (PendingRequest $http) => $http
            ->get((string) config('private_send.provider.status_path'), $query), $query, true);

        if ($kind === ProviderErrorKind::NotFound) {
            return StatusSnapshot::notFound();
        }

        $body = $this->decode($response->body());
        try {
            $snapshot = $this->mapper->map($body);
        } catch (ProviderCallException $e) {
            $this->fail('status', $e->kind, $response, $started, [$providerTransferId], $query);
        }

        $this->breaker->recordSuccess();

        return $snapshot;
    }

    public function validateAddress(string $ticker, string $address): ?bool
    {
        if (config('private_send.provider.validate_with_provider') !== true) {
            return null;
        }

        $query = ['currency' => $ticker, 'address' => $address];
        [$response] = $this->send('validate_address', [$address], fn (PendingRequest $http) => $http
            ->get('/v2/validate/address', $query), $query);

        $body = $this->decode($response->body());

        return is_bool($body['result'] ?? null) ? $body['result'] : null;
    }

    private function estimateOnce(EstimateRequest $request): Estimate
    {
        $query = ['currency' => $request->ticker, 'network' => $request->network, 'toAmount' => $request->toAmount];
        [$response, $started] = $this->send('estimate', [], fn (PendingRequest $http) => $http
            ->get((string) config('private_send.provider.estimate_path'), $query), $query);

        $body = $this->decode($response->body());
        $rateId = $body['rateId'] ?? null;
        $validUntil = $body['validUntil'] ?? null;
        try {
            if (! is_string($rateId) || $rateId === '' || ! is_string($validUntil)) {
                throw new \UnexpectedValueException('missing field');
            }

            $warning = $body['warningMessage'] ?? null;
            $estimate = new Estimate(
                fromAmount: (string) DecimalString::parse($body['fromAmount'] ?? null, null, false),
                toAmount: (string) DecimalString::parse($body['toAmount'] ?? null, null, false),
                rateId: $rateId,
                validUntil: CarbonImmutable::parse($validUntil),
                warningMessage: is_string($warning) && $warning !== '' ? substr((new PrivateSendRedactor)->scrubText($warning), 0, 255) : null,
            );
            $this->breaker->recordSuccess();

            return $estimate;
        } catch (Throwable) {
            $this->fail('estimate', ProviderErrorKind::Malformed, $response, $started, [], $query);
        }
    }

    /**
     * One HTTP call with classification, breaker and event recording on failure. Returns [response, startedAt, kind].
     *
     * @param  list<string|null>  $known
     * @return array{0: Response, 1: int, 2: ProviderErrorKind}
     */
    private function send(string $operation, array $known, callable $call, array $payloadForLog, bool $allowNotFound = false): array
    {
        $key = config('providers.changenow.api_key');
        if (! is_string($key) || $key === '') {
            // Configuration problem: no request is made, nothing about the key is reported.
            throw new ProviderCallException(ProviderErrorKind::Auth, null, null, 'The provider is not configured.');
        }

        $started = hrtime(true);
        $timeoutMs = (int) config("private_send.provider.timeout_ms.{$operation}", config('private_send.provider.timeout_ms.status', 10000));
        $http = Http::withHeaders(['x-changenow-api-key' => $key])
            ->baseUrl(rtrim((string) config('private_send.provider.base_url'), '/'))
            ->connectTimeout((int) config('private_send.provider.connect_timeout_s', 3))
            ->timeout(max(1, intdiv($timeoutMs + 999, 1000)))
            ->acceptJson();

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            $this->breaker->recordFailure(ProviderErrorKind::Timeout);
            $this->recorder->record(
                new ProviderCallOutcome($operation, 'timeout', null, ProviderErrorKind::Timeout, $this->elapsed($started)),
                $payloadForLog, null, $known,
            );
            throw new ProviderCallException(ProviderErrorKind::Timeout, null, null, 'The provider did not answer.');
        }

        $classified = $this->classifier->classify($response->status(), $response->body(), $response->header('Retry-After') ?: null);
        $kind = $classified['kind'];

        if ($kind === ProviderErrorKind::Ok) {
            return [$response, $started, $kind];
        }
        if ($allowNotFound && $kind === ProviderErrorKind::NotFound) {
            $this->recorder->record(
                new ProviderCallOutcome($operation, 'not_found', $response->status(), $kind, $this->elapsed($started), null, $this->requestId($response)),
                $payloadForLog, $response->body(), $known,
            );

            return [$response, $started, $kind];
        }

        $this->breaker->recordFailure($kind);
        $this->alertIfCritical($operation, $kind, $response->status());
        $this->recorder->record(
            new ProviderCallOutcome($operation, $this->outcomeLabel($kind), $response->status(), $kind, $this->elapsed($started), null, $this->requestId($response)),
            $payloadForLog, $response->body(), $known,
        );

        throw new ProviderCallException($kind, $response->status(), $classified['retryAfter'], $this->genericMessage($kind));
    }

    /** @param list<string|null> $known */
    private function fail(string $operation, ProviderErrorKind $kind, Response $response, int $started, array $known, array $loggedRequest): never
    {
        $this->breaker->recordFailure($kind);
        $this->recorder->record(
            new ProviderCallOutcome($operation, 'malformed', $response->status(), $kind, $this->elapsed($started), null, $this->requestId($response)),
            $loggedRequest, $response->body(), $known,
        );

        throw new ProviderCallException($kind, $response->status(), null, $this->genericMessage($kind));
    }

    /** @return array<string, mixed> */
    private function decode(string $body): array
    {
        $quoted = preg_replace(
            '/"('.implode('|', self::AMOUNT_KEYS).')"\s*:\s*(-?\d+(?:\.\d+)?)(?=\s*[,}])/',
            '"$1":"$2"',
            $body
        ) ?? $body;
        $decoded = json_decode($quoted, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function alertIfCritical(string $operation, ProviderErrorKind $kind, int $status): void
    {
        if (in_array($kind, [ProviderErrorKind::Auth, ProviderErrorKind::Forbidden, ProviderErrorKind::PathError], true)) {
            try {
                app(OperatorAlert::class)->critical('private_send.provider_'.$kind->value, ['operation' => $operation, 'http_status' => $status]);
            } catch (Throwable) {
                // Alerting must never break the call path.
            }
        }
    }

    private function outcomeLabel(ProviderErrorKind $kind): string
    {
        return match ($kind) {
            ProviderErrorKind::RateLimited => 'rate_limited',
            ProviderErrorKind::NotFound => 'not_found',
            ProviderErrorKind::Malformed => 'malformed',
            ProviderErrorKind::Server, ProviderErrorKind::Timeout, ProviderErrorKind::PathError => 'unknown',
            default => 'definitive_error',
        };
    }

    private function genericMessage(ProviderErrorKind $kind): string
    {
        return match ($kind) {
            ProviderErrorKind::Auth, ProviderErrorKind::Forbidden, ProviderErrorKind::PathError => 'The provider is unavailable.',
            ProviderErrorKind::RateLimited => 'The provider is rate limiting requests.',
            ProviderErrorKind::Server, ProviderErrorKind::Timeout => 'The provider did not answer.',
            ProviderErrorKind::Malformed => 'The provider answer could not be understood.',
            default => 'The provider refused the request.',
        };
    }

    private function elapsed(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1_000_000);
    }

    private function requestId(Response $response): ?string
    {
        $id = $response->header('X-Request-ID') ?: $response->header('x-request-id');

        return is_string($id) && $id !== '' ? substr($id, 0, 64) : null;
    }
}
