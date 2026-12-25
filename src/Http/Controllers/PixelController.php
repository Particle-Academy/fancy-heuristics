<?php

declare(strict_types=1);

namespace FancyHeuristics\Http\Controllers;

use Closure;
use FancyHeuristics\HeuristicsManager;
use FancyHeuristics\Support\PathRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Pixel liveness + visibility beacon endpoint (POST {prefix}/pixel).
 *
 * The embedded pixel POSTs here on mount and on visibility change. We hash
 * the client IP (never store it raw) and capture the user agent for liveness
 * debugging. Cross-origin: host must exempt from CSRF / use `api` middleware.
 */
class PixelController
{
    public function __invoke(Request $request, HeuristicsManager $heuristics): JsonResponse
    {
        // The same skew limits as events. A far-future time would never reach
        // its retention window, so the row would never be pruned.
        $now = Carbon::now()->getTimestampMs();
        $earliest = $now - 1000 * (int) config('heuristics.limits.max_past_skew_seconds', 30 * 86_400);
        $latest = $now + 1000 * (int) config('heuristics.limits.max_future_skew_seconds', 86_400);

        $validated = $request->validate([
            'siteKey' => ['required', 'string', 'max:'.(int) config('heuristics.limits.max_key_length', 128)],
            'style' => ['required', 'string', 'max:255'],
            'mode' => ['required', 'string', 'max:255'],
            'visible' => ['required', 'boolean'],
            // Measured as it is stored: no query string or fragment, tokens replaced.
            'path' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $max = (int) config('heuristics.limits.max_path_length', 255);
                if (is_string($value) && mb_strlen(PathRedactor::fromConfig()->path(substr($value, 0, strcspn($value, '?#')))) > $max) {
                    $fail("The {$attribute} field must not be greater than {$max} characters.");
                }
            }],
            'ts' => ['nullable', 'numeric', "between:{$earliest},{$latest}"],
        ]);

        $ping = $heuristics->ping([
            ...$validated,
            'ua' => substr((string) $request->userAgent(), 0, 255),
            'ipHash' => $this->hashIp($request->ip()),
        ]);

        return new JsonResponse([
            'ok' => true,
            'id' => $ping->id,
        ], 202);
    }

    /**
     * HMAC-SHA256 of the IP under `heuristics.ip_hash_key` (default: the app
     * key). An unkeyed SHA-256 of an IPv4 address is reversible by trying
     * every address, so with no key at all nothing is stored.
     */
    protected function hashIp(?string $ip): ?string
    {
        if ($ip === null || $ip === '') {
            return null;
        }

        $key = (string) (config('heuristics.ip_hash_key') ?: config('app.key'));

        return $key !== '' ? hash_hmac('sha256', $ip, $key) : null;
    }
}
