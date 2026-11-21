<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Models\LedgerAccount;

/**
 * Sub-ledger dimensions of a posting line: user, wallet, provider, treasury, exchange.
 * Plain ids (no foreign keys, see migration A). "exchange" is an exchange-operation id, never a
 * Guest Exchange reference; the owner confirms its referent (Q-M02-2).
 */
final class Dimensions
{
    public const COLUMNS = [
        'userId'     => 'dim_user_id',
        'walletId'   => 'dim_wallet_id',
        'providerId' => 'dim_provider_id',
        'treasuryId' => 'dim_treasury_id',
        'exchangeId' => 'dim_exchange_id',
    ];

    public function __construct(
        public readonly ?int $userId = null,
        public readonly ?int $walletId = null,
        public readonly ?int $providerId = null,
        public readonly ?int $treasuryId = null,
        public readonly ?int $exchangeId = null,
    ) {
        foreach (self::COLUMNS as $property => $_) {
            if ($this->{$property} !== null && $this->{$property} <= 0) {
                throw new InvalidAccountException("Dimension {$property} must be a positive id.");
            }
        }
    }

    /** Column => value map for ledger_postings (nulls included). */
    public function toColumns(): array
    {
        $out = [];
        foreach (self::COLUMNS as $property => $column) {
            $out[$column] = $this->{$property};
        }

        return $out;
    }

    /**
     * Fill dimensions that the account implies (owner and account-level defaults) and reject
     * contradictions, such as a user dimension that differs from the account's user owner.
     */
    public function resolveFor(LedgerAccount $account): self
    {
        $userId = $this->userId;
        if ($account->owner_type === 'user') {
            if ($userId !== null && $userId !== (int) $account->owner_id) {
                throw new InvalidAccountException('Line user dimension contradicts the account owner.');
            }
            $userId = (int) $account->owner_id;
        }

        $providerId = $this->resolveDefault($this->providerId, $account->dim_provider_id, 'provider')
            ?? ($account->owner_type === 'provider' ? (int) $account->owner_id : null);
        if ($account->owner_type === 'provider' && $this->providerId !== null && $this->providerId !== (int) $account->owner_id) {
            throw new InvalidAccountException('Line provider dimension contradicts the account owner.');
        }

        return new self(
            $userId,
            $this->walletId,
            $providerId,
            $this->resolveDefault($this->treasuryId, $account->dim_treasury_id, 'treasury'),
            $this->resolveDefault($this->exchangeId, $account->dim_exchange_id, 'exchange'),
        );
    }

    private function resolveDefault(?int $line, mixed $accountValue, string $name): ?int
    {
        $accountValue = $accountValue === null ? null : (int) $accountValue;
        if ($line !== null && $accountValue !== null && $line !== $accountValue) {
            throw new InvalidAccountException("Line {$name} dimension contradicts the account dimension.");
        }

        return $line ?? $accountValue;
    }
}
