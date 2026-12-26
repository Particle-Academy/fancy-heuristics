<?php

declare(strict_types=1);

use FancyHeuristics\Facades\Heuristics;
use FancyHeuristics\Http\Middleware\HandleHeuristicsCors;
use FancyHeuristics\Models\HeuristicsEvent;
use FancyHeuristics\Models\HeuristicsPixelPing;
use FancyHeuristics\Models\HeuristicsSession;
use FancyHeuristics\Support\PathRedactor;
use FancyHeuristics\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ParticleAcademy\Conformance\Conformance;
use Symfony\Component\HttpFoundation\Response;

/*
 * The shared server tables for this contract. The Python server runs the same
 * rows from the same files, so a rule the two disagree on is a red row on one
 * side. Read from the INSTALLED package, never a sibling checkout.
 *
 * Each row is its own test, so each starts with an empty database.
 */

/** Moved deliberately, with the range in composer.json. A pin that follows disk asserts nothing. */
const PINNED_SUITE_VERSION = '0.70.0';

/** Suite ids are spelled out, so a reader (or a tool) can see which suites this package runs. */
const HEURISTICS_SUITES = [
    'heuristics/wire' => 28,
    'heuristics/cors' => 14,
    'heuristics/heatmap' => 7,
    'heuristics/sessions' => 7,
    'heuristics/pixel' => 13,
    'heuristics/prune' => 5,
    'heuristics/paths' => 87,
];

function conformanceMs(mixed $at): ?int
{
    return $at === null ? null : (int) $at->getTimestampMs();
}

/**
 * Public ingestion of every batch, projected as SPEC.md says.
 *
 * @param  array<string, mixed>  $in
 * @return array{0: list<array<string, mixed>>, 1: bool} [responses, leaked]
 */
function conformanceIngest(array $in): array
{
    $responses = [];
    $sent = '';

    foreach ($in['batches'] as $batch) {
        try {
            $body = Heuristics::ingest($batch, public: true)->toResponse();
            $sent .= json_encode($body, JSON_THROW_ON_ERROR);

            foreach ($body['errors'] as $i => $error) {
                expect($error['code'])->toBeString()->not->toBe('');
                if (! in_array($error['code'], ['invalid_path', 'unknown_name', 'invalid_event_id'], true)) {
                    $body['errors'][$i]['code'] = '<nonempty-code>';
                }
            }
            $responses[] = ['status' => 202, ...$body];
        } catch (ValidationException $e) {
            $sent .= json_encode($e->errors(), JSON_THROW_ON_ERROR);
            $fields = array_keys($e->errors());
            sort($fields, SORT_STRING);
            $responses[] = ['status' => $e->status, 'validation' => $fields];
        }
    }

    $leaked = array_any($in['secrets'] ?? [], static fn (string $secret): bool => str_contains($sent, $secret));

    return [$responses, $leaked];
}

/** @param array<string, mixed> $in */
function conformanceWire(array $in): array
{
    [$responses, $leaked] = conformanceIngest($in);

    return [
        'responses' => $responses,
        'events' => HeuristicsEvent::query()->orderBy('id')->get()->map(static fn (HeuristicsEvent $e): array => [
            'siteKey' => $e->site_key,
            'sessionId' => $e->session_id,
            'eventId' => $e->event_id,
            'schemaVersion' => $e->schema_version,
            'name' => $e->name,
            'kind' => $e->kind,
            'actor' => $e->actor,
            'path' => $e->path,
            'ts' => conformanceMs($e->occurred_at),
            'route' => ['name' => $e->route_name, 'pattern' => $e->route_pattern],
            'title' => $e->title,
            'target' => [
                'component' => $e->component,
                'part' => $e->part,
                'instance' => $e->instance,
                'role' => $e->role,
                'name' => $e->target_name,
            ],
            'props' => $e->props,
            'meta' => $e->meta,
            'legacy' => ['targetId' => $e->target_id, 'label' => $e->label],
        ])->all(),
        'leaked' => $leaked,
    ];
}

/** @param array<string, mixed> $in */
function conformanceSessions(array $in): array
{
    conformanceIngest($in);

    return [
        'sessions' => HeuristicsSession::query()->orderBy('site_key')->orderBy('session_id')->get()->map(static fn (HeuristicsSession $s): array => [
            'siteKey' => $s->site_key,
            'sessionId' => $s->session_id,
            'actor' => $s->actor,
            'startedAt' => conformanceMs($s->started_at),
            'lastEventAt' => conformanceMs($s->last_event_at),
            'landingPath' => $s->landing_path,
            'exitPath' => $s->exit_path,
            'durationMs' => $s->duration_ms,
            'events' => $s->events,
            'pageviews' => $s->pageviews,
            'isBounce' => $s->is_bounce,
            'lang' => $s->lang,
            'utmSource' => $s->utm_source,
        ])->all(),
        'storedEvents' => HeuristicsEvent::query()->count(),
    ];
}

/** @param array<string, mixed> $in */
function conformanceCors(array $in): array
{
    config(['heuristics.routes.cors.allowed_origins' => $in['allowed_origins']]);

    $request = Request::create('/heuristics/collect', $in['method']);
    if ($in['origin'] !== null) {
        $request->headers->set('Origin', $in['origin']);
    }

    $response = (new HandleHeuristicsCors)->handle($request, static function () use ($in): Response {
        $downstream = new Response('', $in['downstream_status']);
        $downstream->setVary($in['existing_vary']);

        return $downstream;
    });

    $vary = $response->getVary();
    sort($vary, SORT_STRING);

    return [
        'status' => $response->getStatusCode(),
        'allow_origin' => $response->headers->all('Access-Control-Allow-Origin'),
        'allow_credentials' => $response->headers->get('Access-Control-Allow-Credentials'),
        'allow_methods' => $response->headers->get('Access-Control-Allow-Methods'),
        'allow_headers' => $response->headers->get('Access-Control-Allow-Headers'),
        'max_age' => $response->headers->get('Access-Control-Max-Age'),
        'vary' => $vary,
    ];
}

/** @param array<string, mixed> $in */
function conformanceHeatmap(array $in): array
{
    foreach ($in['events'] as $event) {
        $at = Carbon::createFromTimestampMs($event['ts']);
        unset($event['ts']);
        HeuristicsEvent::create([...$event, 'occurred_at' => $at]);
    }

    $range = isset($in['range'])
        ? array_combine(['from', 'to'], array_map(Carbon::createFromTimestampMs(...), $in['range']))
        : null;

    return Heuristics::heatmap($in['site'], $in['path'], $in['grid'], $range);
}

/** @param array<string, mixed> $in */
function conformancePixel(TestCase $test, array $in): array
{
    $responses = [];

    foreach ($in['requests'] as $request) {
        if ($in['operation'] === 'trusted') {
            expect(Heuristics::ping($request)->id)->toBeInt()->toBeGreaterThan(0);
            $responses[] = ['status' => 202, 'ok' => true];

            continue;
        }

        $response = $test->postJson('/heuristics/pixel', $request);

        if ($response->getStatusCode() === 422) {
            $fields = array_keys($response->json('errors'));
            sort($fields, SORT_STRING);
            $responses[] = ['status' => 422, 'validation' => $fields];

            continue;
        }

        expect($response->json('id'))->toBeInt()->toBeGreaterThan(0);
        $responses[] = ['status' => $response->getStatusCode(), 'ok' => $response->json('ok')];
    }

    return [
        'responses' => $responses,
        'pings' => HeuristicsPixelPing::query()->orderBy('id')->get()->map(static fn (HeuristicsPixelPing $p): array => [
            'siteKey' => $p->site_key,
            'style' => $p->style,
            'mode' => $p->mode,
            'visible' => $p->visible,
            'path' => $p->path,
            'ts' => conformanceMs($p->pinged_at),
        ])->all(),
    ];
}

/** @param array<string, mixed> $in */
function conformancePrune(array $in): array
{
    foreach ($in['retention'] ?? [] as $key => $days) {
        config([$key === 'events_days' ? 'heuristics.retention_days' : "heuristics.retention.{$key}" => $days]);
    }

    $at = static fn (array $row): Carbon => Carbon::createFromTimestampMs($in['now'] - $row['ageMs']);

    foreach ($in['seed']['events'] as $row) {
        HeuristicsEvent::create(['site_key' => 'suite', 'event_id' => $row['id'], 'kind' => $row['kind'], 'path' => '/', 'occurred_at' => $at($row)]);
    }
    foreach ($in['seed']['pings'] as $row) {
        HeuristicsPixelPing::create(['site_key' => $row['id'], 'style' => 'badge', 'mode' => 'floating', 'visible' => true, 'path' => '/', 'pinged_at' => $at($row)]);
    }
    foreach ($in['seed']['sessions'] as $row) {
        HeuristicsSession::create(['site_key' => 'suite', 'session_id' => $row['id'], 'started_at' => $at($row), 'last_event_at' => $at($row)]);
    }
    foreach ($in['seed']['receipts'] as $row) {
        DB::table('heuristics_ingest_receipts')->insert(['site_key' => 'suite', 'batch_id' => $row['id'], 'received_at' => $at($row)]);
    }

    $ids = static fn (string $table, string $column): array => DB::table($table)->orderBy($column)->pluck($column)->all();
    $snapshot = static fn (): array => [
        'events' => $ids('heuristics_events', 'event_id'),
        'pings' => $ids('heuristics_pixel_pings', 'site_key'),
        'sessions' => $ids('heuristics_sessions', 'session_id'),
        'receipts' => $ids('heuristics_ingest_receipts', 'batch_id'),
    ];

    return [
        'before' => $snapshot(),
        'dry' => Heuristics::prune(dryRun: true),
        'afterDry' => $snapshot(),
        'removed' => Heuristics::prune(),
        'remaining' => $snapshot(),
        'repeat' => Heuristics::prune(),
    ];
}

/** @param array<string, mixed> $in */
function conformancePath(array $in): string
{
    $rule = PathRedactor::fromConfig();

    return match ($in['kind']) {
        'path' => $rule->path($in['value']),
        'url' => $rule->url($in['value']),
    };
}

afterEach(function () {
    Carbon::setTestNow();
});

it('runs the pinned suite version', function () {
    $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require-dev']['particle-academy/fancy-conformance'])->toBe('^'.PINNED_SUITE_VERSION);
    expect(Conformance::version())->toBe(PINNED_SUITE_VERSION);
});

it('covers every row of every suite that applies to a PHP server', function () {
    foreach (HEURISTICS_SUITES as $suite => $rows) {
        $cases = Conformance::cases($suite);

        expect($cases)->toHaveCount($rows, $suite);
        expect(array_filter($cases, static fn (array $c): bool => isset($c['skip']['php'])))->toBe([], $suite);
    }

    // Any other suite of this contract must say, row by row, why PHP is exempt.
    // A new suite that applies to PHP fails here until it is added above.
    $others = array_filter(
        Conformance::listSuites(),
        static fn (string $s): bool => str_starts_with($s, 'heuristics/') && ! isset(HEURISTICS_SUITES[$s]),
    );
    foreach ($others as $suite) {
        foreach (Conformance::cases($suite) as $case) {
            expect($case['skip']['php'] ?? '')->not->toBe('', "{$suite}/{$case['id']} applies to PHP and is not run");
        }
    }
});

it('agrees with', function (string $suite, array $case) {
    $in = $case['input'];

    if (isset($in['now'])) {
        Carbon::setTestNow(Carbon::createFromTimestampMs($in['now']));
    }
    foreach ($in['limits'] ?? [] as $key => $value) {
        expect(config('heuristics.limits'))->toHaveKey($key);
        config(["heuristics.limits.{$key}" => $value]);
    }
    config(['heuristics.names' => $in['names'] ?? []]);

    $actual = match ($suite) {
        'heuristics/wire' => conformanceWire($in),
        'heuristics/cors' => conformanceCors($in),
        'heuristics/heatmap' => conformanceHeatmap($in),
        'heuristics/sessions' => conformanceSessions($in),
        'heuristics/pixel' => conformancePixel($this, $in),
        'heuristics/prune' => conformancePrune($in),
        'heuristics/paths' => conformancePath($in),
    };

    expect(Conformance::equals($actual, $case['expected']))->toBeTrue(
        "{$suite}/{$case['id']}\nexpected: ".json_encode($case['expected'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ."\nactual:   ".json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    );
})->with(function (): Generator {
    foreach (array_keys(HEURISTICS_SUITES) as $suite) {
        foreach (Conformance::cases($suite) as $case) {
            yield "{$suite}/{$case['id']}" => [$suite, $case];
        }
    }
});
