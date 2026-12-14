<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use App\Models\User;
use Database\Seeders\PrivateSendPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class AdminEndpointsTest extends TestCase
{
    use BuildsPrivateSendRows;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    private const BASE = '/api/v1/admin/private-send';

    private const RECIPIENT = 'TRecipientAddressForTestsOnly1a2b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        $this->enablePrivateSend();
    }

    private function adminWithPermission(): User
    {
        $admin = $this->makeAdmin();
        Permission::firstOrCreate(['name' => 'view-private-send', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->givePermissionTo('view-private-send');

        return $admin;
    }

    private function seedTransfer(): PrivateSendTransfer
    {
        $t = $this->makeTransferRow($this->makeQuoteRow(), ['refund_address_enc' => 'TRefundAddressForTestsOnly9z9z'])->refresh();
        app(PrivateSendReconciliationService::class)->open($t, ReconciliationKind::CreateUnknown, 'critical', ['address' => self::RECIPIENT, 'note' => 'x'], false);

        return $t;
    }

    public function test_unauthenticated_and_plain_users_are_refused(): void
    {
        $this->getJson(self::BASE.'/transfers')->assertUnauthorized();

        Sanctum::actingAs($this->makeUser());
        $this->getJson(self::BASE.'/transfers')->assertForbidden();
    }

    public function test_an_admin_without_the_permission_is_refused(): void
    {
        $admin = $this->makeAdmin();
        Permission::firstOrCreate(['name' => 'view-private-send', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($admin);

        $this->getJson(self::BASE.'/transfers')->assertForbidden();
        $this->getJson(self::BASE.'/reconciliation')->assertForbidden();
    }

    public function test_the_permission_holder_sees_transfers_with_masked_addresses_only(): void
    {
        $t = $this->seedTransfer();
        Sanctum::actingAs($this->adminWithPermission());

        $list = $this->getJson(self::BASE.'/transfers')->assertOk();
        $show = $this->getJson(self::BASE.'/transfers/'.$t->uuid)->assertOk();

        $this->assertSame('1a2b', $show->json('recipient.last4'));
        $this->assertSame(64, strlen((string) $show->json('recipient.hash')));
        foreach ([$list->getContent(), $show->getContent()] as $body) {
            $this->assertStringNotContainsString(self::RECIPIENT, $body);
            $this->assertStringNotContainsString('TRefundAddressForTestsOnly9z9z', $body);
            $this->assertStringNotContainsString('payin_address', $body);
            $this->assertStringNotContainsString('access_token', $body);
        }
        $this->assertCount(1, $list->json('data'));
        $this->assertSame('create_unknown', $show->json('cases.0.kind'));
    }

    public function test_the_reconciliation_queue_lists_open_cases_with_redacted_details(): void
    {
        $this->seedTransfer();
        Sanctum::actingAs($this->adminWithPermission());

        $res = $this->getJson(self::BASE.'/reconciliation')->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertStringNotContainsString(self::RECIPIENT, $res->getContent());
        $this->getJson(self::BASE.'/reconciliation?status=resolved')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_there_is_no_mutating_admin_route(): void
    {
        Sanctum::actingAs($this->adminWithPermission());

        $this->postJson(self::BASE.'/transfers', [])->assertStatus(405);
        $this->deleteJson(self::BASE.'/transfers/'.$this->seedTransfer()->uuid)->assertStatus(405);
    }

    public function test_the_seeder_creates_the_permission_and_is_idempotent(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        (new PrivateSendPermissionsSeeder)->run();
        (new PrivateSendPermissionsSeeder)->run();

        $this->assertSame(1, Permission::where('name', 'view-private-send')->count());
        $this->assertTrue(Role::findByName('admin')->hasPermissionTo('view-private-send'));
        $this->assertStringNotContainsString('PrivateSendPermissionsSeeder', (string) file_get_contents(database_path('seeders/DatabaseSeeder.php')));
    }

    public function test_the_status_command_prints_counts_and_no_addresses(): void
    {
        $t = $this->seedTransfer();

        $this->assertSame(0, Artisan::call('private-send:status'));
        $summary = Artisan::output();
        $this->assertSame(0, Artisan::call('private-send:status', ['uuid' => $t->uuid]));
        $one = Artisan::output();

        $this->assertStringContainsString('create_requested', $summary);
        $this->assertStringContainsString('create_unknown', $summary);
        $this->assertStringContainsString('1a2b', $one);
        $this->assertStringNotContainsString(self::RECIPIENT, $summary.$one);
    }
}
