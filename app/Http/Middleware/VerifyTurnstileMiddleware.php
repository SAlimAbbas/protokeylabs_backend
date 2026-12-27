<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies Cloudflare Turnstile tokens on abuse-prone public endpoints when
 * TURNSTILE_SECRET_KEY is configured. Local/test environments without a secret
 * pass through unless a secret is explicitly set.
 */
class VerifyTurnstileMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = trim((string) config('services.turnstile.secret', ''));
        if ($secret === '') {
            if (app()->environment('production')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Security verification is not configured on this server.',
                ], 503);
            }
            return $next($request);
        }

        $token = trim((string) (
            $request->input('cf-turnstile-response')
            ?? $request->input('turnstile_token')
            ?? $request->header('CF-Turnstile-Response')
            ?? ''
        ));

        if ($token === '') {
            return response()->json([
                'success' => false,
                'message' => 'Security verification is required. Please complete the challenge and try again.',
            ], 422);
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $request->ip(),
                    'idempotency_key' => (string) Str::uuid(),
                ]);

            $verified = $response->ok() && (bool) $response->json('success', false);
            if ($verified) {
                $allowedHostnames = array_values(array_filter(array_map(
                    static fn (string $h): string => strtolower(trim($h)),
                    explode(',', (string) config('services.turnstile.hostnames', ''))
                )));
                if ($allowedHostnames !== []) {
                    $verifiedHostname = strtolower(trim((string) $response->json('hostname', '')));
                    $verified = $verifiedHostname !== '' && in_array($verifiedHostname, $allowedHostnames, true);
                }
            }
        } catch (\Throwable) {
            $verified = false;
        }

        if (!$verified) {
            return response()->json([
                'success' => false,
                'message' => 'Security verification failed. Please reload and try again.',
            ], 422);
        }

        return $next($request);
    }
}
