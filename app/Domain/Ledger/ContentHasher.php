<?php

namespace App\Domain\Ledger;

/**
 * Canonical content hash of a journal (idempotency fingerprint). Actor, description and trace
 * ids are excluded so a retry from another worker with different trace ids is still a replay.
 */
final class ContentHasher
{
    /**
     * @param list<JournalLine> $lines
     * @param array<string,mixed> $extra links such as the original posting reference
     */
    public static function hash(
        string $entryKind,
        string $referenceType,
        int $referenceId,
        ?string $valueDate,
        array $lines,
        array $extra = [],
    ): string {
        $canonicalLines = array_map(static fn (JournalLine $l) => [
            'account_id' => $l->accountId,
            'side'       => $l->side,
            'asset'      => $l->amount->asset()->key,
            'amount'     => $l->amount->toString(),
            'dims'       => $l->dimensions->toColumns(),
        ], $lines);
        usort($canonicalLines, static fn (array $a, array $b) => [$a['account_id'], $a['side'], $a['amount'], json_encode($a['dims'])]
            <=> [$b['account_id'], $b['side'], $b['amount'], json_encode($b['dims'])]);
        ksort($extra);

        return hash('sha256', json_encode([
            'kind'  => $entryKind,
            'ref'   => [$referenceType, $referenceId],
            'value' => $valueDate,
            'extra' => $extra,
            'lines' => $canonicalLines,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}