<?php

namespace Tests\Unit;

use App\Models\BlockchainDeposit;
use App\Models\Order;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tests\TestCase;

/**
 * UNCOMMITTED-EDITS REVIEW PACK: covers the uncommitted Order::blockchainDeposits() relation.
 *
 * App\Jobs\Blockchain\ReconcileBlockchainDeposits calls
 * Order::...->whereDoesntHave('blockchainDeposits'). Without the relation Eloquent throws
 * RelationNotFoundException. No database rows are needed.
 */
class OrderBlockchainDepositsRelationTest extends TestCase
{
    public function test_order_exposes_blockchain_deposits_has_many_relation(): void
    {
        $relation = (new Order)->blockchainDeposits();

        $this->assertInstanceOf(HasMany::class, $relation);
        $this->assertInstanceOf(BlockchainDeposit::class, $relation->getRelated());
        $this->assertSame('order_id', $relation->getForeignKeyName());
    }

    public function test_where_doesnt_have_blockchain_deposits_builds_a_query(): void
    {
        // The exact call made by ReconcileBlockchainDeposits::reconcileStuckAwaiting().
        $sql = Order::query()->whereDoesntHave('blockchainDeposits')->toSql();

        $this->assertStringContainsString('not exists', strtolower($sql));
        $this->assertStringContainsString('blockchain_deposits', $sql);
    }
}
