<?php

namespace App\Http\Resources;

use App\Models\LiquidityProvider;
use App\Services\GuestLimitService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API representation of a Quote.
 *
 * Matches the response shape specified in 11_api_contracts.md:
 *   quote_id, sell_asset, buy_asset, sell_amount, receive_amount, fee, expires_at
 *
 * Extended with cost components for full transparency.
 */
class QuoteResource extends JsonResource
{
    private ?string $guestAmountCache = null;
    /** @var array<string, LiquidityProvider>|null */
    private ?array $guestProviderCache = null;

    public function toArray(Request $request): array
    {
        $isAdmin = $request->user()?->is_admin;

        return [
            // Public-facing UUID (not the integer PK)
            'quote_id'        => $this->uuid,
            // User (admin only)
            'user' => $this->when($isAdmin && $this->relationLoaded('user'), fn () => [
                'id'    => $this->user?->id,
                'name'  => $this->user?->name,
                'email' => $this->user?->email,
            ]),

            // Asset pair
            'sell_asset'      => $this->sellCurrency?->code,
            'buy_asset'       => $this->buyCurrency?->code,

            // Network selection
            'sell_network'    => $this->sellNetwork?->identifier,
            'buy_network'     => $this->buyNetwork?->identifier,

            // Amounts
            'sell_amount'     => $this->sell_amount,
            'receive_amount'  => $this->buy_amount,
            'fee'             => $this->fee_amount,
            'fee_percent'     => $this->fee_percent,
            'platform_fee'    => $this->platform_fee ?? '0.00000000',
            'rate'            => $this->rate,

            // Cost breakdown (transparent pricing per 01_business_model.md)
            'network_cost'    => $this->network_cost,

            // Provider fields (null until Step 4)
            'provider_quote_id'            => $this->when($isAdmin, $this->provider_quote_id),

            // Selected provider (shown to all users — transparency, not a secret)
            'selected_provider_identifier' => $this->selected_provider_identifier,

            // All providers that were queried (shown to authenticated users for transparency)
            'providers_tried' => $this->providers_tried ?? [],

            // Provider comparison snapshot (authenticated users — breakdown by provider)
            'provider_quotes_snapshot' => $this->when(
                $request->user('sanctum') !== null,
                fn () => $this->provider_quotes_snapshot ?? []
            ),

            // Sanitized public provider comparison (guests and users), best first
            'provider_quotes' => $this->publicProviderQuotes(),
            // Guest cap info (null for logged-in users' quotes)
            'guest_limit_usd' => $this->guestLimitUsd(),
            'amount_usd'      => $this->guestAmountUsd(),

            // Lifecycle
            'status'          => $this->status,
            'expires_at'      => $this->expires_at?->toIso8601String(),
            'seconds_until_expiry' => $this->secondsUntilExpiry(),
            'accepted_at'     => $this->accepted_at?->toIso8601String(),

            // Audit fields (admin only)
            'pricing_version' => $this->when($isAdmin, $this->pricing_version),
            'created_at'      => $this->when($isAdmin, $this->created_at?->toIso8601String()),
        ];
    }

    /**
     * Public view of the per-provider snapshot: no provider_quote_id, no raw data.
     *
     * @return list<array<string,mixed>>
     */
    private function publicProviderQuotes(): array
    {
        $snapshot = $this->provider_quotes_snapshot ?? [];
        $sell     = (string) $this->sell_amount;
        $rows     = [];

        foreach ($snapshot as $ident => $entry) {
            $receive = (string) ($entry['customer_output'] ?? $entry['buy_amount'] ?? '0');

            $rows[] = [
                'provider'       => $ident,
                'name'           => $entry['name'] ?? $ident,
                'logo_url'       => $entry['logo_url'] ?? null,
                'status'         => 'ok',
                'reason'         => null,
                'receive_amount' => $receive,
                'rate'           => is_numeric($sell) && bccomp($sell, '0', 8) > 0
                    ? bcdiv($receive, $sell, 8)
                    : '0.00000000',
                'provider_fee'   => (string) ($entry['provider_fee'] ?? '0'),
                'network_fee'    => (string) ($entry['network_cost'] ?? '0'),
                'rate_type'      => $entry['rate_type'] ?? 'floating',
                'eta_minutes'    => $entry['eta_minutes'] ?? null,
                'min_amount'     => $entry['min_amount'] ?? null,
                'max_amount'     => $entry['max_amount'] ?? null,
                'is_selected'    => $ident === $this->selected_provider_identifier,
                'is_best'        => false,
                'guest_limit_usd' => $this->isGuestView()
                    ? app(GuestLimitService::class)->limitUsd($this->guestProviders()[$ident] ?? null)
                    : null,
                'amount_usd'     => $this->guestAmountUsd(),
            ];
        }

        usort($rows, fn (array $a, array $b) => bccomp($b['receive_amount'], $a['receive_amount'], 8));

        if ($rows !== []) {
            $rows[0]['is_best'] = true;
        }

        return $rows;
    }

    /** Guest cap fields are only computed for ownerless (guest) quotes, never for admin views. */
    private function isGuestView(): bool
    {
        return $this->user_id === null && ! request()->user()?->is_admin;
    }

    private function guestAmountUsd(): ?string
    {
        if (! $this->isGuestView()) {
            return null;
        }

        return $this->guestAmountCache ??= app(GuestLimitService::class)->amountUsd($this->resource);
    }

    private function guestLimitUsd(): ?string
    {
        if (! $this->isGuestView()) {
            return null;
        }

        $provider = $this->guestProviders()[$this->selected_provider_identifier] ?? null;

        return app(GuestLimitService::class)->limitUsd($provider);
    }

    /** @return array<string, LiquidityProvider> keyed by identifier */
    private function guestProviders(): array
    {
        if ($this->guestProviderCache === null) {
            $idents = array_keys($this->provider_quotes_snapshot ?? []);
            if ($this->selected_provider_identifier) {
                $idents[] = $this->selected_provider_identifier;
            }
            $this->guestProviderCache = LiquidityProvider::whereIn('identifier', $idents)->get()->keyBy('identifier')->all();
        }

        return $this->guestProviderCache;
    }}
