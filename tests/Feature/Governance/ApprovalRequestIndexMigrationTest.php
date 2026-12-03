<?php

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Services\ApprovalRequestService;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1 hardening: (status, expires_at) index on approval_requests.
 */
class ApprovalRequestIndexMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'approval_requests_status_expires_at_index';
    private const FILE  = 'database/migrations/2027_01_21_000001_add_status_expires_at_index_to_approval_requests.php';

    private function indexDef(): ?string
    {
        $row = DB::selectOne(
            "SELECT indexdef FROM pg_indexes WHERE tablename = 'approval_requests' AND indexname = ?",
            [self::INDEX]
        );

        return $row?->indexdef;
    }

    public function test_index_exists_on_status_and_expires_at(): void
    {
        $def = $this->indexDef();

        $this->assertNotNull($def);
        $this->assertStringContainsString('(status, expires_at)', $def);
    }

    public function test_migration_down_drops_only_that_index_and_up_is_idempotent(): void
    {
        $migration = require base_path(self::FILE);

        $before = DB::selectOne("SELECT count(*) AS c FROM pg_indexes WHERE tablename = 'approval_requests'")->c;

        $migration->down();
        $this->assertNull($this->indexDef());
        $after = DB::selectOne("SELECT count(*) AS c FROM pg_indexes WHERE tablename = 'approval_requests'")->c;
        $this->assertSame($before - 1, $after);

        $migration->up();
        $migration->up(); // idempotent
        $this->assertNotNull($this->indexDef());

        $migration->down();
        $migration->down(); // idempotent
        $migration->up();
        $this->assertNotNull($this->indexDef());
    }

    public function test_expire_stale_still_works(): void
    {
        $maker   = User::factory()->create(['is_admin' => true]);
        $service = app(ApprovalRequestService::class);

        $maker2  = User::factory()->create(['is_admin' => true]);

        $stale = $service->submit('LARGE_WITHDRAWAL', $maker->id, ['withdrawal_reference' => 'WD-IDX-1'], Carbon::now()->subMinute());
        $fresh = $service->submit('LARGE_WITHDRAWAL', $maker2->id, ['withdrawal_reference' => 'WD-IDX-2'], Carbon::now()->addHour());

        $this->assertSame(1, $service->expireStale());
        $this->assertSame('EXPIRED', $stale->fresh()->status);
        $this->assertSame('PENDING', $fresh->fresh()->status);
    }
}
