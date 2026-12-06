<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\StubsLiveProviders;

/**
 * Shared helpers for the guest-exchange regression group. Test code only: it drives the existing
 * public guest endpoints (no auth) with stubbed provider adapters. No production code is touched.
 */
trait GuestFlowHelpers
{
    use StubsLiveProviders;

    protected const GUEST_DEST = 'TGuestDestinationAddress1234567890';

    /**
     * Tables that wallet hardening, governance and fintech work write to. A guest flow must leave
     * every one of them unchanged.
     */
    protected const NON_GUEST_TABLES = [
        'users', 'kyc_documents', 'approval_requests', 'wallets', 'wallet_transactions', 'wallet_holds',
        'financial_workflows', 'journal_entries', 'ledger_postings', 'reconciliation_cases', 'permission_changes',
    ];

    protected function bootGuestFlow(): void
    {
        Http::preventStrayRequests();
        Cache::flush();
        RateLimiter::clear('guest-order');
        $this->allowAllJurisdictions();
    }

    protected function liveProviders(array $providers = ['changenow' => '98.00', 'simpleswap' => '99.50'], array $limits = []): void
    {
        $this->setUpLivePairWithProviders($providers, $limits);
    }

    protected function guestQuote(string $provider = 'changenow', string $amount = '100'): array
    {
        $this->flushHeaders();

        return $this->postJson('/api/v1/quotes', [
            'sell_asset' => 'USDT', 'buy_asset' => 'USDC', 'sell_amount' => $amount, 'provider' => $provider,
        ])->assertStatus(201)->json();
    }

    protected function guestCreate(string $quoteId, array $extra = [])
    {
        $this->flushHeaders();

        return $this->postJson('/api/v1/guest/orders', array_merge([
            'quote_id' => $quoteId, 'destination_address' => self::GUEST_DEST,
        ], $extra));
    }

    /** Full unauthenticated guest flow: quote then order. Returns the create response body. */
    protected function guestOrder(string $provider = 'changenow', string $amount = '100'): array
    {
        $q = $this->guestQuote($provider, $amount);

        return $this->guestCreate($q['quote_id'])->assertStatus(201)->json();
    }

    /** Every fintech flag ON, governance maximally strict. Config only; nothing is persisted. */
    protected function enableAllFintechFlags(): void
    {
        config([
            'fintech.governance.enforce'                    => true,
            'fintech.governance.step_up.enabled'            => true,
            'fintech.governance.large_withdrawal_threshold' => 1,
            'fintech.wallet.holds_enabled'                  => true,
            'fintech.ledger.enabled'                        => true,
            'fintech.audit.enabled'                         => true,
            'fintech.reconciliation.enabled'                => true,
            'fintech.investigation.enabled'                 => true,
        ]);
    }

    /** @param list<string> $tables @return array<string,int> */
    protected function countTables(array $tables): array
    {
        $out = [];
        foreach ($tables as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    /** Content fingerprint of every guest-owned row (guest orders, their events, legacy guest rows). */
    protected function guestFingerprint(): string
    {
        $orders = DB::table('orders')->whereNull('user_id')->orderBy('id')->get();
        $ids    = $orders->pluck('id')->all();

        return md5(json_encode([
            $orders,
            DB::table('order_events')->whereIn('order_id', $ids)->orderBy('id')->get(),
            DB::table('quotes')->whereNull('user_id')->orderBy('id')->get(),
            DB::table('guest_exchanges')->orderBy('id')->get(),
            DB::table('exchange_requests')->whereNotNull('guest_exchange_id')->orderBy('id')->get(),
        ]));
    }
}
