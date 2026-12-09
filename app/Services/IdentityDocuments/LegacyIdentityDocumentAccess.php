<?php

declare(strict_types=1);

namespace App\Services\IdentityDocuments;

use Illuminate\Contracts\Auth\Authenticatable;
use Throwable;

/**
 * Access rule for stored legacy identity documents.
 *
 * fintech.guest.identity_documents.restrict_access = false (default): every caller that already passes the
 * admin gate keeps access, exactly as before. true: only holders of the new permission
 * (view-guest-identity-documents) or the compliance_officer / super_admin roles.
 * Enabling the flag changes who can see the documents, so it is an owner decision.
 */
final class LegacyIdentityDocumentAccess
{
    public const ROLES = ['compliance_officer', 'super_admin', 'super-admin'];

    public function restricted(): bool
    {
        return (bool) config('fintech.guest.identity_documents.restrict_access', false);
    }

    public function allows(?Authenticatable $user): bool
    {
        if (! $this->restricted()) {
            return true;
        }
        if ($user === null) {
            return false;
        }
        try {
            if (method_exists($user, 'hasAnyRole') && $user->hasAnyRole(self::ROLES)) {
                return true;
            }

            return (bool) $user->can((string) config('fintech.guest.identity_documents.access_permission', 'view-guest-identity-documents'));
        } catch (Throwable) {
            return false;
        }
    }
}
