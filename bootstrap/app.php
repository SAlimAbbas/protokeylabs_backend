<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustHosts(at: static function (): array {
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
                $val = strtolower(trim($val));
                if ($val !== '') {
                    $hosts[$val] = '^' . preg_quote($val, '/') . '$';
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
        }, subdomains: false);

        $middleware->prepend(\App\Http\Middleware\EnforceTrustedHosts::class);
        $middleware->statefulApi();

        $middleware->encryptCookies(except: ['pkl_oauth_nonce', 'pkl_admin_trusted_device']);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->alias([
            'admin.auth' => \App\Http\Middleware\EnsureAdminAuthenticated::class,
            'customer.auth' => \App\Http\Middleware\EnsureCustomerAuthenticated::class,
            'honeypot' => \App\Http\Middleware\HoneypotMiddleware::class,
            'turnstile' => \App\Http\Middleware\VerifyTurnstileMiddleware::class,
            'cache.headers.mode' => \App\Http\Middleware\HttpCacheHeaders::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'webhooks/razorpay',
            'api/webhooks/razorpay',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(function (Request $request, \Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });

        $exceptions->render(function (\Throwable $e, Request $request) {
            if (!$request->is('api/*') && !$request->expectsJson()) {
                return null;
            }

            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                return $e->getResponse();
            }

            if ($e instanceof ValidationException) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], 422);
            }

            if ($e instanceof AuthenticationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                ], 401);
            }

            if ($e instanceof AuthorizationException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden.',
                ], 403);
            }

            if ($e instanceof ModelNotFoundException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found.',
                ], 404);
            }

            if ($e instanceof ThrottleRequestsException) {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many requests. Please slow down and try again later.',
                ], 429, $e->getHeaders());
            }

            if ($e instanceof HttpExceptionInterface) {
                $status = $e->getStatusCode();
                $safeMessage = $status >= 500 ? 'Server error.' : ($e->getMessage() ?: 'Request error.');
                return response()->json([
                    'success' => false,
                    'message' => $safeMessage,
                ], $status, $e->getHeaders());
            }

            return response()->json([
                'success' => false,
                'message' => 'An unexpected server error occurred.',
            ], 500);
        });
    })->create();
