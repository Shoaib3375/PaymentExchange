<?php

declare(strict_types=1);

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Guest Exchange is a protected feature (docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md).
 * Guest-only production files must not start depending on governance, step-up, approval, wallet
 * hold, workflow, ledger-posting or KYC classes. Adding such a dependency would silently gate or
 * extend guest flows, which needs the owner's explicit written approval.
 *
 * To change this list after the owner approves a Guest Exchange change, edit the constants below
 * in the same commit as the approved change and reference the approval.
 *
 * Plain PHPUnit: no application boot, no database. Only the guest files below are scanned.
 */
#[Group('guest-exchange-regression')]
class GuestFilesDoNotReferenceGovernanceTest extends TestCase
{
    /**
     * Guest-only production files, relative to the project root. Globs allowed. Shared code that
     * also serves logged-in users (QuoteController, OrderService, QuoteService) is deliberately NOT here.
     */
    public const GUEST_FILE_GLOBS = [
        'app/Http/Controllers/Api/Guest/*.php',
        'app/Http/Resources/GuestExchangeResource.php',
        'app/Services/GuestLimitService.php',
        'app/Models/GuestExchange.php',
        'app/Jobs/ExpireGuestAccount.php',
    ];

    /**
     * Forbidden references (regexes on comment-stripped PHP, case-sensitive). Class and config names only;
     * plain strings such as the 'guest-kyc' storage directory or the 'kyc_status' column do not match.
     */
    public const FORBIDDEN_PATTERNS = [
        'approval / maker-checker' => '/\b(ApprovalRequest\w*|ApprovalBindingException|MakerChecker\w*)\b/',
        'step-up auth'             => '/\b(StepUpAuth\w*|StepUpController)\b/',
        'governance'               => '/\bGovernance\w*\b|fintech\.governance/',
        'wallet holds'             => '/\b(HoldService|WalletHold\w*|BalanceHold|HoldsDisabledException|InvalidHoldTransitionException)\b|fintech\.wallet/',
        'workflow engine'          => '/\b(WorkflowEngine|WorkflowTypeRegistry|FinancialWorkflow|WorkflowStep|WorkflowEvent)\b/',
        'ledger v2 posting'        => '/\b(LedgerPostingService|JournalDraft|JournalLine|ChartOfAccounts)\b|App\\\\Domain\\\\Ledger/',
        'KYC classes'              => '/\bKyc[A-Z]\w*|\bProcessKycDocument\b/',
    ];

    /** @return list<string> absolute paths of the guest-only files */
    public static function guestFiles(): array
    {
        $root  = dirname(__DIR__, 3);
        $files = [];
        foreach (self::GUEST_FILE_GLOBS as $glob) {
            foreach (glob($root . '/' . $glob) ?: [] as $f) {
                $files[] = $f;
            }
        }
        sort($files);

        return $files;
    }

    /** @return list<string> rule names matched by the (comment-stripped) PHP source */
    public static function scan(string $source): array
    {
        $code = '';
        foreach (token_get_all($source) as $t) {
            if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($t) ? $t[1] : $t;
        }

        $hits = [];
        foreach (self::FORBIDDEN_PATTERNS as $rule => $pattern) {
            if (preg_match($pattern, $code) === 1) {
                $hits[] = $rule;
            }
        }

        return $hits;
    }

    public function test_scan_list_covers_the_known_guest_files(): void
    {
        $names = array_map('basename', self::guestFiles());
        foreach (['GuestExchangeController.php', 'GuestOrderController.php', 'GuestExchangeResource.php',
            'GuestLimitService.php', 'GuestExchange.php', 'ExpireGuestAccount.php'] as $expected) {
            $this->assertContains($expected, $names, "Guest file {$expected} is no longer scanned.");
        }
    }

    public function test_guest_files_do_not_reference_governance_stepup_hold_workflow_ledger_or_kyc_classes(): void
    {
        $violations = [];
        foreach (self::guestFiles() as $file) {
            $hits = self::scan((string) file_get_contents($file));
            if ($hits !== []) {
                $violations[] = basename($file) . ': ' . implode(', ', $hits);
            }
        }

        $this->assertSame([], $violations,
            "Guest files must not depend on governance/wallet/KYC classes without the owner's written approval:\n" . implode("\n", $violations));
    }

    public function test_scanner_detects_forbidden_references_and_ignores_comments_and_plain_strings(): void
    {
        $this->assertSame(['approval / maker-checker'], self::scan('<?php use App\Services\ApprovalRequestService; new ApprovalRequestService();'));
        $this->assertSame(['step-up auth'], self::scan('<?php app(StepUpAuthService::class);'));
        $this->assertSame(['wallet holds'], self::scan('<?php app(\App\Services\Fintech\HoldService::class);'));
        $this->assertSame(['governance'], self::scan("<?php config('fintech.governance.enforce');"));
        $this->assertSame(['KYC classes'], self::scan('<?php new KycDocument();'));
        $this->assertSame(['ledger v2 posting'], self::scan('<?php use App\Domain\Ledger\LedgerPostingService;'));

        // comments and plain strings are not references
        $this->assertSame([], self::scan("<?php // uses ApprovalRequestService\n/* HoldService */ \$p = 'guest-kyc'; \$u['kyc_status'] = 'pending';"));
    }
}
