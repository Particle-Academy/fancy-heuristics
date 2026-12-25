<?php

declare(strict_types=1);

use FancyHeuristics\Facades\Heuristics;
use FancyHeuristics\Models\HeuristicsEvent;
use FancyHeuristics\Models\HeuristicsPixelPing;
use FancyHeuristics\Models\HeuristicsSession;
use FancyHeuristics\Support\PathRedactor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

/*
 * A page address can hold a one-time secret. None may reach the database.
 * Every token below is made up.
 */

const HEX_TOKEN = '9f2c4e7a1b3d5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8';

beforeEach(function () {
    Carbon::setTestNow('2026-12-25 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function pixelPing(string $path): void
{
    test()->postJson('/heuristics/pixel', [
        'siteKey' => 's', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => $path,
    ])->assertStatus(202);
}

it('replaces the secret parts of a path', function (string $path, string $expected) {
    $redactor = new PathRedactor;

    expect($redactor->path($path))->toBe($expected)
        ->and($redactor->path($expected))->toBe($expected);
})->with([
    'hex token' => ['/account/'.HEX_TOKEN, '/account/:token'],
    'after a secret word' => ['/reset-password/'.HEX_TOKEN, '/reset-password/:token'],
    'short code after a secret word' => ['/invites/accept/k7Pq2', '/invites/accept/:token'],
    'digits after a secret word' => ['/verify/482913', '/verify/:token'],
    'every part after a secret word' => ['/email/verify/42/'.substr(HEX_TOKEN, 0, 40), '/email/verify/:token/:token'],
    'plain words after a secret word' => ['/password/email/sent', '/password/email/sent'],
    'plain word then code' => ['/password/ab12/edit', '/password/:token/edit'],
    'case of the word' => ['/Reset-Password/abc', '/Reset-Password/:token'],
    'mixed case and digits' => ['/notifications/project-creation/aZ3kQ9xV7mB2nL5pR8tW', '/notifications/project-creation/:token'],
    'mixed case, no digits' => ['/i/aZkQxVmBnLpRtWcYdF', '/i/:token'],
    'base64url with separators' => ['/i/aB3-dE9_xK2mN7pQ-4rS', '/i/:token'],
    'signed token with dots' => ['/open/eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.dBjftJeZ4CVP', '/open/:token'],
    'ulid' => ['/p/01KYWM29H98CF1ZXRV8BQ4C5MR', '/p/:token'],
    'uuid' => ['/users/550e8400-e29b-41d4-a716-446655440000', '/users/:token'],
    'hash at the end of a slug' => ['/posts/my-first-post-3f9a8b2c1d4e5f60', '/posts/:token'],
    'email address' => ['/people/someone@example.com', '/people/:token'],
    'encoded email address' => ['/people/someone%40example.com/edit', '/people/:token/edit'],
    'encoded secret word' => ['/%72eset-password/abc', '/%72eset-password/:token'],
    'encoded separator in the word' => ['/reset%2Dpassword/abc', '/reset%2Dpassword/:token'],
    'encoded token' => ['/r/%61%5A%33%6B%51%39%78%56%37%6D%42%32%6E%4C%35%70%52%38%74%57', '/r/:token'],
    'encoded twice' => ['/%2572eset-password/abc', '/%2572eset-password/:token'],
    'encoded slash' => ['/reset-password%2Fabc/next', '/:token/:token'],
    'underscores' => ['/reset_password/abc', '/reset_password/:token'],
    'camel case word' => ['/resetPassword/abc', '/resetPassword/:token'],
    'file extension' => ['/reset-password.php/abc', '/reset-password.php/:token'],
    'django reset' => ['/reset/MQ/c5x-9f2c4e7a1b3d5f607182', '/reset/:token/:token'],
    'trailing slash' => ['/reset-password/abc/', '/reset-password/:token/'],
]);

it('leaves ordinary paths alone', function (string $path) {
    expect((new PathRedactor)->path($path))->toBe($path);
})->with([
    '/', '', '/about', '/orders/123', '/orders/20261225123456789', '/blog/2026/12/a-long-ordinary-post-title-about-gardens',
    '/docs/getting-started/internationalization', '/wiki/World_War_2_Overview', '/components/ReactFancyDataGrid',
    '/packages/fancy-heuristics-js', '/r/caf%C3%A9-au-lait', '/r/%E6%97%A5%E6%9C%AC%E8%AA%9E', '/r/日本語のページ',
    '/orders/:id', '/share/{code}', '/invite/[token]', '/reset-password', '/releases/v5.72.1',
]);

it('strips referrers down to scheme, host and redacted path', function (string $url, string $expected) {
    expect((new PathRedactor)->url($url))->toBe($expected);
})->with([
    ['https://app.example.com/reset-password/'.HEX_TOKEN.'?email=a%40b.c#x', 'https://app.example.com/reset-password/:token'],
    ['https://user:pass@app.example.com/docs', 'https://app.example.com/docs'],
    ['https://www.google.com/search?q=fancy', 'https://www.google.com/search'],
    ['https://example.com/', 'https://example.com/'],
    ['https://example.com', 'https://example.com'],
    ['android-app://com.example.reader/', 'android-app://com.example.reader/'],
    ['/invite/abc', '/invite/:token'],
]);

it('stores no secret from a pixel ping', function () {
    pixelPing('/reset-password/'.HEX_TOKEN.'?email=someone@example.com');

    expect(HeuristicsPixelPing::sole()->path)->toBe('/reset-password/:token');
});

it('accepts a long token, because only its placeholder is stored', function () {
    pixelPing('/reset-password/'.str_repeat('a1', 200));

    expect(HeuristicsPixelPing::sole()->path)->toBe('/reset-password/:token');
});

it('stores no secret from a collected batch', function (array $event) {
    $this->postJson('/heuristics/collect', [
        'siteKey' => 's', 'sessionId' => 'v', 'events' => [$event],
        'context' => ['referrer' => 'https://app.example.com/invites/accept/'.HEX_TOKEN.'?t='.HEX_TOKEN],
    ])->assertStatus(202)->assertJson(['accepted' => 1]);

    $stored = json_encode([HeuristicsEvent::sole()->getAttributes(), HeuristicsSession::sole()->getAttributes()]);

    expect($stored)->not->toContain(HEX_TOKEN)
        ->and(HeuristicsEvent::sole()->path)->toBe('/reset-password/:token')
        ->and(HeuristicsSession::sole()->landing_path)->toBe('/reset-password/:token')
        ->and(HeuristicsSession::sole()->exit_path)->toBe('/reset-password/:token')
        ->and(HeuristicsSession::sole()->referrer)->toBe('https://app.example.com/invites/accept/:token')
        ->and(HeuristicsSession::sole()->referrer_host)->toBe('app.example.com');
})->with([
    'v1' => [['kind' => 'pageview', 'path' => '/reset-password/'.HEX_TOKEN]],
    'v2' => [['name' => 'ui.view', 'path' => '/reset-password/'.HEX_TOKEN]],
    'v2 with a raw pattern' => [['name' => 'ui.view', 'path' => '/reset-password/'.HEX_TOKEN, 'route' => ['pattern' => '/reset-password/'.HEX_TOKEN]]],
    'v2 with the path in route' => [['name' => 'ui.view', 'route' => ['path' => '/reset-password/'.HEX_TOKEN]]],
]);

it('still derives :id patterns for record ids', function () {
    Heuristics::record(['siteKey' => 's', 'kind' => 'pageview', 'path' => '/users/550e8400-e29b-41d4-a716-446655440000/orders/12']);

    expect(HeuristicsEvent::sole()->route_pattern)->toBe('/users/:id/orders/:id')
        ->and(HeuristicsEvent::sole()->path)->toBe('/users/:token/orders/12');
});

it('finds stored events by the address the caller knows', function () {
    Heuristics::record(['siteKey' => 's', 'kind' => 'click', 'path' => '/invite/abc', 'x' => 5, 'y' => 5, 'vw' => 10, 'vh' => 10]);

    expect(Heuristics::events('s', ['path' => '/invite/abc']))->toHaveCount(1)
        ->and(Heuristics::heatmap('s', '/invite/abc')['sample_count'])->toBe(1);
});

it('can be configured', function () {
    config(['heuristics.paths.secret_words' => ['ticket']]);
    pixelPing('/ticket/abc');
    pixelPing('/invite/abc');
    config(['heuristics.paths.redact' => false]);
    pixelPing('/ticket/abc');

    expect(HeuristicsPixelPing::orderBy('id')->pluck('path')->all())->toBe(['/ticket/:token', '/invite/abc', '/ticket/abc']);
});

function seedUnredacted(): void
{
    config(['heuristics.paths.redact' => false]);
    foreach (['a' => '2026-06-05', 'b' => '2026-07-01'] as $code => $day) {
        HeuristicsPixelPing::create(['site_key' => 's', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/invite/'.$code, 'pinged_at' => $day]);
    }
    HeuristicsPixelPing::create(['site_key' => 'other', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/invite/c', 'pinged_at' => '2026-08-01']);
    HeuristicsPixelPing::create(['site_key' => 's', 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/about', 'pinged_at' => '2026-08-01']);
    Heuristics::collect(['siteKey' => 's', 'sessionId' => 'v', 'events' => [['kind' => 'pageview', 'path' => '/reset-password/'.HEX_TOKEN]],
        'context' => ['referrer' => 'https://example.com/reset-password/'.HEX_TOKEN]]);
}

it('counts stored secrets by form without changing or printing them', function () {
    seedUnredacted();

    Artisan::call('heuristics:redact-paths', ['--dry-run' => true, '--json' => true]);
    $output = Artisan::output();
    $report = json_decode($output, true);

    expect($output)->not->toContain(HEX_TOKEN)->not->toContain('/invite/a')
        ->and($report['report'])->toContain([
            'site' => 's', 'field' => 'pixel_pings.path', 'form' => '/invite/:token', 'rows' => 2,
            'first' => '2026-06-05 00:00:00', 'last' => '2026-07-01 00:00:00',
        ])
        ->and(array_column($report['report'], 'field'))->toContain('events.path', 'sessions.landing_path', 'sessions.exit_path', 'sessions.referrer')
        ->and(HeuristicsPixelPing::where('path', 'like', '/invite/:%')->count())->toBe(0);
});

it('redacts stored rows once, and only the site asked for', function () {
    seedUnredacted();

    expect($this->artisan('heuristics:redact-paths', ['--force' => true, '--site' => 's']))->toBe(0);
    expect(HeuristicsPixelPing::where('site_key', 'other')->sole()->path)->toBe('/invite/c');

    expect($this->artisan('heuristics:redact-paths', ['--force' => true]))->toBe(0);

    $everything = json_encode([HeuristicsEvent::all()->toArray(), HeuristicsSession::all()->toArray(), HeuristicsPixelPing::all()->toArray()]);
    expect($everything)->not->toContain(HEX_TOKEN)
        ->and(HeuristicsPixelPing::orderBy('id')->pluck('path')->all())->toBe(['/invite/:token', '/invite/:token', '/invite/:token', '/about']);

    Artisan::call('heuristics:redact-paths', ['--dry-run' => true, '--json' => true]);
    expect(json_decode(Artisan::output(), true)['total'])->toBe(0);
});

it('asks before redacting', function () {
    seedUnredacted();

    // With nobody to answer, the question counts as a no.
    expect($this->artisan('heuristics:redact-paths', ['--no-interaction' => true]))->toBe(1);

    expect(HeuristicsPixelPing::where('path', '/invite/a')->count())->toBe(1);
});
