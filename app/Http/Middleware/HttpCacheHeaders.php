<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets Cache-Control and ETag headers on public catalog endpoints ('public')
 * or strict no-store headers on private/authenticated endpoints ('private').
 */
class HttpCacheHeaders
{
    public function handle(Request $request, Closure $next, string $mode = 'private'): Response
    {
        /** @var Response $response */
        $response = $next($request);

        if ($mode === 'public' && $request->isMethodCacheable() && $response->getStatusCode() === 200) {
            $content = (string) $response->getContent();
            $etag = '"' . md5($content) . '"';

            $response->headers->set('ETag', $etag);
            $response->headers->set('Cache-Control', 'public, max-age=60, s-maxage=300, stale-while-revalidate=600');
            $response->headers->remove('Pragma');
            $response->headers->remove('Set-Cookie');

            $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
            if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag || trim($ifNoneMatch, '"') === trim($etag, '"'))) {
                $response->setStatusCode(304);
                $response->setContent('');
            }

            return $response;
        }

        if ($mode === 'public') {
            $response->headers->remove('Set-Cookie');
        }

        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
