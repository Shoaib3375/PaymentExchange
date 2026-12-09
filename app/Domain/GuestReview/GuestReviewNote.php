<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

/**
 * Operator free-text note and reason-code validation.
 *
 * Operators must NOT paste personal data (names, emails, phone numbers, ID numbers, wallet addresses, tx hashes)
 * into notes. This class strips control characters, bounds the length and rejects the obvious patterns.
 * The patterns are a heuristic safety net, not a guarantee: the SOP is the real control.
 */
final class GuestReviewNote
{
    public const MAX_LENGTH = 500;

    public const REFUND_REASONS = ['LATE_DEPOSIT', 'PROVIDER_FAILURE', 'CANCELLED_WITH_FUNDS', 'COMPLIANCE_RELEASE', 'OTHER'];

    public static function clean(mixed $note): ?string
    {
        if ($note === null) {
            return null;
        }
        if (! is_string($note)) {
            throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'note must be a string.', 422, ['field' => 'note']);
        }

        // Strip control characters (keep nothing below 0x20 or 0x7F, including newlines and tabs).
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $note));
        $clean = (string) preg_replace('/\s{2,}/u', ' ', $clean);
        if ($clean === '') {
            return null;
        }
        if (mb_strlen($clean) > self::MAX_LENGTH) {
            throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'note is longer than '.self::MAX_LENGTH.' characters.', 422, ['field' => 'note']);
        }

        $personalData = preg_match('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $clean) === 1   // email
            || preg_match('/\d[\d\s().\-]{7,}\d/', $clean) === 1                                           // phone / id number
            || preg_match('/\b(?:0x)?[A-Za-z0-9]{26,}\b/', $clean) === 1;                                   // address / hash

        if ($personalData) {
            throw new GuestReviewException(
                GuestReviewException::NOTE_CONTAINS_PERSONAL_DATA,
                'The note looks like it contains personal data (email, phone/ID number, wallet address or hash). Remove it and use the order reference instead.',
                422,
                ['field' => 'note'],
            );
        }

        return $clean;
    }

    public static function reasonCode(mixed $code, bool $required, string $default = 'OPERATOR_ACTION'): ?string
    {
        if ($code === null || $code === '') {
            if ($required) {
                throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'reason_code is required.', 422, ['field' => 'reason_code']);
            }

            return $default;
        }
        if (! is_string($code) || preg_match('/^[A-Z][A-Z0-9_]{2,63}$/', $code) !== 1) {
            throw new GuestReviewException(GuestReviewException::INVALID_INPUT, 'reason_code must be UPPER_SNAKE_CASE (3 to 64 characters).', 422, ['field' => 'reason_code']);
        }

        return $code;
    }
}
