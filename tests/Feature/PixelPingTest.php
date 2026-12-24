<?php

declare(strict_types=1);

use FancyHeuristics\Models\HeuristicsPixelPing;
use Illuminate\Support\Carbon;

it('persists a pixel ping posted to the pixel endpoint', function () {
    $this->travelTo(Carbon::createFromTimestampMs(1_717_000_000_000));

    $response = $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase',
        'style' => 'badge',
        'mode' => 'floating',
        'visible' => true,
        'path' => '/projects/acme',
        'ts' => 1_717_000_000_000,
    ]);

    $response->assertStatus(202)->assertJson(['ok' => true]);

    $ping = HeuristicsPixelPing::first();
    expect($ping)->not->toBeNull();
    expect($ping->site_key)->toBe('showcase');
    expect($ping->style)->toBe('badge');
    expect($ping->mode)->toBe('floating');
    expect($ping->visible)->toBeTrue();
    expect($ping->path)->toBe('/projects/acme');
});

it('hashes the client IP and never stores it raw', function () {
    $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase',
        'style' => 'beacon',
        'mode' => 'placed',
        'visible' => false,
        'path' => '/',
    ])->assertStatus(202);

    $ping = HeuristicsPixelPing::first();
    expect($ping->ip_hash)->not->toBeNull();
    expect(strlen((string) $ping->ip_hash))->toBe(64); // sha256 hex
});

it('refuses a pixel ping whose time is outside the skew limits', function (int|float $offsetMs, int $status) {
    $this->travelTo(now()->startOfSecond());
    $sent = is_float($offsetMs) ? $offsetMs : now()->getTimestampMs() + $offsetMs;

    $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/', 'ts' => $sent,
    ])->assertStatus($status);

    expect(HeuristicsPixelPing::count())->toBe($status === 202 ? 1 : 0);
})->with([
    'at the future limit' => [86_400_000, 202],
    'past the future limit' => [86_400_001, 422],
    'at the past limit' => [-30 * 86_400_000, 202],
    'past the past limit' => [-30 * 86_400_000 - 1, 422],
    'not a real time' => [1e300, 422],
]);

it('refuses pixel text longer than its column, measured after the query string is removed', function (array $sent, ?string $invalid) {
    $response = $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/', ...$sent,
    ]);

    $invalid === null
        ? $response->assertStatus(202)
        : $response->assertStatus(422)->assertJsonValidationErrors([$invalid]);

    expect(HeuristicsPixelPing::count())->toBe($invalid === null ? 1 : 0);
})->with([
    'path at the limit' => [['path' => '/'.str_repeat('p', 254)], null],
    'path over the limit' => [['path' => '/'.str_repeat('p', 255)], 'path'],
    'short path with a long query' => [['path' => '/p?q='.str_repeat('q', 400)], null],
    'site key over the limit' => [['siteKey' => str_repeat('s', 129)], 'siteKey'],
    'style over the limit' => [['style' => str_repeat('s', 256)], 'style'],
    'mode over the limit' => [['mode' => str_repeat('m', 256)], 'mode'],
]);

it('uses the configured path limit for pixel pings', function () {
    config(['heuristics.limits.max_path_length' => 4]);
    $ping = ['siteKey' => 'showcase', 'style' => 'badge', 'mode' => 'floating', 'visible' => true];

    $this->postJson('/heuristics/pixel', [...$ping, 'path' => '/abc'])->assertStatus(202);
    $this->postJson('/heuristics/pixel', [...$ping, 'path' => '/abcd'])->assertStatus(422);
});

it('rejects a pixel ping missing required fields', function () {
    $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase',
    ])->assertStatus(422);
});

it('stores the pathname only, never the query string or fragment', function (string $sent, string $stored) {
    $this->postJson('/heuristics/pixel', [
        'siteKey' => 'showcase', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => $sent,
    ])->assertStatus(202);

    expect(HeuristicsPixelPing::first()->path)->toBe($stored);
})->with([
    'query and fragment' => ['/reset?token=sentinel#private', '/reset'],
    'fragment before query' => ['/reset#private?token=sentinel', '/reset'],
    'query only' => ['?token=sentinel', '/'],
    'plain path' => ['/reset', '/reset'],
]);
