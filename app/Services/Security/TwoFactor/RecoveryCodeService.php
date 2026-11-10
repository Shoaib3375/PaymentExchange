<?php

namespace App\Services\Security\TwoFactor;

use App\Models\UserTwoFactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * RecoveryCodeService — generates, hashes, verifies, and consumes 2FA recovery codes.
 *
 * Recovery codes follow the format XXXX-XXXX-XXXX where X is an uppercase
 * alphanumeric character. They are individually bcrypt-hashed at rest.
 * Each code can only be used once (consumed slot is set to null).
 */
class RecoveryCodeService
{
    private const CODE_COUNT = 10;
    private const CHARSET    = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /**
     * Generate 10 unique recovery codes in XXXX-XXXX-XXXX format.
     *
     * @return string[]
     */
    public function generate(): array
    {
        $codes = [];

        for ($i = 0; $i < self::CODE_COUNT; $i++) {
            $codes[] = $this->generateCode();
        }

        return $codes;
    }

    /**
     * Hash each recovery code with bcrypt.
     *
     * @param  string[]  $codes  Plaintext recovery codes.
     * @return string[]          bcrypt hashes.
     */
    public function hash(array $codes): array
    {
        return array_map(fn (string $code) => Hash::make($code), $codes);
    }

    /**
     * Find a matching recovery code from the stored hashed list.
     *
     * Skips null slots (already consumed). Returns the array index on match,
     * false if no match is found.
     *
     * @param  string         $plain        Plaintext code submitted by user.
     * @param  array<int, string|null>  $hashedCodes  Hashed codes stored in DB.
     * @return int|false
     */
    public function verify(string $plain, array $hashedCodes): int|false
    {
        foreach ($hashedCodes as $index => $hashed) {
            if ($hashed === null) {
                continue;
            }

            if (Hash::check($plain, $hashed)) {
                return $index;
            }
        }

        return false;
    }

    /**
     * Consume (null out) a recovery code slot atomically.
     *
     * Re-fetches the record inside a transaction with a pessimistic lock
     * to prevent double-consumption under concurrent requests.
     *
     * @param  UserTwoFactor  $tf     The 2FA record.
     * @param  int            $index  The index of the code to consume.
     * @throws \RuntimeException if the slot is already null (already consumed).
     */
    public function consume(UserTwoFactor $tf, int $index): void
    {
        DB::transaction(function () use ($tf, $index): void {
            /** @var UserTwoFactor $locked */
            $locked = UserTwoFactor::where('id', $tf->id)->lockForUpdate()->firstOrFail();

            $codes = $locked->recovery_codes ?? [];

            if (! array_key_exists($index, $codes) || $codes[$index] === null) {
                throw new \RuntimeException('Recovery code slot ' . $index . ' is already consumed or does not exist.');
            }

            $codes[$index] = null;

            $locked->recovery_codes = $codes;
            $locked->save();
        });
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Generate a single recovery code in XXXX-XXXX-XXXX format.
     */
    private function generateCode(): string
    {
        $charset = self::CHARSET;
        $length  = strlen($charset);
        $parts   = [];

        for ($segment = 0; $segment < 3; $segment++) {
            $segment_chars = '';
            for ($j = 0; $j < 4; $j++) {
                $segment_chars .= $charset[random_int(0, $length - 1)];
            }
            $parts[] = $segment_chars;
        }

        return implode('-', $parts);
    }
}
