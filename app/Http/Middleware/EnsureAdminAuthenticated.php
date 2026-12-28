<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('admin')->user();

        // Also allow Sanctum personal access tokens ONLY if tokenable is AdminUser
        if (!$admin) {
            $sanctumUser = Auth::guard('sanctum')->user();
            if ($sanctumUser instanceof AdminUser) {
                $admin = $sanctumUser;
            } elseif ($sanctumUser instanceof User || Auth::guard('web')->check()) {
                return response()->json(['message' => 'Forbidden: administrator access required.'], 403);
            }
        }

        if (!$admin instanceof AdminUser) {
            return response()->json(['message' => 'Unauthorized admin'], 401);
        }

        // Verify session auth_version matches DB auth_version for session-based admin auth
        if ($request->hasSession() && Auth::guard('admin')->check()) {
            $sessionVersion = $request->session()->get('admin_auth_version');
            if ($sessionVersion === null && Auth::guard('admin')->viaRemember()) {
                $request->session()->put('admin_auth_version', (int) ($admin->auth_version ?: 1));
            } elseif ($sessionVersion !== null && (int) $sessionVersion !== (int) $admin->auth_version) {
                Auth::guard('admin')->logout();
                return response()->json(['message' => 'Session expired. Please sign in again.'], 401);
            }
        }

        $requireMfa = config('services.admin.require_mfa') ?? app()->environment('production');
        if (
            $requireMfa
            && (!$admin->mfa_enabled || empty($admin->mfa_secret))
            && !$request->is('api/admin/auth/mfa/*')
            && !$request->is('api/admin/auth/me')
            && !$request->is('api/admin/auth/logout')
        ) {
            return response()->json([
                'success' => false,
                'mfa_setup_required' => true,
                'message' => 'Multi-factor authentication must be enabled on your administrator account before accessing admin resources.',
            ], 403);
        }

        $request->attributes->set('admin_user', $admin);

        return $next($request);
    }
}
