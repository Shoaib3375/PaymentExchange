<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Requirement 8: ExchangeRequestController boundary. The server-side ?status= filter was reverted
 * pending the owner's Guest Exchange verification (commit 354b8da). This group adds no test that
 * depends on that filter. This static test only guards that the future-contract test stays skipped
 * and the current-behavior test stays in place. It does not call the controller.
 *
 * Plain PHPUnit: no application boot, no database.
 */
#[Group('guest-exchange-regression')]
class ExchangeRequestBoundaryTest extends TestCase
{
    private function source(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_status_filter_contract_test_remains_skipped_by_design(): void
    {
        $src = $this->source('tests/Feature/ExchangeRequestStatusFilterGuestLinkedTest.php');

        $this->assertMatchesRegularExpression('/function\s+setUp\(\)[^{]*\{[^}]*markTestSkipped\(/s', $src,
            'ExchangeRequestStatusFilterGuestLinkedTest must stay skipped in setUp() until the owner approves reinstating ?status=.');
    }

    public function test_current_behavior_index_test_is_still_present(): void
    {
        $src = $this->source('tests/Feature/ExchangeRequestIndexTest.php');

        $this->assertStringContainsString('class ExchangeRequestIndexTest', $src);
        $this->assertDoesNotMatchRegularExpression('/markTestSkipped|markTestIncomplete/', $src);
    }

    public function test_no_guest_regression_test_depends_on_the_reverted_status_filter(): void
    {
        $offenders = [];
        foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
            if (basename($file) === basename(__FILE__)) {
                continue;
            }
            if (preg_match('#exchange-requests\?[^\'"]*status=|exchange-requests[\'"],\s*\[[^\]]*status#', (string) file_get_contents($file)) === 1) {
                $offenders[] = basename($file);
            }
        }

        $this->assertSame([], $offenders, 'Guest regression tests must not call exchange-requests with ?status=.');
    }
}
