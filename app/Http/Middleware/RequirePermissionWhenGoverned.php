<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Fintech\AuditActivationGate;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 2B-3 (governance fix 2): route middleware `governed.can:<permission>`.
 *
 * fintech.governance.enforce = false (default): a pure pass-through. No query, no check, so every
 * admin money route behaves exactly as before (the 'admin' alias stays the only gate).
 * fintech.governance.enforce = true: the AUDIT_REQUIRED gate is checked first, then the authenticated
 * user must hold <permission> (spatie, direct or via a role), else 403 PERMISSION_REQUIRED.
 *
 * check() is the single implementation; the bulk-action controller calls it directly because the
 * permission depends on the request body (action=approve|reject).
 *
 * Enforcement is independent of the reservation flags: this class never reads or sets them.
 */
final class RequirePermissionWhenGoverned
{
    public const CODE = 'PERMISSION_REQUIRED';

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $denied = self::check($request->user(), $permission);

        return $denied ?? $next($request);
    }

    /** Null = allowed (or enforcement off). Otherwise the 403 response to return. */
    public static function check(?Authenticatable $user, string $permission): ?JsonResponse
    {
        if (! (bool) config('fintech.governance.enforce', false)) {
            return null;
        }

        AuditActivationGate::assertSatisfied('governance');

        if ($user !== null && method_exists($user, 'can') && $user->can($permission)) {
            return null;
        }

        return response()->json([
            'message' => "This action requires the '{$permission}' permission while governance is enforced.",
            'code' => self::CODE,
            'permission' => $permission,
        ], 403);
    }
}
