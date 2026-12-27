<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects forged HTTP Host headers against configured trusted hosts across
 * testing and production environments.
 */
class EnforceTrustedHosts
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('local')) {
            return $next($request);
        }

        $rawHostHeader = strtolower(trim((string) $request->headers->get('Host', '')));
        if ($rawHostHeader === '') {
            return response()->json(['success' => false, 'message' => 'Missing Host header.'], 400);
        }

        // Strip optional :port (handling IPv6 brackets safely)
        if (str_starts_with($rawHostHeader, '[')) {
            $host = preg_replace('/\]:\d+$/', ']', $rawHostHeader);
        } else {
            $host = explode(':', $rawHostHeader)[0];
        }
        $host = trim((string) $host, ". \t\n\r\0\x0B");

        if ($host === '' || !in_array($host, $this->allowedHosts(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'Untrusted Host header.',
            ], 400);
        }

        return $next($request);
    }

    /**
     * @return array<int, string>
     */
    protected function allowedHosts(): array
    {
        $hosts = [];
        $addHost = static function (?string $candidate) use (&$hosts): void {
            $val = trim((string) $candidate);
            if ($val === '') {
                return;
            }
            if (str_contains($val, '://')) {
                $parsed = parse_url($val, PHP_URL_HOST);
                $val = is_string($parsed) ? $parsed : '';
            } else {
                $val = explode(':', $val)[0];
            }
            $val = strtolower(trim($val, ". \t\n\r\0\x0B"));
            if ($val !== '') {
                $hosts[$val] = $val;
            }
        };

        $addHost((string) config('app.url'));
        foreach (explode(',', (string) config('app.trusted_hosts', '')) as $h) {
            $addHost($h);
        }
        if (!app()->environment('production')) {
            $addHost('localhost');
            $addHost('127.0.0.1');
        }

        return array_values($hosts);
    }
}
