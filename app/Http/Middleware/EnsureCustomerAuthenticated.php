<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user() ?? Auth::guard('sanctum')->user();

        if (!$user instanceof User) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if (!$user->is_active) {
            if ($request->hasSession() && Auth::guard('web')->check()) {
                Auth::guard('web')->logout();
            }
            return response()->json([
                'success' => false,
                'message' => 'Your account has been deactivated. Please contact studio support.',
            ], 403);
        }

        if ($request->hasSession() && Auth::guard('web')->check()) {
            $sessionVersion = $request->session()->get('user_auth_version');
            if ($sessionVersion !== null && (int) $sessionVersion !== (int) $user->auth_version) {
                Auth::guard('web')->logout();
                return response()->json([
                    'success' => false,
                    'message' => 'Session invalidated. Please sign in again.',
                ], 401);
            }
        }

        Auth::shouldUse('web');
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
