<?php

namespace App\Http\Middleware;

use App\Services\SettingService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckMaintenanceMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (SettingService::get('maintenance_mode', false) && ! $request->user()?->is_admin) {
            return response()->json(['message' => 'Platform is under maintenance.'], 503);
        }

        return $next($request);
    }
}
