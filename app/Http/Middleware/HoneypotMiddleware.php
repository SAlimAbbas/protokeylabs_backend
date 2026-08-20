<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HoneypotMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST')) {
            if ($request->filled('_honey')) {
                // Silently abort bot submission
                return response()->json(['status' => 'success'], 200);
            }
        }

        return $next($request);
    }
}
