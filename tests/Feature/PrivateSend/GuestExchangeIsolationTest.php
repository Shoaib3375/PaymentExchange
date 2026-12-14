<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Contracts\PrivateSendProviderInterface;
use App\Domain\PrivateSend\Jobs\PollPrivateSendTransfers;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendStatusSynchronizer;
use App\Exchange\ProviderAdapterFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\Support\PrivateSend\CallsPrivateSendApi;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

/**
 * Proposal 11.3 item 3. A full Private Send cycle (quote, create, poll to completion) must not write to any
 * Guest Exchange or shared exchange table, must not touch the shared provider rows, and must not be reachable from
 * the guest order API. Guest Exchange source files must not reference the new module.
 */
#[Group('private-send')]
class GuestExchangeIsolationTest extends TestCase
{
    use CallsPrivateSendApi;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    private const SHARED_TABLES = [
        'orders', 'quotes', 'order_events', 'provider_executions', 'provider_api_logs', 'webhook_events',
        'outbox_events', 'guest_exchanges', 'wallet_ledger_entries', 'ledger_entries', 'ledger_transactions',
        'reconciliation_cases',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $out = [];
        foreach (self::SHARED_TABLES as $table) {
            if (Schema::hasTable($table)) {
                $out[$table] = DB::table($table)->count();
            }
        }

        return $out;
    }

    public function test_a_full_cycle_leaves_every_shared_table_and_provider_row_untouched(): void
    {
        $provider = $this->makeOrGetTestProvider();
        $providers = DB::table('liquidity_providers')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $before = $this->counts();
        $this->assertArrayHasKey('orders', $before);
        $this->assertArrayHasKey('quotes', $before);
        $this->assertArrayHasKey('outbox_events', $before);

        $this->enablePrivateSend();
        $this->allowPrivateSendIn('US');
        Sanctum::actingAs($this->makeUser(['country' => 'US']));

        $quoteId = (string) $this->quote()->assertCreated()->json('id');
        $transferId = (string) $this->createTransfer($quoteId)->assertCreated()->json('id');
        $transfer = PrivateSendTransfer::query()->where('uuid', $transferId)->firstOrFail();
        // Drive it to completion through the real synchronizer (mock status: suffix f is finished).
        $transfer->forceFill(['provider_transfer_id' => substr((string) $transfer->provider_transfer_id, 0, -1).'f', 'next_sync_at' => now()->subSecond()])->save();
        Queue::fake();
        $this->assertContains($transfer->id, (new PollPrivateSendTransfers)->handle());
        app(PrivateSendStatusSynchronizer::class)->sync($transfer->refresh());
        $this->assertSame('completed', $transfer->refresh()->state);

        $this->assertSame($before, $this->counts(), 'a Private Send cycle wrote to a shared table');
        $this->assertSame($providers, DB::table('liquidity_providers')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'liquidity_providers changed');
        $this->assertNotNull($provider->id);
    }

    public function test_a_private_send_quote_id_is_not_accepted_by_the_guest_order_api(): void
    {
        $this->enablePrivateSend(['private_send.guests_enabled' => true]);
        $this->allowPrivateSendIn('US');
        $this->trustCountryHeader();
        $quote = $this->quote('100.00', 'USDT', 'TRX', ['CF-IPCountry' => 'US'])->assertCreated();
        $ordersBefore = DB::table('orders')->count();

        $res = $this->postJson('/api/v1/guest/orders', [
            'quote_id' => $quote->json('id'),
            'destination_address' => self::TRON_RECIPIENT,
        ], ['CF-IPCountry' => 'US']);

        $this->assertContains($res->status(), [403, 404, 422], 'the guest order API must refuse a Private Send quote id');
        $this->assertNotSame(201, $res->status());
        $this->assertSame($ordersBefore, DB::table('orders')->count());
    }

    public function test_a_private_send_guest_token_does_not_read_a_guest_exchange_order(): void
    {
        $this->enablePrivateSend(['private_send.guests_enabled' => true]);

        $this->getJson('/api/v1/guest/orders/00000000-0000-4000-8000-000000000000', ['X-Guest-Token' => str_repeat('a', 40)])
            ->assertNotFound();
    }

    public function test_the_provider_adapter_map_is_unchanged(): void
    {
        $this->enablePrivateSend();
        $adapters = (new ReflectionClass(ProviderAdapterFactory::class))->getReflectionConstant('ADAPTERS')->getValue();

        $this->assertSame(['sandbox', 'changenow', 'changelly', 'simpleswap', 'fixedfloat'], array_keys($adapters));
        foreach ($adapters as $class) {
            $this->assertStringNotContainsString('PrivateSend', $class);
        }
    }

    public function test_the_private_send_provider_does_not_bind_into_shared_exchange_services(): void
    {
        $this->enablePrivateSend();

        $this->assertFalse($this->app->bound(PrivateSendProviderInterface::class), 'no global binding of the provider port');
        $this->assertSame('mock', config('private_send.mode'));
    }

    public function test_guest_exchange_source_never_references_private_send(): void
    {
        $roots = [
            'app/Http/Controllers/Api/Guest', 'app/Exchange', 'app/Domain/GuestReview', 'app/Models/GuestExchange.php',
            'app/Services/GuestLimitService.php', 'app/Services/OrderManualReviewService.php', 'app/Services/OrderService.php',
            'app/Services/QuoteService.php', 'app/Services/JurisdictionService.php', 'app/Services/FeeCalculator.php',
            'app/Http/Middleware/CheckJurisdiction.php', 'app/Providers/AppServiceProvider.php', 'routes/api.php', 'routes/console.php',
        ];
        $offenders = [];
        foreach ($roots as $root) {
            $path = base_path($root);
            $files = is_dir($path) ? iterator_to_array((new Finder)->files()->in($path)->name('*.php'), false) : [new \SplFileInfo($path)];
            foreach ($files as $file) {
                if (is_file($file->getPathname()) && preg_match('/PrivateSend|private[_-]send/i', (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = $root;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($offenders)));
    }
}
