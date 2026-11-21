<?php

namespace App\Domain\Money\Fx;

use App\Domain\Money\AssetId;
use App\Domain\Money\Money;
use App\Domain\Money\RoundingAdjustment;
use App\Domain\Money\RoundingMode;
use App\Models\RateSnapshot;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Persists and rehydrates rate snapshots (FE-M01, AT-M01-04).
 *
 * Standalone service. Nothing in the existing exchange, quote, order or guest code
 * calls it, and it creates no link on existing tables. Wiring it into execution
 * needs separate owner approval. toQuote() rebuilds the quote only from stored
 * values; it never reads a current rate.
 */
final class RateSnapshotRecorder
{
    /**
     * Insert a snapshot. With an idempotency key, a repeated call returns the first row.
     *
     * @param array<string, mixed>|null $payload non-sensitive provider context
     */
    public function record(
        CustomerQuote $quote,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?string $idempotencyKey = null,
        ?array $payload = null,
    ): RateSnapshot {
        $rate = $quote->rate;
        $now = now();

        $row = [
            'idempotency_key' => $idempotencyKey,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'base_asset_key' => $rate->base->key,
            'base_decimals' => $rate->base->decimals,
            'quote_asset_key' => $rate->quote->key,
            'quote_decimals' => $rate->quote->decimals,
            'direction' => $quote->direction->value,
            'bid' => (string) $rate->bid,
            'ask' => (string) $rate->ask,
            'mid' => (string) $rate->mid,
            'provider_rate' => $rate->providerRate === null ? null : (string) $rate->providerRate,
            'customer_rate' => $quote->customerRate(),
            'spread_bps' => $rate->spreadBps(),
            'base_amount' => $quote->baseAmount->toString(),
            'quote_amount' => $quote->quoteAmount->toString(),
            'exact_quote_amount' => $quote->rounding->exact->toExactString(),
            'fee_amount' => $quote->fee->toString(),
            'rounding_mode' => $quote->rounding->mode->value,
            'rounding_operation' => $quote->rounding->operation,
            'source' => $rate->source,
            'source_observed_at' => self::utc($rate->observedAt),
            'quoted_at' => self::utc($quote->quotedAt),
            'expires_at' => self::utc($quote->expiresAt),
            'pricing_version' => $quote->pricingVersion,
            'payload' => $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ];

        if ($idempotencyKey === null) {
            return RateSnapshot::query()->findOrFail(DB::table('rate_snapshots')->insertGetId($row));
        }

        DB::table('rate_snapshots')->insertOrIgnore($row);

        return RateSnapshot::query()->where('idempotency_key', $idempotencyKey)->firstOrFail();
    }

    /**
     * Rebuild the quote from stored values only. Never reads a current rate.
     */
    public function toQuote(RateSnapshot $snapshot): CustomerQuote
    {
        $base = AssetId::of($snapshot->base_asset_key, (int) $snapshot->base_decimals);
        $quoteAsset = AssetId::of($snapshot->quote_asset_key, (int) $snapshot->quote_decimals);
        $tz = new DateTimeZone('UTC');

        $rate = Rate::of(
            $base,
            $quoteAsset,
            self::dec($snapshot->bid),
            self::dec($snapshot->ask),
            $snapshot->source,
            new DateTimeImmutable((string) $snapshot->source_observed_at, $tz),
            self::dec($snapshot->mid),
            $snapshot->provider_rate === null ? null : self::dec($snapshot->provider_rate),
        );

        $quoteAmount = Money::of($quoteAsset, self::dec($snapshot->quote_amount, $quoteAsset->decimals));
        $exact = Money::ofExact($quoteAsset, self::dec($snapshot->exact_quote_amount));
        $adjustment = new RoundingAdjustment(
            $snapshot->rounding_operation,
            RoundingMode::from($snapshot->rounding_mode),
            $exact,
            $quoteAmount,
            $exact->subtract($quoteAmount),
        );

        return new CustomerQuote(
            $rate,
            Direction::from($snapshot->direction),
            Money::of($base, self::dec($snapshot->base_amount, $base->decimals)),
            $quoteAmount,
            Money::of($quoteAsset, self::dec($snapshot->fee_amount, $quoteAsset->decimals)),
            $adjustment,
            new DateTimeImmutable((string) $snapshot->quoted_at, $tz),
            new DateTimeImmutable((string) $snapshot->expires_at, $tz),
            $snapshot->pricing_version,
        );
    }

    private static function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /**
     * PostgreSQL returns numeric as written; drop only trailing zeros beyond $minScale
     * so the canonical-string parser accepts the value.
     */
    private static function dec(string $value, int $minScale = 0): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }
        $trimmed = rtrim($value, '0');
        $scale = strlen($trimmed) - strpos($trimmed, '.') - 1;
        if ($scale < $minScale) {
            $trimmed .= str_repeat('0', $minScale - $scale);
        }

        return rtrim($trimmed, '.');
    }
}
