<?php

declare(strict_types=1);

namespace Tests\Feature\GuestDocumentsGovernance;

use App\Models\Currency;
use App\Models\GuestExchange;
use App\Models\User;
use App\Services\IdentityDocuments\LegacyIdentityDocumentCrypto;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Identity-document governance tooling: dry-run by default, mutating mode needs --execute + --confirm + switch,
 * purge needs retention and respects legal holds, inventory is PII-free, events are append-only, access gate is opt-in.
 * Nothing real is touched: the 'local' disk is faked and the report directory is a throw-away name.
 */
#[Group('guest-documents-governance')]
class IdentityDocumentToolsTest extends TestCase
{
    private const NAME_PROBE = 'Zed Unique Person';

    private const ID_PROBE = 'NID-PII-PROBE-998877';

    private const CONTENT_PROBE = 'SECRET-DOCUMENT-CONTENT-4455';

    private string $reportDir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->reportDir = 'reports-test-'.uniqid();
        config(['fintech.guest.identity_documents.report_dir' => $this->reportDir]);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/'.$this->reportDir));
        parent::tearDown();
    }

    // ── dry run mutates nothing ──────────────────────────────────────────────

    public function test_dry_run_default_mutates_no_files_and_no_guest_rows(): void
    {
        $this->seedDoc('guest-kyc/a.pdf', 100);
        $this->seedDoc('guest-proofs/b.pdf', 100);
        $this->guestRow('guest-kyc/a.pdf');
        $files = Storage::disk('local')->allFiles();
        $rows = DB::table('guest_exchanges')->count();
        $contentHash = md5(Storage::disk('local')->get('guest-kyc/a.pdf'));
        config(['fintech.guest.identity_documents.retention_days' => 1]);

        foreach (['fintech:guest-documents-inventory', 'fintech:guest-documents-encrypt', 'fintech:guest-documents-purge'] as $cmd) {
            $this->artisan($cmd)->assertExitCode(0);
        }

        $this->assertEqualsCanonicalizing($files, Storage::disk('local')->allFiles());
        $this->assertSame($rows, DB::table('guest_exchanges')->count());
        $this->assertSame($contentHash, md5(Storage::disk('local')->get('guest-kyc/a.pdf')));
        $this->assertGreaterThanOrEqual(3, DB::table('guest_document_events')->where('mode', '!=', 'execute')->count(), 'Every dry-run summary is recorded.');
    }

    // ── execute gates ────────────────────────────────────────────────────────

    public function test_execute_without_confirm_token_is_refused(): void
    {
        $this->seedDoc('guest-kyc/a.pdf', 500);
        config(['fintech.guest.identity_documents.retention_days' => 1, 'fintech.guest.identity_documents.tools_enabled' => true]);

        $this->artisan('fintech:guest-documents-purge', ['--execute' => true])->expectsOutputToContain('--confirm')->assertExitCode(1);
        $this->artisan('fintech:guest-documents-purge', ['--execute' => true, '--confirm' => 'wrong'])->assertExitCode(1);
        Storage::disk('local')->assertExists('guest-kyc/a.pdf');
    }

    public function test_execute_without_the_switch_is_refused(): void
    {
        $this->seedDoc('guest-kyc/a.pdf', 500);
        config(['fintech.guest.identity_documents.retention_days' => 1, 'fintech.guest.identity_documents.tools_enabled' => false]);

        $this->artisan('fintech:guest-documents-purge', ['--execute' => true, '--confirm' => $this->token('fintech:guest-documents-purge')])
            ->expectsOutputToContain('tools_enabled')->assertExitCode(1);
        Storage::disk('local')->assertExists('guest-kyc/a.pdf');
    }

    public function test_purge_refuses_when_retention_is_null(): void
    {
        $this->seedDoc('guest-kyc/a.pdf', 5000);
        config(['fintech.guest.identity_documents.retention_days' => null, 'fintech.guest.identity_documents.tools_enabled' => true]);

        $this->artisan('fintech:guest-documents-purge')->expectsOutputToContain('Retention undecided')->assertExitCode(0);
        $this->artisan('fintech:guest-documents-purge', ['--execute' => true, '--confirm' => 'x'])->expectsOutputToContain('retention')->assertExitCode(1);
        Storage::disk('local')->assertExists('guest-kyc/a.pdf');
    }

    public function test_purge_deletes_only_expired_files_not_rows_and_records_events(): void
    {
        $this->seedDoc('guest-kyc/old.pdf', 400);
        $this->seedDoc('guest-kyc/new.pdf', 1);
        $this->guestRow('guest-kyc/old.pdf');
        config(['fintech.guest.identity_documents.retention_days' => 30, 'fintech.guest.identity_documents.tools_enabled' => true]);
        $rows = DB::table('guest_exchanges')->count();

        $this->artisan('fintech:guest-documents-purge', ['--execute' => true, '--confirm' => $this->token('fintech:guest-documents-purge')])->assertExitCode(0);

        Storage::disk('local')->assertMissing('guest-kyc/old.pdf');
        Storage::disk('local')->assertExists('guest-kyc/new.pdf');
        $this->assertSame($rows, DB::table('guest_exchanges')->count());
        $this->assertSame('guest-kyc/old.pdf', DB::table('guest_exchanges')->value('id_document_path'), 'Rows are never rewritten by the purge command.');
        $this->assertSame(1, DB::table('guest_document_events')->where('event', 'file_deleted')->count());
    }

    public function test_legal_hold_blocks_deletion_by_path_and_by_row_id(): void
    {
        $this->seedDoc('guest-kyc/held-path.pdf', 400);
        $this->seedDoc('guest-kyc/held-row.pdf', 400);
        $this->seedDoc('guest-kyc/free.pdf', 400);
        $id = $this->guestRow('guest-kyc/held-row.pdf');
        config([
            'fintech.guest.identity_documents.retention_days' => 30,
            'fintech.guest.identity_documents.tools_enabled' => true,
            'fintech.guest.identity_documents.legal_holds' => ['paths' => ['guest-kyc/held-path.pdf'], 'guest_exchange_ids' => [$id]],
        ]);

        $this->artisan('fintech:guest-documents-purge', ['--execute' => true, '--confirm' => $this->token('fintech:guest-documents-purge')])->assertExitCode(0);

        Storage::disk('local')->assertExists('guest-kyc/held-path.pdf');
        Storage::disk('local')->assertExists('guest-kyc/held-row.pdf');
        Storage::disk('local')->assertMissing('guest-kyc/free.pdf');
    }

    // ── encryption ───────────────────────────────────────────────────────────

    public function test_encrypt_execute_replaces_files_only_after_verification_and_decrypts_back(): void
    {
        $this->configureKey();
        $this->seedDoc('guest-kyc/a.pdf', 5);
        $original = Storage::disk('local')->get('guest-kyc/a.pdf');
        config(['fintech.guest.identity_documents.tools_enabled' => true]);

        $this->artisan('fintech:guest-documents-encrypt', ['--execute' => true, '--confirm' => $this->token('fintech:guest-documents-encrypt')])->assertExitCode(0);

        $stored = Storage::disk('local')->get('guest-kyc/a.pdf');
        $this->assertStringStartsWith(LegacyIdentityDocumentCrypto::MAGIC, $stored);
        $this->assertStringNotContainsString(self::CONTENT_PROBE, $stored);
        $this->assertSame($original, app(LegacyIdentityDocumentCrypto::class)->decrypt($stored));
        Storage::disk('local')->assertMissing('guest-kyc/a.pdf.enc-tmp');
        $this->assertSame(1, DB::table('guest_document_events')->where('event', 'file_encrypted')->count());
    }

    public function test_encrypt_failure_leaves_the_original_intact(): void
    {
        $this->configureKey();
        $this->seedDoc('guest-kyc/a.pdf', 5);
        $original = Storage::disk('local')->get('guest-kyc/a.pdf');
        config(['fintech.guest.identity_documents.tools_enabled' => true]);
        $token = $this->token('fintech:guest-documents-encrypt');

        // A disk whose temp write is corrupted: verification must fail and the original must stay.
        $real = Storage::disk('local');
        $fake = \Mockery::mock(Filesystem::class);
        $fake->shouldReceive('allFiles')->andReturnUsing(fn ($d) => $real->allFiles($d));
        $fake->shouldReceive('size')->andReturnUsing(fn ($p) => $real->size($p));
        $fake->shouldReceive('lastModified')->andReturnUsing(fn ($p) => $real->lastModified($p));
        $fake->shouldReceive('get')->andReturnUsing(fn ($p) => $real->get($p));
        $fake->shouldReceive('put')->andReturnUsing(function ($p, $c) use ($real) {
            return $real->put($p, str_ends_with($p, '.enc-tmp') ? substr($c, 0, -5).'xxxxx' : $c);
        });
        $fake->shouldReceive('delete')->andReturnUsing(fn ($p) => $real->delete($p));
        Storage::set('local', $fake);

        $this->artisan('fintech:guest-documents-encrypt', ['--execute' => true, '--confirm' => $token])->assertExitCode(1);

        $this->assertSame($original, $real->get('guest-kyc/a.pdf'));
        $this->assertFalse($real->exists('guest-kyc/a.pdf.enc-tmp'));
        $this->assertSame(1, DB::table('guest_document_events')->where('event', 'file_encrypt_failed')->count());
    }

    public function test_encrypt_execute_refuses_without_a_configured_key(): void
    {
        $this->seedDoc('guest-kyc/a.pdf', 5);
        config(['fintech.guest.identity_documents.tools_enabled' => true, 'fintech.guest.identity_documents.encryption_key' => null]);
        $original = Storage::disk('local')->get('guest-kyc/a.pdf');

        $this->artisan('fintech:guest-documents-encrypt', ['--execute' => true, '--confirm' => $this->token('fintech:guest-documents-encrypt')])->assertExitCode(1);
        $this->assertSame($original, Storage::disk('local')->get('guest-kyc/a.pdf'));
    }

    // ── inventory ────────────────────────────────────────────────────────────

    public function test_inventory_output_and_report_contain_no_pii_and_no_file_names(): void
    {
        $this->seedDoc('guest-kyc/'.'zed-unique-person-passport.pdf', 100);
        $this->seedDoc('guest-proofs/orphan-proof.pdf', 100);
        $this->guestRow('guest-kyc/zed-unique-person-passport.pdf');

        $this->artisan('fintech:guest-documents-inventory')
            ->expectsOutputToContain('rows with document: 1')
            ->expectsOutputToContain('orphan files (no row): 1')
            ->expectsOutputToContain('older than retention: retention undecided')
            ->doesntExpectOutputToContain(self::NAME_PROBE)
            ->doesntExpectOutputToContain(self::ID_PROBE)
            ->doesntExpectOutputToContain('zed-unique-person')
            ->doesntExpectOutputToContain('orphan-proof')
            ->doesntExpectOutputToContain(self::CONTENT_PROBE)
            ->assertExitCode(0);

        $report = (string) file_get_contents(storage_path('app/'.$this->reportDir.'/guest-documents-inventory-latest.json'));
        foreach ([self::NAME_PROBE, self::ID_PROBE, 'zed-unique-person', 'orphan-proof', self::CONTENT_PROBE, 'guest-exchange@example.com'] as $pii) {
            $this->assertStringNotContainsString($pii, $report);
        }
        $this->assertSame(2, json_decode($report, true)['total_files']);
        $events = (string) json_encode(DB::table('guest_document_events')->get());
        $this->assertStringNotContainsString('zed-unique-person', $events);
    }

    // ── append-only ──────────────────────────────────────────────────────────

    public function test_events_table_is_append_only(): void
    {
        DB::table('guest_document_events')->insert(['tool' => 't', 'event' => 'e', 'mode' => 'dry_run', 'created_at' => now()]);
        foreach (['UPDATE guest_document_events SET event = \'x\'', 'DELETE FROM guest_document_events'] as $sql) {
            DB::statement('SAVEPOINT s');
            try {
                DB::statement($sql);
                $this->fail("Expected immutability error for: {$sql}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
            DB::statement('ROLLBACK TO SAVEPOINT s');
        }
        DB::statement('SAVEPOINT s');
        try {
            DB::statement('TRUNCATE guest_document_events');
            $this->fail('Expected immutability error for TRUNCATE');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }
        DB::statement('ROLLBACK TO SAVEPOINT s');
    }

    // ── access restriction (admin KYC document routes) ───────────────────────

    public function test_access_restriction_flag_defaults_to_false_and_keeps_current_access(): void
    {
        $this->assertFalse(config('fintech.guest.identity_documents.restrict_access'));
        $this->seedDoc('guest-kyc/a.pdf', 1);
        $admin = $this->adminWithRole('admin');

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/kyc/guest-documents')->assertOk();
        $this->actingAs($admin, 'sanctum')->get('/api/v1/admin/files/local/'.base64_encode('guest-kyc/a.pdf'))->assertOk();
    }

    public function test_access_restriction_flag_true_limits_to_the_new_permission_and_roles(): void
    {
        config(['fintech.guest.identity_documents.restrict_access' => true]);
        $this->seedDoc('guest-kyc/a.pdf', 1);
        $this->seedDoc('other/a.txt', 1);
        $url = '/api/v1/admin/files/local/'.base64_encode('guest-kyc/a.pdf');

        $plainAdmin = $this->adminWithRole('admin');
        $this->actingAs($plainAdmin, 'sanctum')->getJson('/api/v1/admin/kyc/guest-documents')->assertStatus(403);
        $this->actingAs($plainAdmin, 'sanctum')->get($url)->assertStatus(403);
        // Non-document files are not affected by the flag.
        $this->actingAs($plainAdmin, 'sanctum')->get('/api/v1/admin/files/local/'.base64_encode('other/a.txt'))->assertOk();

        $perm = Permission::firstOrCreate(['name' => 'view-guest-identity-documents', 'guard_name' => 'web']);
        $withPermission = $this->adminWithRole('admin');
        $withPermission->givePermissionTo($perm);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($withPermission, 'sanctum')->getJson('/api/v1/admin/kyc/guest-documents')->assertOk();
        $this->actingAs($withPermission, 'sanctum')->get($url)->assertOk();

        foreach (['compliance_officer', 'super_admin'] as $role) {
            // compliance_officer must also pass the admin alias gate (is_admin) to reach the route at all.
            $u = $this->adminWithRole($role);
            $u->forceFill(['is_admin' => true])->save();
            $this->actingAs($u, 'sanctum')->getJson('/api/v1/admin/kyc/guest-documents')->assertOk();
        }
        $this->assertGreaterThanOrEqual(1, DB::table('guest_document_events')->where('event', 'document_served')->count(), 'Served documents are audited.');
    }

    public function test_served_files_are_decrypted_transparently_when_encrypted(): void
    {
        $this->configureKey();
        $crypto = app(LegacyIdentityDocumentCrypto::class);
        Storage::disk('local')->put('guest-kyc/enc.pdf', $crypto->encrypt('%PDF-plain-body'));
        $admin = $this->adminWithRole('admin');

        $res = $this->actingAs($admin, 'sanctum')->get('/api/v1/admin/files/local/'.base64_encode('guest-kyc/enc.pdf'))->assertOk();
        $this->assertSame('%PDF-plain-body', $res->getContent());
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function configureKey(): void
    {
        config([
            'fintech.guest.identity_documents.encryption_key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'fintech.guest.identity_documents.encryption_key_id' => 'test-key-1',
        ]);
    }

    /** Token a dry run would print for the given command, computed through the real dry run output. */
    private function token(string $command): string
    {
        Artisan::call($command);
        $text = Artisan::output();
        preg_match('/--confirm=([a-f0-9]{16})/', $text, $m);
        $this->assertNotEmpty($m, 'Dry run must print a confirm token. Output: '.$text);

        return $m[1];
    }

    private function seedDoc(string $path, int $ageDays): void
    {
        $disk = Storage::disk('local');
        $disk->put($path, self::CONTENT_PROBE.' '.$path);
        $full = $disk->path($path);
        touch($full, time() - $ageDays * 86400);
    }

    private function guestRow(string $docPath): int
    {
        [$give, $receive] = [Currency::factory()->create(), Currency::factory()->create()];

        return (int) GuestExchange::create([
            'reference' => 'GX-'.uniqid(),
            'give_currency_id' => $give->id,
            'receive_currency_id' => $receive->id,
            'amount' => '10',
            'receiving_address' => 'addr',
            'receiving_account_name' => 'acct',
            'full_name' => self::NAME_PROBE,
            'national_id_number' => self::ID_PROBE,
            'id_document_path' => $docPath,
            'email' => 'guest-exchange@example.com',
        ])->id;
    }

    private function adminWithRole(string $role): User
    {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $u = User::factory()->create();
        $u->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $u;
    }
}
