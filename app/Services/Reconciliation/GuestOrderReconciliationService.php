<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Exceptions\ReconciliationDisabledException;
use App\Models\ReconciliationCase;
use App\Services\Reconciliation\Sources\GuestOrderSource;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Guest-order reconciliation (Part C): detection only.
 *
 * Reads guest orders (orders.user_id IS NULL) through GuestOrderSource, compares order status with deposit,
 * payout, webhook and manual-review evidence, and opens reconciliation_cases for operators.
 *
 * Rules:
 *  - Runs only when fintech.reconciliation.enabled is true (ReconciliationDisabledException otherwise).
 *  - Never auto-corrects. Never writes wallets, ledger, balances, orders, deposits or payouts. The only
 *    table written is reconciliation_cases. No HoldService, no governance, no KYC, no authentication.
 *  - Idempotent: one open case per (case_type, order). A rerun finds the open case and creates nothing.
 *    The partial unique index rec_cases_guest_open_unique backs this up under concurrency.
 *  - Severity comes from SeverityClassifier (config fintech.reconciliation.severity). Amounts are BCMath strings.
 *  - Case text and evidence carry no PII: order uuid, statuses, tx hashes, provider references, amounts.
 *
 * Case types: existing types are reused where they fit (deposit_mismatch, ASSET_MISMATCH, duplicate_deposit,
 * payout_*_mismatch, refund_required) so that an open case from the swap reconciliation or from the Part B
 * manual-review service is reused instead of duplicated. New types are the ReconciliationCase::TYPE_GUEST_* ones.
 */
final class GuestOrderReconciliationService
{
    private const SCALE = 18;

    /** Orders past awaiting_deposit that are neither terminal nor finished: they must keep moving. */
    private const IN_FLIGHT = [
        'deposit_detected', 'deposit_confirmed', 'risk_review', 'provider_execution_pending', 'provider_executed',
        'settlement_pending', 'payout_pending', 'payout_verified', 'provider_hold', 'amount_mismatch',
        'reconciliation_required', 'refund_pending',
    ];

    /** Order states in which no payout may exist yet. */
    private const NO_PAYOUT_STATES = ['awaiting_deposit', 'deposit_detected', 'cancelled'];

    private const PAYOUT_OPEN = ['pending', 'detected', 'confirming'];

    /** Alias groups: webhook/chain names and catalogue names for the same network. */
    private const NETWORK_ALIASES = [
        'TRON' => 'TRON', 'TRC20' => 'TRON', 'TRX' => 'TRON',
        'BSC' => 'BSC', 'BEP20' => 'BSC',
        'ETH' => 'ETH', 'ERC20' => 'ETH', 'ETHEREUM' => 'ETH',
        'SOL' => 'SOLANA', 'SOLANA' => 'SOLANA',
        'BTC' => 'BTC', 'BITCOIN' => 'BTC',
        'MATIC' => 'POLYGON', 'POLYGON' => 'POLYGON',
    ];

    public function __construct(
        private readonly ?SeverityClassifier $classifier = null,
        private readonly ?GuestOrderSource $source = null,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('fintech.reconciliation.enabled', false);
    }

    /**
     * @return array{dry_run: bool, checked: int, findings: list<array<string,mixed>>, created: int, existing: int}
     *
     * @throws ReconciliationDisabledException
     */
    public function run(bool $dryRun = false, ?int $lookbackDays = null): array
    {
        if (! self::enabled()) {
            throw new ReconciliationDisabledException;
        }

        $records = $this->records($lookbackDays);
        $findings = $this->detect($records);
        $classifier = $this->classifier ?? SeverityClassifier::fromConfig();

        $created = 0;
        $existing = 0;

        foreach ($findings as $i => $finding) {
            $decision = $classifier->classifyDetailed(
                $finding['case_type'],
                $finding['difference'],
                $finding['asset'],
                $finding['age_minutes'],
            );
            $findings[$i]['severity'] = $decision['severity'];
            $findings[$i]['normalization'] = $decision['normalization'];

            if ($dryRun) {
                continue;
            }

            $result = $this->persist($findings[$i]);
            $findings[$i]['created'] = $result;
            $result ? $created++ : $existing++;
        }

        Log::info('guest reconciliation run', [
            'dry_run' => $dryRun, 'checked' => count($records), 'findings' => count($findings),
            'created' => $created, 'existing' => $existing,
        ]);

        return ['dry_run' => $dryRun, 'checked' => count($records), 'findings' => $findings, 'created' => $created, 'existing' => $existing];
    }

    /** @return list<ReconciliationRecord> */
    public function records(?int $lookbackDays = null): array
    {
        $days = max(1, $lookbackDays ?? (int) config('fintech.guest.reconciliation.lookback_days', 30));
        $range = new DateRange(now()->subDays($days)->startOfDay(), now()->addMinute());

        return ($this->source ?? new GuestOrderSource)->fetch($range);
    }

    /**
     * Pure detection over normalized records. No database access, no writes.
     *
     * @param  list<ReconciliationRecord>  $records
     * @return list<array<string,mixed>>
     */
    public function detect(array $records): array
    {
        $found = [];

        foreach ($records as $record) {
            foreach ($this->detectOne($record) as $f) {
                $key = $f['case_type'].':'.$f['internal_ref'];
                if (isset($found[$key])) {
                    $found[$key]['triggers'] = array_values(array_unique(array_merge($found[$key]['triggers'], $f['triggers'])));

                    continue;
                }
                $found[$key] = $f;
            }
        }

        return array_values($found);
    }

    // ── Detection ────────────────────────────────────────────────────────────

    /** @return list<array<string,mixed>> */
    private function detectOne(ReconciliationRecord $r): array
    {
        $m = $r->metadata;
        $status = (string) $m['order_status'];
        $deposits = $m['deposits'];
        $payouts = $m['payouts'];
        $out = [];

        $depositMin = (int) config('fintech.guest.reconciliation.deposit_not_progressed_minutes', 30);
        $payoutMin = (int) config('fintech.guest.reconciliation.payout_grace_minutes', 30);
        $stalledMin = (int) config('fintech.guest.reconciliation.stalled_order_minutes', 180);
        $reviewMin = (int) config('fintech.guest.reconciliation.manual_review_sla_minutes', 60);

        $make = fn (string $type, string $trigger, string $text, array $extra = []) => $this->finding($r, $type, $trigger, $text, $extra);

        // 1. Deposit received (confirmed) but the order did not progress.
        if (in_array($status, ['awaiting_deposit', 'deposit_detected'], true)) {
            foreach ($deposits as $d) {
                if ($d['status'] === 'confirmed' && $this->age($d['at']) >= $depositMin) {
                    $out[] = $make(ReconciliationCase::TYPE_GUEST_DEPOSIT_NOT_PROGRESSED, 'confirmed_deposit_order_not_progressed',
                        "Guest order {$m['order_uuid']} has a confirmed deposit but is still {$status}.", [
                            'external_ref' => $d['tx_hash'], 'asset' => $d['asset'], 'actual' => $d['received_amount'],
                            'expected' => $d['expected_amount'], 'age_minutes' => $this->age($d['at']), 'source_b' => 'blockchain_deposit',
                        ]);
                    break;
                }
            }
        }

        // 2. Payout evidence versus order status.
        $verified = array_filter($payouts, fn ($p) => $p['status'] === 'verified');
        $completedAge = $this->age($m['completed_at'] ?? $m['updated_at']);
        if ($status === 'completed') {
            if ($payouts === [] && $completedAge >= $payoutMin) {
                $out[] = $make(ReconciliationCase::TYPE_GUEST_COMPLETED_WITHOUT_PAYOUT, 'completed_without_payout',
                    "Guest order {$m['order_uuid']} is completed but has no payout record.", [
                        'asset' => $m['buy_asset'], 'expected' => $m['buy_amount'], 'age_minutes' => $completedAge, 'source_b' => 'blockchain_payout',
                    ]);
            } elseif ($payouts !== [] && $verified === [] && $completedAge >= $payoutMin) {
                $out[] = $make(ReconciliationCase::TYPE_GUEST_PAYOUT_UNVERIFIED, 'completed_with_unverified_payout',
                    "Guest order {$m['order_uuid']} is completed but no payout is verified.", [
                        'asset' => $m['buy_asset'], 'external_ref' => $payouts[0]['tx_hash'], 'age_minutes' => $completedAge, 'source_b' => 'blockchain_payout',
                    ]);
            }
        }
        if (in_array($status, ['payout_pending', 'payout_verified', 'settlement_pending'], true)) {
            foreach ($payouts as $p) {
                if (in_array($p['status'], self::PAYOUT_OPEN, true) && $this->age($p['at']) >= $payoutMin) {
                    $out[] = $make(ReconciliationCase::TYPE_GUEST_PAYOUT_UNVERIFIED, 'payout_not_verified_in_time',
                        "Guest order {$m['order_uuid']} payout is still {$p['status']}.", [
                            'asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'age_minutes' => $this->age($p['at']), 'source_b' => 'blockchain_payout',
                        ]);
                    break;
                }
            }
        }
        foreach ($payouts as $p) {
            if ($p['status'] === 'failed') {
                $out[] = $make(ReconciliationCase::TYPE_GUEST_PAYOUT_UNVERIFIED, 'payout_failed',
                    "Guest order {$m['order_uuid']} has a failed payout.", ['asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'source_b' => 'blockchain_payout']);
            }
            if ($p['status'] === 'mismatch') {
                $out[] = $make(ReconciliationCase::TYPE_PAYOUT_ADDRESS_MISMATCH, 'payout_verification_mismatch',
                    "Guest order {$m['order_uuid']} payout failed verification (address or destination mismatch).", [
                        'asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'source_b' => 'blockchain_payout',
                    ]);
            }
            if (($p['network_verified'] === false && ! in_array($p['status'], self::PAYOUT_OPEN, true)) || $this->networkDiffers($p['network'], $m['buy_network'])) {
                $out[] = $make(ReconciliationCase::TYPE_PAYOUT_NETWORK_MISMATCH, 'payout_network_mismatch',
                    "Guest order {$m['order_uuid']} payout network does not match the order's buy network.", [
                        'asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'source_b' => 'blockchain_payout',
                    ]);
            }
            if ($this->assetDiffers($p['asset'], $m['buy_asset'])) {
                $out[] = $make('ASSET_MISMATCH', 'payout_asset_differs_from_order',
                    "Guest order {$m['order_uuid']} payout asset differs from the order's buy asset.", [
                        'asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'source_b' => 'blockchain_payout',
                    ]);
            }
            if ($p['status'] === 'amount_low'
                || (! in_array($p['status'], self::PAYOUT_OPEN, true) && $this->lessThan($p['received_amount'], $p['expected_amount']))) {
                $out[] = $make(ReconciliationCase::TYPE_PAYOUT_AMOUNT_MISMATCH, 'payout_amount_below_expected',
                    "Guest order {$m['order_uuid']} payout is below the expected amount.", [
                        'asset' => $p['asset'], 'external_ref' => $p['tx_hash'], 'expected' => $p['expected_amount'],
                        'actual' => $p['received_amount'], 'difference' => $this->diff($p['received_amount'], $p['expected_amount']),
                        'source_b' => 'blockchain_payout',
                    ]);
            }
        }

        // 3. Payout that exists where the order state does not allow one.
        if ($payouts !== [] && in_array($status, self::NO_PAYOUT_STATES, true)) {
            $out[] = $make(ReconciliationCase::TYPE_GUEST_PAYOUT_WITHOUT_ORDER, 'payout_exists_for_order_in_'.$status,
                "Guest order {$m['order_uuid']} is {$status} but a payout record exists.", [
                    'asset' => $payouts[0]['asset'], 'external_ref' => $payouts[0]['tx_hash'], 'source_b' => 'blockchain_payout',
                ]);
        }

        // 4. Deposit amount / asset / network mismatch.
        foreach ($deposits as $d) {
            if (in_array($d['status'], ['mismatch', 'overpaid', 'underpaid'], true)) {
                $out[] = $make(ReconciliationCase::TYPE_DEPOSIT_MISMATCH, 'deposit_'.$d['status'],
                    "Guest order {$m['order_uuid']} deposit is {$d['status']}.", [
                        'asset' => $d['asset'], 'external_ref' => $d['tx_hash'], 'expected' => $d['expected_amount'],
                        'actual' => $d['received_amount'], 'difference' => $d['amount_difference'] ?? $this->diff($d['received_amount'], $d['expected_amount']),
                        'source_b' => 'blockchain_deposit',
                    ]);
            }
            if ($this->assetDiffers($d['asset'], $m['sell_asset'])) {
                $out[] = $make('ASSET_MISMATCH', 'deposit_asset_differs_from_order',
                    "Guest order {$m['order_uuid']} deposit asset differs from the order's sell asset.", [
                        'asset' => $d['asset'], 'external_ref' => $d['tx_hash'], 'actual' => $d['received_amount'], 'source_b' => 'blockchain_deposit',
                    ]);
            }
            if ($this->networkDiffers($d['network'], $m['sell_network'])) {
                $out[] = $make(ReconciliationCase::TYPE_DEPOSIT_MISMATCH, 'deposit_network_differs_from_order',
                    "Guest order {$m['order_uuid']} deposit arrived on a different network than the order's.", [
                        'asset' => $d['asset'], 'external_ref' => $d['tx_hash'], 'actual' => $d['received_amount'], 'source_b' => 'blockchain_deposit',
                    ]);
            }
        }

        // 5. Duplicate deposit / duplicate webhook processing.
        $confirmed = array_values(array_filter($deposits, fn ($d) => $d['status'] === 'confirmed'));
        if (count(array_unique(array_column($confirmed, 'tx_hash'))) > 1) {
            $out[] = $make(ReconciliationCase::TYPE_DUPLICATE_DEPOSIT, 'multiple_confirmed_deposits',
                "Guest order {$m['order_uuid']} has more than one confirmed deposit.", [
                    'asset' => $confirmed[0]['asset'], 'external_ref' => $confirmed[0]['tx_hash'], 'source_b' => 'blockchain_deposit',
                ]);
        }
        $unmatchedByTx = array_count_values(array_column($m['unmatched_deposits'], 'tx_hash'));
        if ($unmatchedByTx !== [] && max($unmatchedByTx) > 1) {
            $out[] = $make(ReconciliationCase::TYPE_DUPLICATE_DEPOSIT, 'duplicate_unmatched_deposit_rows',
                "Guest order {$m['order_uuid']} address received the same deposit transaction recorded more than once as unmatched.", [
                    'external_ref' => (string) array_search(max($unmatchedByTx), $unmatchedByTx, true), 'source_b' => 'unmatched_deposits',
                ]);
        }
        $processed = array_count_values(array_column(
            array_filter($m['webhooks'], fn ($w) => $w['processing_status'] === 'PROCESSED'),
            'provider_event_id',
        ));
        if ($processed !== [] && max($processed) > 1) {
            $out[] = $make(ReconciliationCase::TYPE_DUPLICATE_DEPOSIT, 'webhook_event_processed_twice',
                "Guest order {$m['order_uuid']} has the same webhook event processed more than once.", [
                    'external_ref' => (string) array_search(max($processed), $processed, true), 'source_b' => 'webhook_event',
                ]);
        }

        // 6. Stalled in-flight order.
        $updatedAge = $this->age($m['updated_at']);
        if (in_array($status, self::IN_FLIGHT, true) && $updatedAge >= $stalledMin) {
            $out[] = $make(ReconciliationCase::TYPE_GUEST_ORDER_STALLED, 'no_progress_for_'.$status,
                "Guest order {$m['order_uuid']} has been {$status} for {$updatedAge} minutes.", ['age_minutes' => $updatedAge]);
        }

        // 7. Manual review older than the SLA (Part B fields).
        if ($m['manual_review_reason'] !== null && $status === 'awaiting_deposit' && $m['manual_review_at'] !== null) {
            $age = $this->age($m['manual_review_at']);
            if ($age >= $reviewMin) {
                $out[] = $make(ReconciliationCase::TYPE_GUEST_MANUAL_REVIEW_STALE, 'manual_review_past_sla',
                    "Guest order {$m['order_uuid']} has been in manual review ({$m['manual_review_reason']}) for {$age} minutes.", ['age_minutes' => $age]);
            }
        }

        // 8. Cancelled or failed order that received funds: refund review.
        if (in_array($status, ['cancelled', 'failed'], true)) {
            $received = array_values(array_filter($deposits, fn ($d) => $this->positive($d['received_amount'])));
            $unmatched = array_values(array_filter($m['unmatched_deposits'], fn ($u) => $this->positive($u['received_amount'])));
            if ($received !== [] || $unmatched !== []) {
                $first = $received[0] ?? $unmatched[0];
                $total = '0';
                foreach (array_merge(array_column($received, 'received_amount'), array_column($unmatched, 'received_amount')) as $a) {
                    $total = bcadd($total, (string) $a, self::SCALE);
                }
                $out[] = $make(ReconciliationCase::TYPE_REFUND_REQUIRED, 'funds_received_for_'.$status.'_order',
                    "Guest order {$m['order_uuid']} is {$status} but funds were received. Operator refund review required. No automatic refund is made.", [
                        'asset' => $first['asset'] ?? $m['sell_asset'], 'external_ref' => $first['tx_hash'], 'actual' => $total,
                        'source_b' => $received !== [] ? 'blockchain_deposit' : 'unmatched_deposits',
                    ]);
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $extra  external_ref, asset, expected, actual, difference, age_minutes, source_b
     * @return array<string,mixed>
     */
    private function finding(ReconciliationRecord $r, string $type, string $trigger, string $text, array $extra): array
    {
        $m = $r->metadata;

        return [
            'case_type' => $type,
            'order_id' => $m['order_id'],
            'internal_ref' => $m['order_uuid'],
            'external_ref' => $extra['external_ref'] ?? null,
            'provider' => $m['provider'],
            'provider_execution_id' => $m['provider_execution_id'],
            'asset' => $extra['asset'] ?? $m['sell_asset'],
            'expected' => $extra['expected'] ?? null,
            'actual' => $extra['actual'] ?? null,
            'difference' => $extra['difference'] ?? null,
            'age_minutes' => $extra['age_minutes'] ?? null,
            'source_b' => $extra['source_b'] ?? null,
            'description' => $text,
            'order_status' => $m['order_status'],
            'triggers' => [$trigger],
        ];
    }

    // ── Persistence ──────────────────────────────────────────────────────────

    /** @param array<string,mixed> $f  @return bool true when a case was created */
    private function persist(array $f): bool
    {
        $severity = $f['severity'];
        $evidence = [
            'case_key' => $f['case_type'].':'.$f['internal_ref'],
            'triggers' => $f['triggers'],
            'order_status' => $f['order_status'],
            'age_minutes' => $f['age_minutes'],
            'detector' => 'guest_order_reconciliation',
        ];
        if ($f['normalization'] !== null) {
            $evidence['severity_normalization'] = $f['normalization'];
        }

        $hours = (int) config("fintech.reconciliation.default_sla_hours.{$severity}", 24);

        try {
            $result = ReconciliationCase::openOrCreate((int) $f['order_id'], $f['case_type'], [
                'provider_identifier' => $f['provider'],
                'provider_transaction_id' => $f['provider_execution_id'],
                'severity' => $severity,
                'description' => $f['description'],
                'internal_ref' => $f['internal_ref'],
                'external_ref' => $f['external_ref'],
                'asset_code' => $f['asset'] !== '' ? $f['asset'] : null,
                'expected_amount' => $f['expected'],
                'actual_amount' => $f['actual'],
                'difference_amount' => $f['difference'],
                'source_a' => 'guest_order',
                'source_b' => $f['source_b'],
                'evidence' => $evidence,
                'opened_at' => now(),
                'sla_due_at' => now()->addHours($hours),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false; // a concurrent run created the same open case
        }

        if ($result['created'] && $severity === ReconciliationCase::SEVERITY_CRITICAL) {
            Log::critical('guest order reconciliation case', ['order_uuid' => $f['internal_ref'], 'case_type' => $f['case_type']]);
        } elseif ($result['created']) {
            Log::warning('guest order reconciliation case', ['order_uuid' => $f['internal_ref'], 'case_type' => $f['case_type'], 'severity' => $severity]);
        }

        return $result['created'];
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function age(?string $iso): int
    {
        return $iso === null ? 0 : (int) floor(Carbon::parse($iso)->diffInMinutes(now(), true));
    }

    private function positive(?string $amount): bool
    {
        return $amount !== null && is_numeric($amount) && bccomp($amount, '0', self::SCALE) === 1;
    }

    private function lessThan(?string $a, ?string $b): bool
    {
        return $a !== null && $b !== null && is_numeric($a) && is_numeric($b) && bccomp($a, $b, self::SCALE) === -1;
    }

    private function diff(?string $a, ?string $b): ?string
    {
        return ($a !== null && $b !== null && is_numeric($a) && is_numeric($b)) ? bcsub($a, $b, self::SCALE) : null;
    }

    private function assetDiffers(?string $a, ?string $b): bool
    {
        return $a !== null && $a !== '' && $b !== null && $b !== '' && strtoupper($a) !== strtoupper($b);
    }

    /** Only flags when both names are known and map to different networks (names differ between webhook and catalogue). */
    private function networkDiffers(?string $a, ?string $b): bool
    {
        $ca = self::NETWORK_ALIASES[strtoupper((string) $a)] ?? null;
        $cb = self::NETWORK_ALIASES[strtoupper((string) $b)] ?? null;

        return $ca !== null && $cb !== null && $ca !== $cb;
    }
}
