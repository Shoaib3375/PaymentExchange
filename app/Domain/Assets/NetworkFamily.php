<?php

namespace App\Domain\Assets;

/**
 * Network families that decide contract-address normalisation (D-16).
 * Stored in `networks.family`.
 */
enum NetworkFamily: string
{
    case Bitcoin = 'bitcoin';
    case Evm = 'evm';
    case Tron = 'tron';
    case Solana = 'solana';

    public function supportsContracts(): bool
    {
        return $this !== self::Bitcoin;
    }

    /**
     * Read-only fallback for networks whose `code`/`family` columns are not backfilled yet.
     * Keys are upper-case `networks.identifier` or canonical code values.
     * Unknown identifiers return null; nothing is guessed.
     *
     * @return array{code: string, family: self}|null
     */
    public static function fallbackFor(string $identifierOrCode): ?array
    {
        return match (strtoupper(trim($identifierOrCode))) {
            'BTC', 'BITCOIN' => ['code' => 'BTC', 'family' => self::Bitcoin],
            'ETH', 'ERC20' => ['code' => 'ETH', 'family' => self::Evm],
            'BSC', 'BEP20' => ['code' => 'BSC', 'family' => self::Evm],
            'POLYGON', 'MATIC' => ['code' => 'POLYGON', 'family' => self::Evm],
            'TRON', 'TRC20' => ['code' => 'TRON', 'family' => self::Tron],
            'SOLANA', 'SOL' => ['code' => 'SOLANA', 'family' => self::Solana],
            default => null,
        };
    }
}
