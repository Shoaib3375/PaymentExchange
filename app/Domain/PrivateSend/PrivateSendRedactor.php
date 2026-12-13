<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/**
 * Applied before anything leaves the module: logs, provider events, alerts, exceptions, outbox.
 *
 * 1. Key based: values of known sensitive keys are replaced, recursively, case-insensitively.
 * 2. Free text: provider messages echo addresses (contract 4.2), so known in-flight values and anything that looks
 *    like an address or long token is replaced with [ADDR]. The ChangeNOW key value is also scrubbed.
 *
 * It never emits a key or an address. A scrubbed string may over-redact: that is the safe direction.
 */
final class PrivateSendRedactor
{
    public const REDACTED = '[REDACTED]';

    public const ADDR = '[ADDR]';

    /** Keys replaced by the {hash,last4} form when a hasher is available. */
    private const ADDRESS_KEYS = ['address', 'payoutaddress', 'payinaddress', 'refundaddress', 'recipient_address', 'recipientaddress', 'refund_address'];

    private const SENSITIVE_KEYS = [
        'extraid', 'payinextraid', 'payoutextraid', 'refundextraid', 'recipient_extra_id', 'refund_extra_id',
        'payinhash', 'payouthash', 'refundhash', 'rateid', 'rate_id', 'provider_rate_id', 'userid',
        'x-changenow-api-key', 'api_key', 'apikey', 'authorization', 'token', 'access_token', 'x-guest-token',
        'access_token_hash', 'x-forwarded-for', 'ip', 'ip_address',
    ];

    /** @param list<string|null> $knownValues in-flight values (recipient, refund, extra ids) to scrub from free text */
    public function __construct(
        private readonly array $knownValues = [],
        private readonly ?PrivateSendAddressHasher $hasher = null,
    ) {}

    /** @return array<mixed> */
    public function redactArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $lower = is_string($key) ? strtolower($key) : '';
            if (in_array($lower, self::ADDRESS_KEYS, true)) {
                $out[$key] = $this->addressForm($value);
            } elseif (in_array($lower, self::SENSITIVE_KEYS, true)) {
                $out[$key] = self::REDACTED;
            } elseif (is_array($value)) {
                $out[$key] = $this->redactArray($value);
            } elseif (is_string($value)) {
                $out[$key] = $this->scrubText($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function scrubText(string $text): string
    {
        foreach ($this->sensitiveLiterals() as $literal) {
            $text = str_replace($literal, self::ADDR, $text);
        }

        $text = preg_replace('/\b(EQ|UQ)[A-Za-z0-9_-]{46}\b/', self::ADDR, $text) ?? $text;
        $text = preg_replace('/\b[A-Za-z0-9]{26,}\b/', self::ADDR, $text) ?? $text;

        return $text;
    }

    /** @return array{hash: string, last4: string}|string */
    private function addressForm(mixed $value): array|string
    {
        if (! is_string($value) || $value === '' || $this->hasher === null) {
            return self::REDACTED;
        }

        return [
            'hash' => substr($this->hasher->hash($value), 0, 12),
            'last4' => $this->hasher->last4($value),
        ];
    }

    /** @return list<string> longest first so a longer value is not partially replaced by a shorter one */
    private function sensitiveLiterals(): array
    {
        $values = $this->knownValues;
        $values[] = config('providers.changenow.api_key');

        $values = array_values(array_unique(array_filter(
            $values,
            fn ($v) => is_string($v) && strlen($v) >= 6
        )));
        usort($values, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $values;
    }
}
