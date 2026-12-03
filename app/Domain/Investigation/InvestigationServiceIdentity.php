<?php

declare(strict_types=1);

namespace App\Domain\Investigation;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

/**
 * FE-M11.1: the dedicated service identity of the AGIO investigation service.
 *
 * One non-human user with exactly one role (service_account, which holds only view-ledger and
 * view-wallet), no admin flag and no direct permissions. Its tokens carry ONLY the ability
 * service:investigation:read and always expire. This class never grants a permission.
 */
final class InvestigationServiceIdentity
{
    /** Create the service user when missing and verify it has not drifted. */
    public static function ensure(): User
    {
        $role = Role::query()->where('name', 'service_account')->where('guard_name', 'web')->first();

        if ($role === null) {
            throw new RuntimeException('Role service_account is missing. Run RolesAndPermissionsSeeder first.');
        }

        $email = (string) config('fintech.investigation.service_email');

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = new User();
            $user->forceFill([
                'name'     => 'Investigation Service (read-only)',
                'username' => 'investigation_service_ro',
                'email'    => $email,
                'password' => Hash::make(Str::random(64)),
                'status'   => 'active',
                'country'  => 'XX',
                'is_admin' => false,
            ])->save();
            $user->assignRole($role);
        }

        self::assertLeastPrivilege($user);

        return $user;
    }

    /** @throws RuntimeException when the identity holds more than the service_account role. */
    public static function assertLeastPrivilege(User $user): void
    {
        if ($user->is_admin
            || $user->getRoleNames()->all() !== ['service_account']
            || $user->getDirectPermissions()->isNotEmpty()) {
            throw new RuntimeException(
                'The investigation service user must have only the service_account role, no direct permissions and no admin flag.'
            );
        }
    }
}
