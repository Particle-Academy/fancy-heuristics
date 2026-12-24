<?php

declare(strict_types=1);
use FancyHeuristics\Http\Middleware\HandleHeuristicsCors;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ingestion endpoints are posted by browsers on OTHER origins (every site
 * embedding the Fancy Pixel), so they must answer the CORS preflight and carry
 * Credentialed sendBeacon with JSON needs a reflected Origin plus credentials,
 * even when no Cookie was sent. A true sendBeacon result is not a delivery ack.
 */
it('answers the OPTIONS preflight for the collect endpoint with CORS headers', function () {
    $this->call('OPTIONS', '/heuristics/collect', [], [], [], [
        'HTTP_ORIGIN' => 'https://tynn.ai',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
    ])
        ->assertNoContent(204)
        ->assertHeader('Access-Control-Allow-Origin', 'https://tynn.ai')
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Vary', 'Origin')
        ->assertHeader('Access-Control-Allow-Methods', 'POST, OPTIONS')
        ->assertHeader('Access-Control-Allow-Headers', 'content-type');
});

it('answers the OPTIONS preflight for the pixel endpoint', function () {
    $this->call('OPTIONS', '/heuristics/pixel', [], [], [], [
        'HTTP_ORIGIN' => 'https://tynn.ai',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ])
        ->assertNoContent(204)
        ->assertHeader('Access-Control-Allow-Origin', 'https://tynn.ai')
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Vary', 'Origin');
});

it('sets Access-Control-Allow-Origin on the actual cross-origin POST', function () {
    $this->postJson('/heuristics/collect', [
        'siteKey' => 'showcase',
        'events' => [['kind' => 'pageview', 'path' => '/']],
    ], ['Origin' => 'https://tynn.ai'])
        ->assertStatus(202)
        ->assertHeader('Access-Control-Allow-Origin', 'https://tynn.ai')
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Vary', 'Origin');
});

it('registers ingestion routes as controller actions that survive route:cache', function () {
    // Closure routes cannot be serialized by `php artisan route:cache` (run on
    // deploy) — they silently vanish, so the OPTIONS preflight falls through to
    // Laravel's default 200/Allow and CORS breaks in prod. The preflight must be
    // an OPTIONS method on the controller-backed route, never a closure route.
    $routes = app('router')->getRoutes();

    foreach (['heuristics.collect', 'heuristics.pixel'] as $name) {
        $route = $routes->getByName($name);
        expect($route)->not->toBeNull();
        expect($route->getActionName())->not->toBe('Closure');
        expect($route->methods())->toContain('POST')->toContain('OPTIONS');
    }
});

it('echoes an allowed origin and sets Vary when the allow-list is concrete', function () {
    config()->set('heuristics.routes.cors.allowed_origins', ['https://tynn.ai']);

    $ok = $this->call('OPTIONS', '/heuristics/collect', [], [], [], [
        'HTTP_ORIGIN' => 'https://tynn.ai',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
    $ok->assertNoContent(204)
        ->assertHeader('Access-Control-Allow-Origin', 'https://tynn.ai')
        ->assertHeader('Access-Control-Allow-Credentials', 'true')
        ->assertHeader('Vary', 'Origin');

    // A disallowed origin gets no Allow-Origin header (browser blocks it).
    $blocked = $this->call('OPTIONS', '/heuristics/collect', [], [], [], [
        'HTTP_ORIGIN' => 'https://evil.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
    assertNoHeuristicsCors($blocked);
    expect($blocked->getVary())->toContain('Origin');
});

function assertNoHeuristicsCors($response): void
{
    $cors = array_filter(array_keys($response->headers->all()), fn (string $name): bool => str_starts_with(strtolower($name), 'access-control-'));
    expect(array_values($cors))->toBe([]);
}

function assertCredentialedHeuristicsCors($response, string $origin): void
{
    // Exact cardinality matters: duplicate Allow-Origin values are also invalid.
    expect($response->headers->all('Access-Control-Allow-Origin'))->toBe([$origin]);
    $response->assertHeader('Access-Control-Allow-Credentials', 'true');
    expect($response->getVary())->toContain('Origin');
}

it('reflects allowed origins with and without cookies on either endpoint', function (string $endpoint, bool $cookie, array $allowed) {
    config()->set('heuristics.routes.cors.allowed_origins', $allowed);
    $server = ['HTTP_ORIGIN' => 'https://collector.example.test',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type, x-telemetry'];
    if ($cookie) {
        $server['HTTP_COOKIE'] = 'test-session=example';
    }
    $response = $this->call('OPTIONS', '/heuristics/'.$endpoint, [], [], [], $server);
    $response->assertNoContent(204)
        ->assertHeader('Access-Control-Allow-Headers', 'content-type, x-telemetry')
        ->assertHeader('Access-Control-Max-Age', '86400');
    assertCredentialedHeuristicsCors($response, 'https://collector.example.test');
})->with(['collect', 'pixel'])->with([false, true])->with([
    'wildcard' => [['*']], 'concrete' => [['https://collector.example.test']],
]);

it('adds no CORS headers without Origin or for a denied origin', function (string $method, ?string $origin) {
    config()->set('heuristics.routes.cors.allowed_origins', ['https://allowed.example.test']);
    $headers = $origin === null ? [] : ['Origin' => $origin];
    $response = $method === 'OPTIONS'
        ? $this->call('OPTIONS', '/heuristics/collect', [], [], [], $origin === null ? [] : ['HTTP_ORIGIN' => $origin])
        : $this->postJson('/heuristics/collect', ['siteKey' => 'test', 'events' => [['kind' => 'pageview', 'path' => '/']]], $headers);
    $response->assertStatus($method === 'OPTIONS' ? 204 : 202);
    assertNoHeuristicsCors($response);
    expect($response->getVary())->toContain('Origin');
})->with(['OPTIONS', 'POST'])->with(['no origin' => [null], 'denied origin' => ['https://denied.example.test']]);

it('does not invent wildcard CORS headers for an absent or invalid Origin', function (?string $origin) {
    $response = $this->call('OPTIONS', '/heuristics/collect', [], [], [], $origin === null ? [] : ['HTTP_ORIGIN' => $origin]);
    $response->assertNoContent(204);
    assertNoHeuristicsCors($response);
    expect($response->getVary())->toContain('Origin');
})->with(['absent' => [null], 'empty' => [''], 'invalid wildcard' => ['*']]);

it('keeps credentialed CORS on validation failures', function (array $allowed) {
    config()->set('heuristics.routes.cors.allowed_origins', $allowed);
    $response = $this->postJson('/heuristics/collect', [], ['Origin' => 'https://collector.example.test']);
    $response->assertStatus(422);
    assertCredentialedHeuristicsCors($response, 'https://collector.example.test');
})->with(['wildcard' => [['*']], 'concrete' => [['https://collector.example.test']]]);

it('keeps credentialed CORS on rate-limit failures and never charges preflights', function (array $allowed) {
    config()->set('heuristics.routes.cors.allowed_origins', $allowed);
    // Real route/throttle path: OPTIONS must not use any of the 120 POST slots.
    for ($i = 0; $i < 125; $i++) {
        $this->call('OPTIONS', '/heuristics/collect', [], [], [], ['HTTP_ORIGIN' => 'https://collector.example.test'])->assertNoContent(204);
    }
    for ($i = 0; $i < 120; $i++) {
        $response = $this->postJson('/heuristics/collect', ['siteKey' => 'test', 'events' => [['kind' => 'pageview', 'path' => '/rate']]], ['Origin' => 'https://collector.example.test']);
        $response->assertStatus(202);
    }
    $response = $this->postJson('/heuristics/collect', ['siteKey' => 'test', 'events' => [['kind' => 'pageview', 'path' => '/rate']]], ['Origin' => 'https://collector.example.test']);
    $response->assertStatus(429);
    assertCredentialedHeuristicsCors($response, 'https://collector.example.test');
})->with(['wildcard' => [['*']], 'concrete' => [['https://collector.example.test']]]);

it('preserves an existing Vary header while adding Origin', function () {
    $request = Request::create('/heuristics/collect', 'POST', server: ['HTTP_ORIGIN' => 'https://collector.example.test']);
    $response = (new HandleHeuristicsCors)->handle($request,
        fn () => new Response('', 202, ['Vary' => 'Accept-Encoding']));
    expect($response->getVary())->toContain('Origin')->toContain('Accept-Encoding')
        ->and($response->headers->all('Access-Control-Allow-Origin'))->toBe(['https://collector.example.test']);
});
