<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use Illuminate\Support\Str;

trait BuildsPrivateSendRows
{
    protected function makeQuoteRow(array $overrides = []): PrivateSendQuote
    {
        $owner = array_key_exists('user_id', $overrides)
            ? []
            : ['access_token_hash' => hash('sha256', Str::random(40))];

        return PrivateSendQuote::create(array_merge([
            'provider' => 'changenow',
            'provider_mode' => 'mock',
            'asset_code' => 'USDT',
            'network_code' => 'TRX',
            'provider_ticker' => 'usdt',
            'provider_network' => 'trx',
            'receive_amount' => '100.000000000000000000',
            'deposit_amount' => '110.013365000000000000',
            'fee_percent' => '10.013365',
            'fee_level' => 'warning',
            'provider_rate_id' => 'rate-test',
            'provider_valid_until' => now()->addMinutes(2),
            'expires_at' => now()->addSeconds(100),
            'status' => 'active',
        ], $owner, $overrides));
    }

    protected function makeTransferRow(PrivateSendQuote $quote, array $overrides = []): PrivateSendTransfer
    {
        return PrivateSendTransfer::create(array_merge([
            'quote_id' => $quote->id,
            'user_id' => $quote->user_id,
            'access_token_hash' => $quote->access_token_hash,
            'provider' => 'changenow',
            'provider_mode' => $quote->provider_mode,
            'asset_code' => $quote->asset_code,
            'network_code' => $quote->network_code,
            'provider_ticker' => $quote->provider_ticker,
            'provider_network' => $quote->provider_network,
            'receive_amount' => '100.000000000000000000',
            'deposit_amount' => '110.013365000000000000',
            'fee_percent' => '10.013365',
            'recipient_address_enc' => 'TRecipientAddressForTestsOnly1a2b',
            'recipient_hash' => hash('sha256', 'recipient'),
            'recipient_last4' => '1a2b',
            'state' => 'create_requested',
            'compliance_decision' => 'cleared',
            'compliance_driver' => 'null',
            'compliance_checked_at' => now(),
            'request_fingerprint' => hash('sha256', 'fp'.Str::random(8)),
        ], $overrides));
    }
}
