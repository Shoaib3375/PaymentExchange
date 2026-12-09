<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Read-only view of where legacy identity documents and payment proofs live (storage directories and
 * guest_exchanges references). It never opens file contents, never prints names, ID numbers or raw file
 * names (hashes only) and never changes files or rows.
 *
 * Docs: docs/fintech/GUEST_IDENTITY_DOCUMENTS_GOVERNANCE.md
 */
final class LegacyIdentityDocumentStore
{
    public function disk(): Filesystem
    {
        return Storage::disk((string) config('fintech.guest.identity_documents.disk', 'local'));
    }

    /** @return list<string> */
    public function directories(): array
    {
        return array_values((array) config('fintech.guest.identity_documents.directories', ['guest-kyc', 'guest-proofs']));
    }

    public function retentionDays(): ?int
    {
        $v = config('fintech.guest.identity_documents.retention_days');

        return $v === null || $v === '' ? null : (int) $v;
    }

    /** Stable, non-reversible short id for a path or database id (HMAC keyed with the app key). */
    public function hash(string|int $value): string
    {
        return substr(hash_hmac('sha256', (string) $value, (string) config('app.key')), 0, 12);
    }

    /**
     * Metadata for every stored file (path, directory, size, modified time). Contents are never read.
     *
     * @return list<array{path:string,dir:string,size:int,mtime:int}>
     */
    public function files(): array
    {
        $disk = $this->disk();
        $out = [];
        foreach ($this->directories() as $dir) {
            foreach ($disk->allFiles($dir) as $path) {
                $out[] = [
                    'path' => $path,
                    'dir' => $dir,
                    'size' => (int) $disk->size($path),
                    'mtime' => (int) $disk->lastModified($path),
                ];
            }
        }

        return $out;
    }

    /**
     * Paths referenced by guest_exchanges rows, mapped to the row id.
     *
     * @return array<string,int> path => guest_exchanges.id
     */
    public function referencedPaths(): array
    {
        if (! Schema::hasTable('guest_exchanges')) {
            return [];
        }
        $map = [];
        foreach (DB::table('guest_exchanges')->select('id', 'id_document_path', 'payment_proof_path')->orderBy('id')->cursor() as $row) {
            foreach (['id_document_path', 'payment_proof_path'] as $col) {
                if (is_string($row->{$col}) && $row->{$col} !== '') {
                    $map[$row->{$col}] = (int) $row->id;
                }
            }
        }

        return $map;
    }

    public function rowsWithDocument(): int
    {
        return Schema::hasTable('guest_exchanges')
            ? DB::table('guest_exchanges')->whereNotNull('id_document_path')->where('id_document_path', '!=', '')->count()
            : 0;
    }

    /** True when the path (or its guest_exchanges row) is on the configured legal-hold list. */
    public function isUnderLegalHold(string $path, array $referenced): bool
    {
        $holds = (array) config('fintech.guest.identity_documents.legal_holds', []);
        if (in_array($path, (array) ($holds['paths'] ?? []), true)) {
            return true;
        }
        $ids = array_map('intval', (array) ($holds['guest_exchange_ids'] ?? []));

        return isset($referenced[$path]) && in_array($referenced[$path], $ids, true);
    }

    public function isDocumentPath(string $path): bool
    {
        foreach ($this->directories() as $dir) {
            if (str_starts_with($path, rtrim($dir, '/').'/')) {
                return true;
            }
        }

        return false;
    }
}
