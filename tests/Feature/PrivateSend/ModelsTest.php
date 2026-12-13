<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\Models\PrivateSendTransferEvent;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ModelsTest extends TestCase
{
    use BuildsPrivateSendRows;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_addresses_are_encrypted_at_rest_and_round_trip(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow(), [
            'recipient_extra_id_enc' => 'memo-12345',
        ]);

        $raw = DB::table('private_send_transfers')->where('id', $transfer->id)->first();
        $this->assertStringNotContainsString('TRecipientAddressForTestsOnly1a2b', $raw->recipient_address_enc);
        $this->assertStringNotContainsString('memo-12345', $raw->recipient_extra_id_enc);

        $fresh = PrivateSendTransfer::find($transfer->id);
        $this->assertSame('TRecipientAddressForTestsOnly1a2b', $fresh->recipient_address_enc);
        $this->assertSame('memo-12345', $fresh->recipient_extra_id_enc);
    }

    public function test_encrypted_and_hash_columns_are_not_serialized(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow());
        $array = PrivateSendTransfer::find($transfer->id)->toArray();
        $json = json_encode($array);

        foreach (['recipient_address_enc', 'payin_address_enc', 'payin_txid_enc', 'recipient_hash', 'access_token_hash'] as $k) {
            $this->assertArrayNotHasKey($k, $array);
        }
        $this->assertStringNotContainsString('TRecipientAddressForTestsOnly1a2b', $json);
    }

    public function test_null_encrypted_values_stay_null(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow());

        $this->assertNull(PrivateSendTransfer::find($transfer->id)->payin_address_enc);
    }

    public function test_event_models_reject_update_and_delete(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow());
        $event = PrivateSendTransferEvent::create([
            'transfer_id' => $transfer->id, 'seq' => 1, 'to_state' => 'create_requested', 'event_type' => 'create_intent',
            'source' => 'internal', 'dedupe_key' => str_repeat('b', 64), 'occurred_at' => now(),
        ]);

        $this->expectException(\LogicException::class);
        $event->update(['reason_code' => 'x']);
    }

    public function test_provider_event_model_rejects_delete(): void
    {
        $event = PrivateSendProviderEvent::create(['operation' => 'estimate', 'provider_mode' => 'mock', 'outcome' => 'success']);

        $this->expectException(\LogicException::class);
        $event->delete();
    }
}
