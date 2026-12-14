<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\ExchangeRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function roles(): JsonResponse
    {
        $roles = Role::with('permissions')->get()->map(fn (Role $r) => [
            'name' => $r->name,
            'permissions' => $r->permissions->pluck('name'),
        ]);

        return response()->json(['data' => $roles]);
    }

    public function admins(): JsonResponse
    {
        $admins = User::where('is_admin', true)->with('roles')->get();

        return response()->json(['data' => UserResource::collection($admins)]);
    }

    public function storeAdmin(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string'],
            'email' => ['required', 'email', 'unique:users,email'],
            'username' => ['required', 'string', 'unique:users,username'],
            'password' => ['required', Password::defaults()],
            'role' => ['required', 'string', 'exists:roles,name'],
        ]);

        // Phase 2B-3 (O6): the user, the role grant and its permission.role_assigned audit row (written by
        // RoleChangeAuditListener while audit is on) commit together; an audit failure rolls all back (503).
        $admin = DB::transaction(function () use ($data) {
            $admin = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'username' => $data['username'],
                'password' => $data['password'],
                'country' => 'N/A',
                'is_admin' => true,
                'status' => 'active',
            ]);

            $admin->assignRole($data['role']);

            return $admin;
        });

        return response()->json(['data' => new UserResource($admin)], 201);
    }
}
