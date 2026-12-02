<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\GuestFlowNotPostableException;
use App\Domain\Ledger\Exceptions\IdempotencyConflictException;
use App\Domain\Ledger\Exceptions\InsufficientBalanceException;
use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\InvalidReferenceException;
use App\Domain\Ledger\Exceptions\NoOpenPeriodException;
use App\Domain\Ledger\Exceptions\ReversalException;
use App\Domain\Ledger\Exceptions\UnbalancedJournalException;
use App\Domain\Money\AssetId;
use App\Domain\Money\Money;
use App\Models\Currency;
use App\Models\LedgerAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The only writer of v2 ledger data (FE-M02, shadow build). Not called by any live flow.
 *
 * Every operation runs in one database transaction:
 *   gate -> static validation -> reference validation -> idempotency pre-check ->
 *   locks (original journal, period, accounts ascending by id) -> idempotency re-check under lock ->
 *   account/asset validation -> per-asset balance -> non-negative check ->
 *   insert pending journal (ON CONFLICT on the idempotency key) -> insert lines ->
 *   pending to posted (database trigger re-validates) -> audit evidence -> outbox event.
 * Any failure rolls back journal, lines, audit row and outbox event together.
 *
 * Lock order (D-M02-5), the same for every path: original journal, then the open period
 * (FOR SHARE; closing takes FOR UPDATE), then accounts ascending by id.
 *
 * Reservations (balance holds) are off-ledger and never read or written here (INV-HOLD-1).
 * AGIO and AI actors are rejected (INV-AGIO-1). Guest orders are rejected (INV-GUEST-1).
 */
class LedgerPostingService
{
    private const POST_KINDS = ['standard', 'fx_conversion', 'opening_balance', 'reclass'];
    private const MANUAL_KINDS = ['opening_balance', 'reclass'];
    private const REASON_KINDS = ['reversal', 'correction', 'adjustment', 'opening_balance', 'reclass'];

    private LedgerAssetResolver $assets;
    private LedgerOutboxWriter $outbox;
    private LedgerAuditWriter $audit;
    private LedgerBalanceReader $balances;

    public function __construct(
        ?LedgerAssetResolver $assets = null,
        ?LedgerOutboxWriter $outbox = null,
        ?LedgerAuditWriter $audit = null,
        ?LedgerBalanceReader $balances = null,
    ) {
        $this->assets = $assets ?? new LedgerAssetResolver();
        $this->outbox = $outbox ?? new OutboxTableWriter();
        $this->audit = $audit ?? new LedgerAuditWriter(app(\App\Domain\Audit\FinancialAuditWriter::class));
        $this->balances = $balances ?? new LedgerBalanceReader($this->assets);
    }

    // ── Public API ───────────────────────────────────────────────────────────

    /**
     * Post a balanced journal.
     *
     * @throws \App\Domain\Ledger\Exceptions\LedgerException on any rule violation
     */
    public function post(JournalDraft $draft): PostingResult
    {
        LedgerFlags::assertEnabled();
        $this->validateDraft($draft, self::POST_KINDS);
        $this->validateReference($draft->referenceType, $draft->referenceId);

        $hash = $this->hashOf($draft, []);
        if (($replay = $this->findReplay($draft->idempotencyKey, $hash)) !== null) {
            return $replay;
        }

        return $this->atomic(fn () => $this->commit($draft, $hash, null));
    }

    /**
     * Full reversal: mirrors every line (sides swapped) in a new journal booked now, and marks the
     * original `reversed`. Refused for a reversal, an already reversed journal, or while an
     * un-reversed correction/adjustment exists (PROPOSED rule, Q-M02-3).
     */
    public function reverse(string $originalPostingReference, CorrectionRequest $request): PostingResult
    {
        LedgerFlags::assertEnabled();
        $original = $this->findOriginal($originalPostingReference);
        $lines = $this->mirroredLines($original->id);
        $draft = $this->derivedDraft($original, 'reversal', $request, $lines, 'Reversal of ' . $originalPostingReference);
        $this->validateDraft($draft, ['reversal']);

        $hash = $this->hashOf($draft, ['original' => $originalPostingReference]);
        if (($replay = $this->findReplay($draft->idempotencyKey, $hash)) !== null) {
            return $replay;
        }
        $this->assertOriginalUsable($original, 'reversal');

        return $this->atomic(fn () => $this->commit($draft, $hash, $original));
    }

    /**
     * Partial correction: the caller supplies balanced compensating lines. The original stays
     * `posted`; the new journal links to it through adjustment_of_id and reuses its reference.
     */
    public function correct(string $originalPostingReference, JournalDraft $compensating): PostingResult
    {
        LedgerFlags::assertEnabled();

        // FE-M09b shadow gate: when governance is enforced, ledger corrections require a
        // pre-approved LEDGER_CORRECTION maker-checker request keyed on the posting reference.
        if (config('fintech.governance.enforce')) {
            $approved = \App\Models\ApprovalRequest::where('status', 'APPROVED')
                ->where('operation_type', 'LEDGER_CORRECTION')
                ->where('payload->correction_reference', $originalPostingReference)
                ->exists();
            if (!$approved) {
                throw new \DomainException('Governance approval required for ledger corrections.');
            }
        }

        $original = $this->findOriginal($originalPostingReference);
        $draft = $compensating->with([
            'entryKind'      => 'correction',
            'referenceType'  => $original->reference_type,
            'referenceId'    => (int) $original->reference_id,
            'rateSnapshotId' => $compensating->rateSnapshotId ?? ($original->rate_snapshot_id !== null ? (int) $original->rate_snapshot_id : null),
        ]);
        $this->validateDraft($draft, ['correction']);

        $hash = $this->hashOf($draft, ['original' => $originalPostingReference]);
        if (($replay = $this->findReplay($draft->idempotencyKey, $hash)) !== null) {
            return $replay;
        }
        $this->assertOriginalUsable($original, 'correction');

        return $this->atomic(fn () => $this->commit($draft, $hash, $original));
    }

    /**
     * Difference adjustment: the caller gives the corrected TARGET net position per account and
     * dimension (side D or C with the target amount, zero allowed). Every account of the
     * original must appear. Only the delta against the original's net is posted. A zero delta is
     * refused.
     *
     * @param list<JournalLine> $targetLines
     */
    public function adjustDifference(string $originalPostingReference, array $targetLines, CorrectionRequest $request): PostingResult
    {
        LedgerFlags::assertEnabled();
        $original = $this->findOriginal($originalPostingReference);
        $lines = $this->deltaLines($original, $targetLines);
        $draft = $this->derivedDraft($original, 'adjustment', $request, $lines, 'Adjustment of ' . $originalPostingReference);
        $this->validateDraft($draft, ['adjustment']);

        $hash = $this->hashOf($draft, ['original' => $originalPostingReference]);
        if (($replay = $this->findReplay($draft->idempotencyKey, $hash)) !== null) {
            return $replay;
        }
        $this->assertOriginalUsable($original, 'adjustment');

        return $this->atomic(fn () => $this->commit($draft, $hash, $original));
    }

    // ── Transaction wrapper ──────────────────────────────────────────────────

    /**
     * One DB transaction with the write scope raised. Laravel retries a deadlock up to 3 times
     * when this is the outermost transaction; the idempotency key makes a retry safe.
     */
    private function atomic(callable $work): PostingResult
    {
        return DB::transaction(fn () => LedgerWriteScope::run($work), 3);
    }

    // ── Commit (inside the transaction) ──────────────────────────────────────

    private function commit(JournalDraft $d, string $hash, ?object $originalRow): PostingResult
    {
        $kind = $d->entryKind;
        $original = null;

        // (a) original journal first
        if ($originalRow !== null) {
            $original = DB::selectOne('SELECT * FROM journal_entries WHERE id = ? FOR UPDATE', [$originalRow->id]);
            if (($replay = $this->findReplay($d->idempotencyKey, $hash)) !== null) {
                return $replay;
            }
            $this->assertOriginalUsable($original, $kind);
        }

        // (b) open period containing the booking time, FOR SHARE
        $bookedAt = CarbonImmutable::now('UTC');
        $period = DB::selectOne(
            "SELECT id, code FROM accounting_periods WHERE status = 'open' AND starts_at <= ? AND ends_at > ?"
            . ' ORDER BY starts_at LIMIT 1 FOR SHARE',
            [$this->ts($bookedAt), $this->ts($bookedAt)],
        );
        if ($period === null) {
            throw new NoOpenPeriodException('No open accounting period contains the booking time.');
        }

        // (c) accounts ascending by id
        $ids = array_values(array_unique(array_map(static fn (JournalLine $l) => $l->accountId, $d->lines)));
        sort($ids);
        $accounts = LedgerAccount::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($ids as $id) {
            if (! $accounts->has($id)) {
                throw new InvalidAccountException("Ledger account {$id} does not exist.");
            }
        }

        // Replay check again under the locks: a concurrent twin has committed by now.
        if (($replay = $this->findReplay($d->idempotencyKey, $hash)) !== null) {
            return $replay;
        }

        $resolved = $this->validateAccountsAndLines($d, $accounts, $original);
        $groups = $this->assertBalancedPerAsset($d, $resolved, $original);
        $this->assertNonNegative($resolved);

        // Persist: pending journal, lines, then the pending -> posted transition.
        $reference = 'LJ-' . Str::ulid();
        $uuid = (string) Str::uuid();
        $now = $this->ts($bookedAt);
        $valueDate = ($d->valueDate ?? $bookedAt)->format('Y-m-d');
        $linkColumns = $this->linkColumns($kind, $original);

        try {
            $row = DB::selectOne(
                'INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, reversal_of,'
                . ' actor_type, actor_id, engine, idempotency_key, content_hash, posting_reference, entry_kind,'
                . ' booked_at, value_date, accounting_period_id, adjustment_of_id, reason, approver_type, approver_id,'
                . ' correlation_id, workflow_id, source_event_id, rate_snapshot_id, created_at, updated_at)'
                . " VALUES (?, ?, ?, ?, 'pending', ?, ?, ?, 'v2', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                . ' ON CONFLICT (idempotency_key) DO NOTHING RETURNING id',
                [
                    $uuid, $d->referenceType, $d->referenceId, $d->description, $linkColumns['reversal_of'],
                    $d->actorType, $d->actorId, $d->idempotencyKey, $hash, $reference, $kind,
                    $now, $valueDate, $period->id, $linkColumns['adjustment_of_id'], $d->reason, $d->approverType, $d->approverId,
                    $d->correlationId, $d->workflowId, $d->sourceEventId, $d->rateSnapshotId, $now, $now,
                ],
            );
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505' && str_contains($e->getMessage(), 'je_v2_one_reversal_per_original')) {
                throw new ReversalException('The original journal already has a reversal.', 0, $e);
            }
            throw $e;
        }

        if ($row === null) {
            // A concurrent transaction with the same key won the unique index.
            $replay = $this->findReplay($d->idempotencyKey, $hash);
            if ($replay === null) {
                throw new IdempotencyConflictException('Idempotency key conflict.');
            }

            return $replay;
        }
        $journalId = (int) $row->id;

        $rows = [];
        foreach (array_values($d->lines) as $i => $line) {
            $account = $accounts[$line->accountId];
            $dims = $resolved[$i]['dimensions']->toColumns();
            $rows[] = array_merge([
                'journal_entry_id'  => $journalId,
                'ledger_account_id' => $account->id,
                'debit'             => $line->side === 'D' ? $line->amount->toString() : '0',
                'credit'            => $line->side === 'C' ? $line->amount->toString() : '0',
                'currency_id'       => $account->currency_id,
                'description'       => $line->description,
                'line_no'           => $i + 1,
                'created_at'        => $now,
            ], $dims);
        }
        DB::table('ledger_postings')->insert($rows);

        DB::update(
            "UPDATE journal_entries SET status = 'posted', posted_at = ?, updated_at = ? WHERE id = ? AND status = 'pending'",
            [$now, $now, $journalId],
        );

        if ($kind === 'reversal') {
            DB::update(
                "UPDATE journal_entries SET status = 'reversed', reversed_by_id = ?, reversed_at = ?, reversal_reason = ?,"
                . " updated_at = ? WHERE id = ? AND status = 'posted'",
                [$journalId, $now, $d->reason, $now, $original->id],
            );
        }

        $assetTotals = [];
        foreach ($groups as $assetKey => $g) {
            $assetTotals[$assetKey] = $g['debit']->toString();
        }
        $originalRef = $original?->posting_reference;

        $this->audit->write(
            match ($kind) {
                'reversal'              => 'journal_reversed',
                'correction', 'adjustment' => 'journal_adjusted',
                default                 => 'journal_posted',
            },
            $journalId,
            (int) $period->id,
            $d->actorType,
            $d->actorId,
            $d->approverType,
            $d->approverId,
            $d->reason,
            $hash,
            $d->correlationId,
            array_filter([
                'posting_reference'          => $reference,
                'entry_kind'                 => $kind,
                'reference_type'             => $d->referenceType,
                'reference_id'               => $d->referenceId,
                'period'                     => $period->code,
                'original_posting_reference' => $originalRef,
                'assets'                     => $assetTotals,
            ], static fn ($v) => $v !== null),
        );

        $data = [
            'posting_reference' => $reference,
            'entry_kind'        => $kind,
            'reference_type'    => $d->referenceType,
            'reference_id'      => $d->referenceId,
            'assets'            => $assetTotals,
            'period'            => $period->code,
            'booked_at'         => $bookedAt->format('Y-m-d\TH:i:s.u\Z'),
        ];
        if ($kind === 'reversal') {
            $data['reversal_of'] = $originalRef;
        } elseif ($originalRef !== null) {
            $data['adjustment_of'] = $originalRef;
        }
        $this->outbox->write(
            match ($kind) {
                'reversal'              => 'ledger.journal.reversed',
                'correction', 'adjustment' => 'ledger.journal.adjusted',
                default                 => 'ledger.journal.posted',
            },
            'journal_entry',
            $uuid,
            $data,
            $d->correlationId,
        );

        return new PostingResult($journalId, $uuid, $reference, $hash, $bookedAt, (string) $period->code, false);
    }

    // ── Static validation ────────────────────────────────────────────────────

    /** @param list<string> $allowedKinds */
    private function validateDraft(JournalDraft $d, array $allowedKinds): void
    {
        if (preg_match('/\A[A-Za-z0-9:_\-.]{8,191}\z/', $d->idempotencyKey) !== 1) {
            throw new InvalidJournalException('Idempotency key must be 8 to 191 characters of [A-Za-z0-9:_-.].');
        }
        if (! in_array($d->entryKind, $allowedKinds, true)) {
            throw new InvalidJournalException("Entry kind {$d->entryKind} is not allowed here.");
        }
        if (in_array($d->entryKind, self::MANUAL_KINDS, true) && ! config('fintech.ledger.allow_manual_kinds', false)) {
            throw new InvalidJournalException("Entry kind {$d->entryKind} is disabled (fintech.ledger.allow_manual_kinds).");
        }
        if (trim($d->description) === '' || strlen($d->description) > 255) {
            throw new InvalidJournalException('Description is required and at most 255 characters.');
        }
        ActorRules::assert($d->actorType, $d->actorId, 'actor');
        if ($d->approverType !== null || $d->approverId !== null) {
            if ($d->approverType === null || $d->approverId === null) {
                throw new InvalidJournalException('Approver type and id must be given together.');
            }
            ActorRules::assert($d->approverType, $d->approverId, 'approver');
        }
        if (in_array($d->entryKind, self::REASON_KINDS, true)) {
            if ($d->reason === null || trim($d->reason) === '') {
                throw new InvalidJournalException("A reason is required for {$d->entryKind}.");
            }
            if (config('fintech.ledger.require_approver', true)) {
                if ($d->approverType === null) {
                    throw new InvalidJournalException("An approver is required for {$d->entryKind}.");
                }
                if ($d->approverType === $d->actorType && $d->approverId === $d->actorId) {
                    throw new InvalidJournalException('The approver must differ from the actor.');
                }
            }
        }

        $max = (int) config('fintech.ledger.max_lines', 100);
        if (count($d->lines) < 2 || count($d->lines) > $max) {
            throw new InvalidJournalException("A journal needs between 2 and {$max} lines.");
        }
        $scale = LedgerFlags::amountScale();
        $assetKeys = [];
        foreach ($d->lines as $line) {
            if (! $line instanceof JournalLine) {
                throw new InvalidJournalException('Lines must be JournalLine instances.');
            }
            if (! $line->amount->isPositive()) {
                throw new InvalidJournalException('Every line amount must be greater than zero.');
            }
            if (LedgerAmounts::significantScale($line->amount) > $scale) {
                throw new InvalidJournalException("Amount has more than {$scale} decimal places (fintech.ledger.amount_scale).");
            }
            $assetKeys[$line->amount->asset()->key] = true;
        }
        if ($d->entryKind === 'fx_conversion') {
            if (count($assetKeys) < 2) {
                throw new InvalidJournalException('An fx_conversion journal needs at least two assets.');
            }
            if ($d->rateSnapshotId === null) {
                throw new InvalidJournalException('An fx_conversion journal needs a rate snapshot.');
            }
        }

        if ($d->valueDate !== null) {
            $today = CarbonImmutable::now('UTC')->startOfDay();
            $value = $d->valueDate->utc()->startOfDay();
            $oldest = $today->subDays((int) config('fintech.ledger.max_backdate_days', 31));
            if ($value->greaterThan($today) || $value->lessThan($oldest)) {
                throw new InvalidJournalException('Value date is outside the allowed window.');
            }
        }
    }

    private function validateReference(string $type, int $id): void
    {
        if (stripos($type, 'guest') !== false) {
            throw new GuestFlowNotPostableException('Guest flows are never posted to the ledger.');
        }
        $types = (array) config('fintech.ledger.reference_types', []);
        if (! array_key_exists($type, $types)) {
            throw new InvalidReferenceException("Reference type {$type} is not allowed.");
        }
        if ($id <= 0) {
            throw new InvalidReferenceException('Reference id must be positive.');
        }
        $table = $types[$type];
        if ($table === null) {
            return;
        }
        $row = DB::table($table)->useWritePdo()->where('id', $id)->first();
        if ($row === null) {
            throw new InvalidReferenceException("Source {$type} #{$id} does not exist.");
        }
        if ($table === 'orders' && $row->user_id === null) {
            throw new GuestFlowNotPostableException('Guest orders are never posted to the ledger.');
        }
    }

    // ── Account, asset and balance validation (under lock) ───────────────────

    /**
     * @param \Illuminate\Support\Collection<int,LedgerAccount> $accounts
     * @return list<array{account:LedgerAccount, asset:AssetId, dimensions:Dimensions}>
     */
    private function validateAccountsAndLines(JournalDraft $d, $accounts, ?object $original): array
    {
        $currencies = Currency::query()->whereIn('id', $accounts->pluck('currency_id')->unique())->get()->keyBy('id');
        $resolved = [];
        foreach (array_values($d->lines) as $line) {
            /** @var LedgerAccount $account */
            $account = $accounts[$line->accountId];
            if (! $account->isV2() || ! $account->active) {
                throw new InvalidAccountException("Account {$account->id} is not an active v2 account.");
            }
            if ($account->accountType === null || ! $account->accountType->isUsable()) {
                throw new InvalidAccountException("Account type of account {$account->id} is not enabled.");
            }
            $currency = $currencies[$account->currency_id] ?? null;
            if ($currency === null || $currency->status !== 'active') {
                throw new InvalidAccountException("Currency of account {$account->id} is not active.");
            }
            if ($currency->legacy_pooled && $d->entryKind !== 'reclass') {
                throw new InvalidAccountException('Legacy pooled assets are only usable by reclass journals.');
            }
            $account->setRelation('currency', $currency);
            $asset = $this->assets->assetIdFor($currency);
            if (! $line->amount->asset()->equals($asset)) {
                throw new InvalidJournalException("Line asset does not match the asset of account {$account->id}.");
            }
            $dimensions = $line->dimensions->resolveFor($account);
            $this->assertDimensionsExist($dimensions);
            $resolved[] = ['account' => $account, 'asset' => $asset, 'dimensions' => $dimensions, 'line' => $line];
        }

        return $resolved;
    }

    private function assertDimensionsExist(Dimensions $dims): void
    {
        $tables = ['userId' => 'users', 'walletId' => 'wallets', 'providerId' => 'liquidity_providers'];
        foreach ($tables as $property => $table) {
            if ($dims->{$property} !== null && ! DB::table($table)->where('id', $dims->{$property})->exists()) {
                throw new InvalidAccountException("Dimension {$property} {$dims->{$property}} does not exist.");
            }
        }
    }

    /**
     * Debits equal credits per asset, both positive. Multi-asset journals need fx_conversion (or a
     * correction path of one) and an FX_CLEARING account in every asset group. Assets are never
     * compared with each other.
     *
     * @param list<array{account:LedgerAccount, asset:AssetId, dimensions:Dimensions, line:JournalLine}> $resolved
     * @return array<string,array{debit:Money,credit:Money}> keyed by asset key
     */
    private function assertBalancedPerAsset(JournalDraft $d, array $resolved, ?object $original): array
    {
        $groups = [];
        $clearing = [];
        foreach ($resolved as $r) {
            $key = $r['asset']->key;
            $groups[$key] ??= ['debit' => Money::zero($r['asset']), 'credit' => Money::zero($r['asset'])];
            $side = $r['line']->side === 'D' ? 'debit' : 'credit';
            $groups[$key][$side] = $groups[$key][$side]->add($r['line']->amount);
            if ($r['account']->account_type_code === 'FX_CLEARING') {
                $clearing[$key] = true;
            }
        }
        if (count($groups) > 1) {
            $fxContext = $d->entryKind === 'fx_conversion' || ($original !== null && $original->rate_snapshot_id !== null);
            if (! $fxContext) {
                throw new InvalidJournalException('A journal spanning several assets must be an fx_conversion.');
            }
            if ($d->entryKind === 'fx_conversion') {
                if ($d->rateSnapshotId === null || ! DB::table('rate_snapshots')->where('id', $d->rateSnapshotId)->exists()) {
                    throw new InvalidJournalException('The rate snapshot of an fx_conversion must exist.');
                }
                foreach (array_keys($groups) as $key) {
                    if (! isset($clearing[$key])) {
                        throw new InvalidJournalException("The {$key} group of an fx_conversion needs an FX_CLEARING account.");
                    }
                }
            }
        }
        foreach ($groups as $key => $g) {
            if (! $g['debit']->isPositive() || ! $g['credit']->isPositive() || ! $g['debit']->equals($g['credit'])) {
                throw new UnbalancedJournalException("Journal is not balanced for asset {$key}.");
            }
        }

        return $groups;
    }

    /**
     * Accounts that may not go negative must stay at or above zero when this journal lowers them.
     * Balances are read after the account locks, so concurrent debits cannot overdraw.
     *
     * @param list<array{account:LedgerAccount, asset:AssetId, dimensions:Dimensions, line:JournalLine}> $resolved
     */
    private function assertNonNegative(array $resolved): void
    {
        $delta = [];
        $meta = [];
        foreach ($resolved as $r) {
            $account = $r['account'];
            if ($account->allow_negative) {
                continue;
            }
            $sign = $r['line']->side === $account->normal_side ? 1 : -1;
            $amount = $sign === 1 ? $r['line']->amount : $r['line']->amount->negate();
            $delta[$account->id] = isset($delta[$account->id]) ? $delta[$account->id]->add($amount) : $amount;
            $meta[$account->id] = [$account, $r['asset']];
        }
        foreach ($delta as $id => $change) {
            if (! $change->isNegative()) {
                continue;
            }
            [$account, $asset] = $meta[$id];
            $after = $this->balances->balance($account, $asset)->add($change);
            if ($after->isNegative()) {
                throw new InsufficientBalanceException("Account {$id} cannot go below zero.");
            }
        }
    }

    // ── Idempotency ──────────────────────────────────────────────────────────

    private function findReplay(string $key, string $hash): ?PostingResult
    {
        $row = DB::table('journal_entries as j')
            ->useWritePdo()
            ->leftJoin('accounting_periods as p', 'p.id', '=', 'j.accounting_period_id')
            ->where('j.idempotency_key', $key)
            ->first(['j.id', 'j.uuid', 'j.posting_reference', 'j.content_hash', 'j.booked_at', 'j.status', 'p.code as period_code']);
        if ($row === null) {
            return null;
        }
        if ($row->content_hash !== $hash) {
            throw new IdempotencyConflictException('Idempotency key was already used with different content.');
        }
        if (! in_array($row->status, ['posted', 'reversed'], true)) {
            throw new IdempotencyConflictException('Idempotency key belongs to a journal that is not posted.');
        }

        return new PostingResult(
            (int) $row->id,
            (string) $row->uuid,
            (string) $row->posting_reference,
            (string) $row->content_hash,
            CarbonImmutable::parse($row->booked_at)->utc(),
            (string) $row->period_code,
            true,
        );
    }

    /** @param array<string,mixed> $extra */
    private function hashOf(JournalDraft $d, array $extra): string
    {
        return ContentHasher::hash(
            $d->entryKind,
            $d->referenceType,
            $d->referenceId,
            $d->valueDate?->utc()->format('Y-m-d'),
            $d->lines,
            $extra + ['rate_snapshot' => $d->rateSnapshotId],
        );
    }

    // ── Reversal, correction and adjustment helpers ──────────────────────────

    private function findOriginal(string $postingReference): object
    {
        $row = DB::table('journal_entries')->useWritePdo()->where('posting_reference', $postingReference)->where('engine', 'v2')->first();
        if ($row === null) {
            throw new ReversalException('Original v2 journal not found.');
        }

        return $row;
    }

    private function assertOriginalUsable(object $original, string $newKind): void
    {
        if ($original->status !== 'posted') {
            throw new ReversalException("The original journal is {$original->status}, not posted.");
        }
        if ($original->entry_kind === 'reversal') {
            throw new ReversalException('A reversal cannot be reversed, corrected or adjusted.');
        }
        if ($newKind === 'reversal') {
            $open = DB::table('journal_entries')->useWritePdo()
                ->where('adjustment_of_id', $original->id)
                ->where('status', 'posted')
                ->exists();
            if ($open) {
                throw new ReversalException('Reverse the corrections and adjustments of this journal first.');
            }
        }
    }

    /** @return array{reversal_of:?int, adjustment_of_id:?int} */
    private function linkColumns(string $kind, ?object $original): array
    {
        return [
            'reversal_of'      => $kind === 'reversal' ? (int) $original->id : null,
            'adjustment_of_id' => in_array($kind, ['correction', 'adjustment'], true) ? (int) $original->id : null,
        ];
    }

    /** @param list<JournalLine> $lines */
    private function derivedDraft(object $original, string $kind, CorrectionRequest $r, array $lines, string $description): JournalDraft
    {
        return new JournalDraft(
            idempotencyKey: $r->idempotencyKey,
            entryKind: $kind,
            referenceType: $original->reference_type,
            referenceId: (int) $original->reference_id,
            description: $description,
            lines: $lines,
            actorType: $r->actorType,
            actorId: $r->actorId,
            approverType: $r->approverType,
            approverId: $r->approverId,
            reason: $r->reason,
            valueDate: $r->valueDate,
            correlationId: $r->correlationId,
            workflowId: $r->workflowId,
            sourceEventId: $r->sourceEventId,
            rateSnapshotId: $original->rate_snapshot_id !== null ? (int) $original->rate_snapshot_id : null,
        );
    }

    /**
     * Every posting of a journal as a line with the sides swapped (full mirror, no netting).
     *
     * @return list<JournalLine>
     */
    private function mirroredLines(int $journalId): array
    {
        $postings = DB::table('ledger_postings')->useWritePdo()->where('journal_entry_id', $journalId)
            ->orderBy('line_no')->orderBy('id')->get();
        $currencies = Currency::query()->whereIn('id', $postings->pluck('currency_id')->unique())->get()->keyBy('id');
        $lines = [];
        foreach ($postings as $p) {
            $asset = $this->assets->assetIdFor($currencies[$p->currency_id]);
            $isDebit = preg_match('/\A0(\.0*)?\z/', (string) $p->debit) !== 1;
            $amount = LedgerAmounts::fromStored($asset, $isDebit ? $p->debit : $p->credit);
            $dims = new Dimensions(
                $p->dim_user_id !== null ? (int) $p->dim_user_id : null,
                $p->dim_wallet_id !== null ? (int) $p->dim_wallet_id : null,
                $p->dim_provider_id !== null ? (int) $p->dim_provider_id : null,
                $p->dim_treasury_id !== null ? (int) $p->dim_treasury_id : null,
                $p->dim_exchange_id !== null ? (int) $p->dim_exchange_id : null,
            );
            $lines[] = new JournalLine((int) $p->ledger_account_id, $amount, $isDebit ? 'C' : 'D', $dims, $p->description);
        }

        return $lines;
    }

    /**
     * Net position of the original journal per account (dimensions of the first posting are kept). Signed: the returned
     * side is the net side and the amount is the absolute net.
     *
     * @return list<array{account_id:int, side:string, amount:Money, dimensions:Dimensions, key:string, signed:Money}>
     */
    private function originalNets(int $journalId): array
    {
        $postings = DB::table('ledger_postings')->useWritePdo()->where('journal_entry_id', $journalId)->orderBy('line_no')->orderBy('id')->get();
        $currencies = Currency::query()->whereIn('id', $postings->pluck('currency_id')->unique())->get()->keyBy('id');
        $nets = [];
        foreach ($postings as $p) {
            $asset = $this->assets->assetIdFor($currencies[$p->currency_id]);
            $debit = LedgerAmounts::fromStored($asset, $p->debit);
            $credit = LedgerAmounts::fromStored($asset, $p->credit);
            $signed = $debit->subtract($credit);
            $dims = new Dimensions(
                $p->dim_user_id !== null ? (int) $p->dim_user_id : null,
                $p->dim_wallet_id !== null ? (int) $p->dim_wallet_id : null,
                $p->dim_provider_id !== null ? (int) $p->dim_provider_id : null,
                $p->dim_treasury_id !== null ? (int) $p->dim_treasury_id : null,
                $p->dim_exchange_id !== null ? (int) $p->dim_exchange_id : null,
            );
            $key = (string) $p->ledger_account_id;
            if (isset($nets[$key])) {
                $nets[$key]['signed'] = $nets[$key]['signed']->add($signed);
            } else {
                $nets[$key] = ['account_id' => (int) $p->ledger_account_id, 'dimensions' => $dims, 'key' => $key, 'signed' => $signed];
            }
        }
        $out = [];
        foreach ($nets as $n) {
            if ($n['signed']->isZero()) {
                continue;
            }
            $n['side'] = $n['signed']->isPositive() ? 'D' : 'C';
            $n['amount'] = $n['signed']->abs();
            $out[] = $n;
        }

        return $out;
    }

    /**
     * Lines that move the original's net position to the target position.
     *
     * @param list<JournalLine> $targetLines
     * @return list<JournalLine>
     */
    private function deltaLines(object $original, array $targetLines): array
    {
        $originals = [];
        foreach ($this->originalNets($original->id) as $n) {
            $originals[$n['key']] = $n;
        }
        $targets = [];
        foreach ($targetLines as $t) {
            if (! $t instanceof JournalLine) {
                throw new InvalidJournalException('Target lines must be JournalLine instances.');
            }
            $key = (string) $t->accountId;
            if (isset($targets[$key])) {
                throw new InvalidJournalException('Each account may appear once in the targets.');
            }
            $targets[$key] = $t;
        }
        foreach (array_keys($originals) as $key) {
            if (! isset($targets[$key])) {
                throw new ReversalException('Every account of the original needs an explicit target (use zero to clear it).');
            }
        }
        $lines = [];
        foreach ($targets as $key => $t) {
            $target = $t->side === 'D' ? $t->amount : $t->amount->negate();
            $current = isset($originals[$key]) ? $originals[$key]['signed'] : Money::zero($t->amount->asset());
            $delta = $target->subtract($current);
            if ($delta->isZero()) {
                continue;
            }
            $dims = array_filter($t->dimensions->toColumns(), static fn ($v) => $v !== null) === [] && isset($originals[$key])
                ? $originals[$key]['dimensions']
                : $t->dimensions;
            $lines[] = new JournalLine($t->accountId, $delta->abs(), $delta->isPositive() ? 'D' : 'C', $dims, $t->description);
        }
        if ($lines === []) {
            throw new ReversalException('The adjustment has a zero difference.');
        }

        return $lines;
    }

    private function ts(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i:s.uP');
    }
}
