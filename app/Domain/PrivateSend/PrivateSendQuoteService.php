<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Money\DecimalString;
use App\Domain\Money\Exceptions\InvalidAmountException;
use App\Domain\PrivateSend\Dto\EstimateRequest;
use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\Providers\PrivateSendProviderResolver;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Reverse quote: the recipient receives exactly receive_amount, the sender deposits what the provider estimates.
 * Fee arithmetic uses decimal strings only (Brick BigDecimal through DecimalString). No float anywhere.
 */
final class PrivateSendQuoteService
{
    public const AMOUNT_SCALE = 8;

    public function __construct(
        private readonly PrivateSendAssetCatalog $catalog,
        private readonly PrivateSendProviderResolver $resolver,
        private readonly PrivateSendCircuitBreaker $breaker,
        private readonly PrivateSendAccessTokenService $tokens,
        private readonly PrivateSendAddressHasher $hasher,
        private readonly PrivateSendCallContext $context,
    ) {}

    /**
     * @return array{quote: PrivateSendQuote, access_token: ?string}
     *
     * @throws PrivateSendRequestException
     */
    public function create(string $asset, string $network, string $receiveAmount, ?User $user, ?string $countryCode, ?string $jurisdictionRef, ?string $ip): array
    {
        $row = $this->catalog->find($asset, $network);
        if ($row === null) {
            throw new PrivateSendRequestException('PRIVATE_SEND_ASSET_UNSUPPORTED', 'This asset is not available for private send.');
        }

        try {
            $receive = DecimalString::parse($receiveAmount, self::AMOUNT_SCALE, false);
        } catch (InvalidAmountException) {
            throw new PrivateSendRequestException('PRIVATE_SEND_AMOUNT_INVALID', 'The amount must be a positive decimal with at most 8 decimal places.');
        }
        if ($receive->isLessThanOrEqualTo(BigDecimal::zero())) {
            throw new PrivateSendRequestException('PRIVATE_SEND_AMOUNT_INVALID', 'The amount must be greater than zero.');
        }
        if ($receive->isLessThan(DecimalString::parse((string) $row['min_receive']))) {
            throw new PrivateSendRequestException('PRIVATE_SEND_AMOUNT_TOO_SMALL', 'The amount is below the minimum for this asset.', 422, ['min_receive' => (string) $row['min_receive']]);
        }
        if ($receive->isGreaterThan(DecimalString::parse((string) $row['max_receive']))) {
            throw new PrivateSendRequestException('PRIVATE_SEND_AMOUNT_TOO_LARGE', 'The amount is above the maximum for this asset.', 422, ['max_receive' => (string) $row['max_receive']]);
        }

        if ($this->breaker->isOpen()) {
            throw PrivateSendErrorMapper::providerUnavailable();
        }

        $provider = $this->resolver->resolve();
        $this->context->clear();
        try {
            $estimate = $provider->estimate(new EstimateRequest((string) $row['ticker'], (string) $row['provider_network'], (string) $receive));
        } catch (ProviderCallException $e) {
            throw PrivateSendErrorMapper::forEstimate($e);
        }

        try {
            $deposit = DecimalString::parse($estimate->fromAmount, null, false);
            $estimatedReceive = DecimalString::parse($estimate->toAmount, null, false);
        } catch (InvalidAmountException) {
            throw PrivateSendErrorMapper::providerUnavailable();
        }
        // The provider must quote the amount we asked for, and the deposit must cover it.
        if ($estimatedReceive->compareTo($receive) !== 0 || $deposit->isLessThan($receive)) {
            throw PrivateSendErrorMapper::providerUnavailable();
        }

        $fee = $deposit->minus($receive);
        $percent = $fee->multipliedBy(100)->dividedBy($receive, 6, RoundingMode::HalfUp);
        $level = $this->level($percent);
        $feeBlock = $this->feeBlock($fee, $percent, $level);
        if ($level === 'block') {
            throw new PrivateSendRequestException('PRIVATE_SEND_FEE_TOO_HIGH', 'The fee for this amount is too high. Try a larger amount.', 422, ['fee' => $feeBlock]);
        }

        $now = CarbonImmutable::now();
        $ttl = max(1, (int) config('private_send.quote.provider_validity_seconds', 120) - (int) config('private_send.quote.safety_margin_seconds', 20));
        $expiresAt = $now->addSeconds($ttl);
        $providerCap = $estimate->validUntil->subSeconds((int) config('private_send.quote.safety_margin_seconds', 20));
        if ($providerCap->lessThan($expiresAt)) {
            $expiresAt = $providerCap;
        }
        if ($expiresAt->lessThanOrEqualTo($now)) {
            throw PrivateSendErrorMapper::providerUnavailable();
        }

        $token = null;
        $owner = ['user_id' => $user?->id];
        if ($user === null) {
            $minted = $this->tokens->mint();
            $token = $minted['token'];
            $owner = ['access_token_hash' => $minted['hash']];
        }

        $quote = PrivateSendQuote::create(array_merge($owner, [
            'provider' => $provider->identifier(),
            'provider_mode' => $provider->mode(),
            'asset_code' => strtoupper((string) $row['code']),
            'network_code' => strtoupper((string) $row['network']),
            'provider_ticker' => (string) $row['ticker'],
            'provider_network' => (string) $row['provider_network'],
            'receive_amount' => (string) $receive,
            'deposit_amount' => (string) $deposit,
            'fee_percent' => (string) $percent,
            'fee_level' => $level,
            'provider_rate_id' => $estimate->rateId,
            'provider_valid_until' => $estimate->validUntil,
            'expires_at' => $expiresAt,
            'warning_message' => $estimate->warningMessage !== null ? mb_substr($estimate->warningMessage, 0, 255) : null,
            'status' => 'active',
            'country_code' => $countryCode,
            'jurisdiction_ref' => $jurisdictionRef,
            'ip_bucket_hash' => $this->ipBucketHash($ip),
        ]))->refresh(); // loads the database-generated uuid and fee_amount

        return ['quote' => $quote, 'access_token' => $token];
    }

    /** ok | warning | block, by the configured thresholds. */
    public function level(BigDecimal $percent): string
    {
        if ($percent->isGreaterThanOrEqualTo(DecimalString::parse((string) config('private_send.quote.fee_block_percent', '15')))) {
            return 'block';
        }
        if ($percent->isGreaterThanOrEqualTo(DecimalString::parse((string) config('private_send.quote.fee_warn_percent', '5')))) {
            return 'warning';
        }

        return 'ok';
    }

    /** @return array<string, string> */
    public function feeBlock(BigDecimal $fee, BigDecimal $percent, string $level): array
    {
        return [
            'amount' => (string) $fee->toScale(self::AMOUNT_SCALE, RoundingMode::Up),
            'percent' => (string) $percent,
            'level' => $level,
            'warn_threshold_percent' => (string) config('private_send.quote.fee_warn_percent', '5'),
            'block_threshold_percent' => (string) config('private_send.quote.fee_block_percent', '15'),
        ];
    }

    public function ipBucketHash(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $bucket = implode('.', array_slice(explode('.', $ip), 0, 3));
        } else {
            $bucket = implode(':', array_slice(explode(':', $ip), 0, 4));
        }

        return $this->hasher->hmac(PrivateSendAddressHasher::CONTEXT_IP, $bucket);
    }
}
