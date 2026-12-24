<?php

declare(strict_types=1);

namespace FancyHeuristics\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS for the Fancy Heuristics ingestion endpoints.
 *
 * The collector + pixel beacons are posted by browsers on OTHER origins — every
 * site that embeds the Fancy Pixel beacons back here — so these routes only ever
 * receive cross-origin traffic and MUST answer the preflight (OPTIONS) and carry
 * Access-Control-* headers. This middleware is applied automatically to the
 * ingestion route group when `heuristics.routes.cors.enabled` is true (the
 * default), so a fresh install works cross-origin without the host hand-rolling
 * a `config/cors.php` entry.
 *
 * A JSON sendBeacon is credentialed even without a Cookie header. Reflect an
 * allowed request Origin (including the ['*'] configuration), permit credentials
 * and vary by Origin; a literal '*' response cannot deliver those beacons.
 *
 * OPTIONS preflight is short-circuited here (before the throttle limiter) so
 * frequent preflights are neither rate-limited nor dispatched to a controller.
 */
class HandleHeuristicsCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $this->resolveOrigin($request);

        $response = $request->isMethod('OPTIONS')
            ? new Response('', 204)
            : $next($request);

        // Both presence and allow-list membership change the answer. Vary on
        // denied/absent origins too, so a shared cache cannot reuse their answer.
        $response->setVary('Origin', false);
        if ($origin === null) {
            // Missing/invalid Origin or a denied allow-list member: no grant.
            // Keep Vary above even when this response has no CORS headers.
            return $response;
        }

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Credentials', 'true');
        $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
        $requested = $request->headers->get('Access-Control-Request-Headers');
        $response->headers->set('Access-Control-Allow-Headers', $requested ?: 'Content-Type');
        $response->headers->set('Access-Control-Max-Age', (string) $this->maxAge());

        return $response;
    }

    /**
     * The echoed request Origin when allowed, or null. '*' is a configuration
     * wildcard, never a valid request Origin to reflect as a credentialed grant.
     */
    private function resolveOrigin(Request $request): ?string
    {
        /** @var list<string> $allowed */
        $allowed = (array) config('heuristics.routes.cors.allowed_origins', ['*']);

        $origin = $request->headers->get('Origin');
        if ($origin === null || $origin === '' || $origin === '*') {
            return null;
        }

        return (in_array('*', $allowed, true) || in_array($origin, $allowed, true)) ? $origin : null;
    }

    private function maxAge(): int
    {
        return (int) config('heuristics.routes.cors.max_age', 86400);
    }
}
