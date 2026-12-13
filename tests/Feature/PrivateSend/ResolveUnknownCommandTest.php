<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\LoadsFixtures;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ResolveUnknownCommandTest extends TestCase
{
    use BuildsPrivateSendRows;
    use EnablesPrivateSend;
    use LoadsFixtures;
    use PreventsRealHttp;

    private const PAYIN = 'TPayinFromProviderAnswerOnly12345678';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend();
    }

    private function unknown(string $state = 'create_unknown'): PrivateSendTransfer
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow(['provider_mode' => 'live']), [
            'provider_mode' => 'live', 'state' => $state,
        ])->refresh();
        app(PrivateSendReconciliationService::class)->open($transfer, ReconciliationKind::CreateUnknown, 'critical', ['reason' => 'test'], false);

        return $transfer;
    }

    /** @param array<string, mixed> $args */
    private function resolve(array $args): array
    {
        $code = Artisan::call('private-send:resolve-unknown', $args);

        return [$code, Artisan::output()];
    }

    private function answer(array $o = []): array
    {
        return array_merge([
            'id' => 'pt-found-0001', 'status' => 'waiting', 'payinAddress' => self::PAYIN,
            'amountFrom' => '110.013365', 'amountTo' => '100',
        ], $o);
    }

    public function test_exactly_one_of_the_two_options_is_required(): void
    {
        $t = $this->unknown();

        [$none] = $this->resolve(['uuid' => $t->uuid, '--reason' => 'confirmed_by_support']);
        [$both] = $this->resolve(['uuid' => $t->uuid, '--reason' => 'confirmed_by_support', '--found-provider-id' => 'pt-found-0001', '--not-created' => true]);

        $this->assertSame(1, $none);
        $this->assertSame(1, $both);
        $this->assertSame('create_unknown', $t->refresh()->state);
    }

    public function test_a_valid_reason_code_is_required(): void
    {
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--not-created' => true, '--reason' => 'Bad Reason!']);
        [$missing] = $this->resolve(['uuid' => $t->uuid, '--not-created' => true]);

        $this->assertSame(1, $code);
        $this->assertSame(1, $missing);
        $this->assertSame('create_unknown', $t->refresh()->state);
    }

    public function test_any_other_state_is_refused(): void
    {
        $t = $this->makeTransferRow($this->makeQuoteRow(), ['state' => 'create_requested'])->refresh();

        [$code, $out] = $this->resolve(['uuid' => $t->uuid, '--not-created' => true, '--reason' => 'confirmed_by_support']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Only create_unknown', $out);
        $this->assertSame('create_requested', $t->refresh()->state);
    }

    public function test_an_unknown_uuid_is_refused(): void
    {
        [$code] = $this->resolve(['uuid' => '00000000-0000-4000-8000-000000000000', '--not-created' => true, '--reason' => 'confirmed_by_support']);

        $this->assertSame(1, $code);
    }

    public function test_not_created_fails_the_transfer_and_closes_the_case_with_an_operator_event(): void
    {
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--not-created' => true, '--reason' => 'confirmed_by_support', '--operator' => 'alice']);

        $this->assertSame(0, $code);
        $this->assertSame('create_failed', $t->refresh()->state);
        $case = PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->firstOrFail();
        $this->assertSame('resolved', $case->status);
        $this->assertSame('operator:alice', $case->resolved_by);
        $this->assertSame('confirmed_by_support', $case->resolution_code);
        $event = $t->events()->latest('seq')->firstOrFail();
        $this->assertSame('operator', $event->source);
        $this->assertSame('operator:alice', $event->actor);
        $this->assertSame('operator_resolution', $event->event_type);
        $this->assertSame('create_failed', $event->to_state);
    }

    public function test_found_copies_the_pay_in_from_the_provider_answer_and_never_prints_an_address(): void
    {
        $this->fakeHttp(['*' => Http::response($this->answer(), 200)]);
        $t = $this->unknown();

        [$code, $out] = $this->resolve(['uuid' => $t->uuid, '--found-provider-id' => 'pt-found-0001', '--reason' => 'found_by_support', '--operator' => 'bob']);

        $this->assertSame(0, $code);
        $t->refresh();
        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertSame('pt-found-0001', $t->provider_transfer_id);
        $this->assertSame(self::PAYIN, $t->payin_address_enc);
        $this->assertNotNull($t->payin_address_hash);
        $this->assertNotNull($t->deposit_deadline_at);
        $this->assertStringNotContainsString(self::PAYIN, $out);
        $this->assertStringNotContainsString('TRecipientAddressForTestsOnly', $out);
        $case = PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->firstOrFail();
        $this->assertSame('resolved', $case->status);
        $this->assertSame('pt-found-0001', $case->provider_transfer_id_found);
        $this->assertSame('operator:bob', $t->events()->latest('seq')->value('actor'));
        Http::assertSent(fn ($r) => $r->method() === 'GET' && ! str_contains($r->url(), 'test-key-not-real'));
    }

    public function test_found_with_amounts_that_differ_from_the_quote_changes_nothing(): void
    {
        $this->fakeHttp(['*' => Http::response($this->answer(['amountFrom' => '150']), 200)]);
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--found-provider-id' => 'pt-found-0001', '--reason' => 'found_by_support']);

        $this->assertSame(1, $code);
        $this->assertSame('create_unknown', $t->refresh()->state);
        $this->assertSame('open', PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->value('status'));
    }

    public function test_found_when_the_provider_does_not_know_the_id_changes_nothing(): void
    {
        $this->fakeHttp(['*' => Http::response($this->fixture('status_400_not_found.json'), 400)]);
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--found-provider-id' => 'pt-missing-0001', '--reason' => 'found_by_support']);

        $this->assertSame(1, $code);
        $this->assertSame('create_unknown', $t->refresh()->state);
    }

    public function test_found_without_a_pay_in_address_in_the_answer_is_refused(): void
    {
        $this->fakeHttp(['*' => Http::response($this->answer(['payinAddress' => null]), 200)]);
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--found-provider-id' => 'pt-found-0001', '--reason' => 'found_by_support']);

        $this->assertSame(1, $code);
        $this->assertSame('create_unknown', $t->refresh()->state);
        $this->assertNull($t->provider_transfer_id);
    }

    public function test_a_provider_id_that_belongs_to_another_transfer_is_refused(): void
    {
        $this->fakeHttp(['*' => Http::response($this->answer(), 200)]);
        $other = $this->makeTransferRow($this->makeQuoteRow(['provider_mode' => 'live']), [
            'provider_mode' => 'live', 'state' => 'awaiting_deposit', 'provider_transfer_id' => 'pt-found-0001',
            'payin_address_enc' => 'TOther', 'payin_address_hash' => hash('sha256', 'other'),
        ]);
        $t = $this->unknown();

        [$code] = $this->resolve(['uuid' => $t->uuid, '--found-provider-id' => 'pt-found-0001', '--reason' => 'found_by_support']);

        $this->assertSame(1, $code);
        $this->assertSame('create_unknown', $t->refresh()->state);
        $this->assertSame('awaiting_deposit', $other->refresh()->state);
    }
}
