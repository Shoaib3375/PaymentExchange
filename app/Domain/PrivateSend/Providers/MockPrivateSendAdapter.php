<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Providers;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Dto\CreateResult;
use App\Domain\PrivateSend\Dto\Estimate;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Dto\StatusSnapshot;
use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\PrivateSendFlags;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Deterministic fixture adapter. It never touches the Http facade, so no request can leave the process.
 *
 * Scenarios (documented here because they are test controls, not provider behavior):
 *  - create: a toAmount whose last two digits are "13" simulates a timeout (outcome unknown),
 *            "14" simulates a definitive invalid recipient refusal.
 *  - status: the last character of the provider id selects the answer:
 *            a waiting, b confirming, c exchanging, d verifying, e sending, f finished,
 *            0 failed, 1 refunded, 2 an unknown status string, 3 not found. Anything else waits.
 *    The id's last character is taken from the recipient address' last character when it is one of those.
 * Fee model: deposit = receive * 1.0101 rounded up at 8 places (about 1.01 percent), same as the observed large-amount cost.
 */
final class MockPrivateSendAdapter implements PrivateSendProviderInterface
{
    private const STATUS_BY_SUFFIX = [
        'a' => ['waiting', NormalizedProviderStatus::Awaiting],
        'b' => ['confirming', NormalizedProviderStatus::Confirming],
        'c' => ['exchanging', NormalizedProviderStatus::Exchanging],
        'd' => ['verifying', NormalizedProviderStatus::Verifying],
        'e' => ['sending', NormalizedProviderStatus::Sending],
        'f' => ['finished', NormalizedProviderStatus::Finished],
        '0' => ['failed', NormalizedProviderStatus::Failed],
        '1' => ['refunded', NormalizedProviderStatus::Refunded],
        '2' => ['weird_status', NormalizedProviderStatus::Unmapped],
    ];

    public function identifier(): string
    {
        return 'changenow';
    }

    public function mode(): string
    {
        return PrivateSendFlags::MODE_MOCK;
    }

    public function estimate(EstimateRequest $request): Estimate
    {
        $to = DecimalString::parse($request->toAmount, null, false);
        $from = $to->multipliedBy('1.0101')->toScale(8, RoundingMode::Up);
        $validUntil = CarbonImmutable::now()->addSeconds(120);

        return new Estimate(
            fromAmount: (string) $from,
            toAmount: (string) $to,
            rateId: base64_encode('mock|'.$request->ticker.'|'.$request->network.'|'.$request->toAmount.'|'.$validUntil->getTimestamp()),
            validUntil: $validUntil,
            warningMessage: null,
        );
    }

    public function create(CreateRequest $request): CreateResult
    {
        $tail = substr($request->toAmount, -2);
        if ($tail === '13') {
            throw new ProviderCallException(ProviderErrorKind::Timeout, null, null, 'The provider did not answer.');
        }
        if ($tail === '14') {
            throw new ProviderCallException(ProviderErrorKind::RecipientInvalid, 400, null, 'The provider refused the recipient address.');
        }

        $suffix = strtolower(substr($request->address, -1));
        $suffix = array_key_exists($suffix, self::STATUS_BY_SUFFIX) || $suffix === '3' ? $suffix : 'a';
        $seed = hash('sha256', $request->address.'|'.$request->rateId.'|'.$request->toAmount);
        $to = DecimalString::parse($request->toAmount, null, false);

        return new CreateResult(
            providerTransferId: 'mk'.substr($seed, 0, 11).$suffix,
            payinAddress: 'MOCK'.substr($seed, 12, 30),
            payinExtraId: null,
            fromAmount: (string) $to->multipliedBy('1.0101')->toScale(8, RoundingMode::Up),
            toAmount: (string) $to,
        );
    }

    public function fetchStatus(string $providerTransferId): StatusSnapshot
    {
        $suffix = substr($providerTransferId, -1);
        if ($suffix === '3') {
            return StatusSnapshot::notFound();
        }
        [$raw, $normalized] = self::STATUS_BY_SUFFIX[$suffix] ?? ['waiting', NormalizedProviderStatus::Awaiting];

        return new StatusSnapshot(
            found: true,
            status: $normalized,
            rawStatus: $raw,
            payoutHash: $normalized === NormalizedProviderStatus::Finished ? 'mock-payout-'.substr(hash('sha256', $providerTransferId), 0, 16) : null,
        );
    }

    public function validateAddress(string $ticker, string $address): ?bool
    {
        return null;
    }
}
