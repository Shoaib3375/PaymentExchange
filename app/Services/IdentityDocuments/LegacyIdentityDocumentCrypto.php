<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

use Illuminate\Encryption\Encrypter;
use RuntimeException;
use Throwable;

/**
 * Per-file encryption with a DEDICATED key (not APP_KEY). Key material comes only from
 * fintech.guest.identity_documents.encryption_key (owner/security supplied); nothing here generates or prints keys.
 *
 * Stored format: MAGIC . key_id . ':' . Encrypter payload. Plain files do not start with MAGIC, so reading
 * plain legacy files keeps working.
 */
final class LegacyIdentityDocumentCrypto
{
    public const MAGIC = 'AGIOENC1:';

    public function keyId(): ?string
    {
        $id = config('fintech.guest.identity_documents.encryption_key_id');

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function isConfigured(): bool
    {
        $key = config('fintech.guest.identity_documents.encryption_key');

        return $this->keyId() !== null && is_string($key) && $key !== '';
    }

    private function encrypter(): Encrypter
    {
        $key = (string) config('fintech.guest.identity_documents.encryption_key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7), true) ?: '';
        }

        return new Encrypter($key, 'AES-256-CBC');
    }

    public function isEncrypted(string $content): bool
    {
        return str_starts_with($content, self::MAGIC);
    }

    public function encrypt(string $plain): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Encryption key or key id is not configured.');
        }

        return self::MAGIC.$this->keyId().':'.$this->encrypter()->encryptString($plain);
    }

    public function decrypt(string $content): string
    {
        $rest = substr($content, strlen(self::MAGIC));
        $payload = substr($rest, (int) strpos($rest, ':') + 1);

        return $this->encrypter()->decryptString($payload);
    }

    /** Decrypts when the content carries the MAGIC prefix and a key is configured; otherwise returns it unchanged. */
    public function decryptIfEncrypted(string $content): string
    {
        if (! $this->isEncrypted($content) || ! $this->isConfigured()) {
            return $content;
        }
        try {
            return $this->decrypt($content);
        } catch (Throwable) {
            return $content;
        }
    }
}
