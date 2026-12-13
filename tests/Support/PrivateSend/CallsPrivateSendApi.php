<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

use Illuminate\Testing\TestResponse;

/** Thin helpers for the Private Send HTTP API. Test addresses are well-formed but belong to nobody. */
trait CallsPrivateSendApi
{
    protected const API = '/api/v1/private-send';

    /** A syntactically valid Tron address ending in "a" (the mock treats that as the "waiting" scenario). */
    protected const TRON_RECIPIENT = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa';

    protected const TRON_REFUND = 'TJRabPrwbZy45sbavfcjinPJC18kjpRTvb';

    protected function quote(string $receive = '100.00', string $asset = 'USDT', string $network = 'TRX', array $headers = []): TestResponse
    {
        return $this->postJson(self::API.'/quote', ['asset' => $asset, 'network' => $network, 'receive_amount' => $receive], $headers);
    }

    /** @param array<string, mixed> $overrides */
    protected function transferBody(string $quoteId, array $overrides = []): array
    {
        return array_merge([
            'quote_id' => $quoteId,
            'recipient_address' => self::TRON_RECIPIENT,
            'acknowledge_terms' => true,
        ], $overrides);
    }

    protected function createTransfer(string $quoteId, array $overrides = [], array $headers = []): TestResponse
    {
        return $this->postJson(self::API.'/transfers', $this->transferBody($quoteId, $overrides), $headers);
    }
}
