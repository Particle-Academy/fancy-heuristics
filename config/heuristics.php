<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Database table prefix
    |--------------------------------------------------------------------------
    |
    | All Fancy Heuristics tables share this prefix (heuristics_sites,
    | heuristics_events, heuristics_pixel_pings). Override only if it
    | collides with an existing schema.
    |
    */
    'table_prefix' => env('HEURISTICS_TABLE_PREFIX', 'heuristics_'),

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | Whether the package should auto-load its bundled migrations. Set to
    | false if you publish them with `php artisan vendor:publish
    | --tag=heuristics-migrations` and manage them yourself.
    |
    */
    'migrations' => env('HEURISTICS_MIGRATIONS', true),

    /*
    |--------------------------------------------------------------------------
    | Ingestion routes
    |--------------------------------------------------------------------------
    |
    | The collector posts batched events to `{prefix}/collect` and pixel
    | liveness beacons to `{prefix}/pixel`. These are cross-origin clients, so
    | they run on the stateless `api` middleware group (no CSRF 419) and, by
    | default, ship CORS headers via HandleHeuristicsCors so browsers on other
    | origins can beacon back without the host configuring config/cors.php.
    |
    | cors.enabled       — attach the CORS middleware + OPTIONS preflight routes.
    |                      Turn OFF only if you manage CORS yourself (e.g. add
    |                      the prefix to Laravel's config/cors.php) — running
    |                      both would emit a duplicate Access-Control-Allow-Origin.
    | cors.allowed_origins — ['*'] (default) reflects the request Origin. A
    |                      concrete list reflects it only when it matches.
    |                      Responses allow credentials and vary by Origin: a JSON
    |                      sendBeacon is credentialed even without any cookies.
    |
    */
    'routes' => [
        'enabled' => env('HEURISTICS_ROUTES', true),
        'prefix' => env('HEURISTICS_ROUTE_PREFIX', 'heuristics'),
        'middleware' => ['api'],
        'throttle' => env('HEURISTICS_THROTTLE', '120,1'),
        'cors' => [
            'enabled' => env('HEURISTICS_ROUTE_CORS', true),
            'allowed_origins' => ['*'],
            'max_age' => 86400,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ingest limits
    |--------------------------------------------------------------------------
    |
    | The collect endpoint is public: anyone who knows a site key can post to
    | it. Every limit below bounds what one request can store. A batch that
    | breaks an envelope limit (event count, key length) is refused with 422.
    | An event that breaks a per-event limit is rejected on its own, and the
    | response lists it by index and code. Submitted values are never echoed.
    |
    */
    'limits' => [
        'max_events_per_batch' => (int) env('HEURISTICS_MAX_EVENTS_PER_BATCH', 500),
        'max_key_length' => 128,          // siteKey, sessionId, batchId, eventId
        'max_path_length' => 255,         // after the query string and fragment are removed
        'max_label_length' => 120,        // legacy v1 label
        'max_target_id_length' => 128,    // legacy v1 targetId
        'max_meta_keys' => 16,
        'max_meta_bytes' => 2048,         // JSON-encoded size of meta / props
        'max_future_skew_seconds' => 86_400,
        'max_past_skew_seconds' => 30 * 86_400,
        'max_dwell_ms' => 3_600_000,      // one engagement chunk
        'max_coordinate' => 100_000,      // x, y, vw, vh in CSS pixels
    ],

    /*
    |--------------------------------------------------------------------------
    | Secrets in page addresses
    |--------------------------------------------------------------------------
    |
    | Some sites put a one-time secret in the path: /reset-password/{token}.
    | Before anything is stored, parts of a path or referrer that look like
    | tokens, or that follow one of the secret words, become `:token`, and
    | referrers lose their query string. Plain numbers and words stay.
    |
    | redact       — false stores paths as they arrive. Only do this when you
    |                know every site that sends to this app.
    | secret_words — null uses PathRedactor::SECRET_WORDS. A list replaces it.
    |
    | Rows stored before this existed: `php artisan heuristics:redact-paths`.
    |
    */
    'paths' => [
        'redact' => (bool) env('HEURISTICS_REDACT_PATHS', true),
        'secret_words' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Enforced by `php artisan heuristics:prune` (add `--dry-run` to see the
    | counts first). Schedule it daily:
    |
    |   $schedule->command('heuristics:prune')->daily();
    |
    | retention_days     — raw events of every kind.
    | retention.*        — shorter windows for high-volume or derived data.
    | These are product defaults, not legal advice: choose windows that suit
    | your users and jurisdiction.
    |
    */
    'retention_days' => (int) env('HEURISTICS_RETENTION_DAYS', 90),

    'retention' => [
        'pointer_days' => (int) env('HEURISTICS_RETENTION_POINTER_DAYS', 14),
        'pings_days' => (int) env('HEURISTICS_RETENTION_PINGS_DAYS', 90),
        'sessions_days' => (int) env('HEURISTICS_RETENTION_SESSIONS_DAYS', 395),
        'receipts_days' => (int) env('HEURISTICS_RETENTION_RECEIPTS_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pixel IP hashing key
    |--------------------------------------------------------------------------
    |
    | Pixel pings store HMAC-SHA256(key, ip), never the IP. A bare SHA-256 of
    | an IPv4 address can be reversed by trying all four billion of them, so
    | the hash is keyed. null = the application key. Rotating the key makes
    | old and new hashes incomparable, which is the point of rotating it.
    |
    */
    'ip_hash_key' => env('HEURISTICS_IP_HASH_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Heatmap aggregation
    |--------------------------------------------------------------------------
    |
    | Pointer/click events are bucketed into a normalised grid of
    | `grid_size` x `grid_size` cells per (site_key, path). Coordinates are
    | normalised against each event's viewport (vw/vh) so heatmaps compose
    | across screen sizes.
    |
    */
    'heatmap' => [
        'grid_size' => (int) env('HEURISTICS_HEATMAP_GRID', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pixel verification scheduler
    |--------------------------------------------------------------------------
    |
    | The `heuristics:verify-pixels` command re-fetches every registered
    | site and runs the shared `data-fancy-badge` detection. Run it twice a
    | day. Example schedule (bootstrap/app.php ->withSchedule):
    |
    |   $schedule->command('heuristics:verify-pixels')->cron(
    |       config('heuristics.verify.cron')
    |   );
    |
    */
    'verify' => [
        'cron' => env('HEURISTICS_VERIFY_CRON', '0 3,15 * * *'),
        'timeout' => (int) env('HEURISTICS_VERIFY_TIMEOUT', 15),
        'user_agent' => env('HEURISTICS_VERIFY_UA', 'FancyHeuristics-PixelVerifier/1.0'),

        // Site URLs are supplied by whoever registers a site, so the default
        // fetcher (SafePageFetcher) only reaches public http(s) addresses,
        // re-checks every redirect hop and pins each connection to the
        // address it validated. These bound the work one site can cost.
        'max_redirects' => (int) env('HEURISTICS_VERIFY_MAX_REDIRECTS', 3),
        'max_bytes' => (int) env('HEURISTICS_VERIFY_MAX_BYTES', 2_000_000),

        // A class implementing FancyHeuristics\Contracts\PageFetcher, for a
        // host that needs a different fetch policy (an egress proxy, an
        // allowlist). null = SafePageFetcher. Whatever you set owns the SSRF
        // guarantees from then on.
        'fetcher' => null,
    ],
];
