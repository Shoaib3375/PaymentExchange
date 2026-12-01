<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\NonAuthoritativeActorException;

/**
 * Who may act on the ledger. AGIO is non-authoritative (INV-AGIO-1): it may detect, investigate
 * and propose, but it never posts, reverses, adjusts, closes periods or approves.
 */
final class ActorRules
{
    public const TYPES = ['system', 'user', 'admin', 'provider'];

    /**
     * @throws NonAuthoritativeActorException for AGIO
     * @throws InvalidJournalException        for any other invalid actor
     */
    public static function assert(string $type, ?int $id, string $role): void
    {
        if (stripos($type, 'agio') !== false) {
            throw new NonAuthoritativeActorException("AGIO may not act as {$role} on the ledger.");
        }
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidJournalException("Unknown {$role} type.");
        }
        if (in_array($type, ['user', 'admin'], true) && ($id === null || $id <= 0)) {
            throw new InvalidJournalException("The {$role} needs a positive id.");
        }
        if ($id !== null && $id <= 0) {
            throw new InvalidJournalException("The {$role} id must be positive.");
        }
    }
}
