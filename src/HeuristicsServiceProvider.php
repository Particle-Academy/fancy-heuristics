<?php

declare(strict_types=1);

namespace FancyHeuristics;

use FancyHeuristics\Console\Commands\BackfillTaxonomyCommand;
use FancyHeuristics\Console\Commands\PruneCommand;
use FancyHeuristics\Console\Commands\RedactPathsCommand;
use FancyHeuristics\Console\Commands\VerifyPixelsCommand;
use FancyHeuristics\Contracts\HostResolver;
use FancyHeuristics\Contracts\PageFetcher;
use FancyHeuristics\Services\EventCollector;
use FancyHeuristics\Services\HeatmapAggregator;
use FancyHeuristics\Services\SafePageFetcher;
use FancyHeuristics\Support\DnsHostResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Fancy Heuristics Service Provider.
 *
 * Merges config, loads + publishes migrations, loads the ingestion routes,
 * registers the `heuristics:verify-pixels` command, and binds the
 * HeuristicsManager singleton behind the `heuristics` facade accessor.
 *
 * Scheduling the twice-daily verifier is the host's job. Example
 * (bootstrap/app.php ->withSchedule, Laravel 11+):
 *
 *   use Illuminate\Console\Scheduling\Schedule;
 *
 *   ->withSchedule(function (Schedule $schedule) {
 *       $schedule->command('heuristics:verify-pixels')
 *           ->cron(config('heuristics.verify.cron')); // default: 03:00 & 15:00
 *   })
 */
class HeuristicsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/heuristics.php', 'heuristics');

        $this->app->singleton('heuristics', function ($app) {
            return new HeuristicsManager(
                $app->make(EventCollector::class),
                $app->make(HeatmapAggregator::class),
            );
        });

        $this->app->alias('heuristics', HeuristicsManager::class);

        $this->app->bindIf(HostResolver::class, DnsHostResolver::class);

        // The verifier's fetcher. Hosts override it with
        // `heuristics.verify.fetcher` or by rebinding PageFetcher; whatever
        // they bind takes over the SSRF guarantees SafePageFetcher gives.
        $this->app->bindIf(PageFetcher::class, function ($app) {
            $class = config('heuristics.verify.fetcher') ?: SafePageFetcher::class;
            $fetcher = $app->make($class);

            if (! $fetcher instanceof PageFetcher) {
                throw new \InvalidArgumentException(
                    'heuristics.verify.fetcher must implement '.PageFetcher::class.", got {$class}"
                );
            }

            return $fetcher;
        });
    }

    public function boot(): void
    {
        $this->registerMigrations();
        $this->registerPublishables();
        $this->registerRoutes();
        $this->registerCommands();
    }

    protected function registerMigrations(): void
    {
        if (config('heuristics.migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }

    protected function registerPublishables(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/heuristics.php' => config_path('heuristics.php'),
        ], 'heuristics-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'heuristics-migrations');

        $this->publishes([
            __DIR__.'/../config/heuristics.php' => config_path('heuristics.php'),
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'heuristics');
    }

    protected function registerRoutes(): void
    {
        if (config('heuristics.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/heuristics.php');
        }
    }

    protected function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            VerifyPixelsCommand::class,
            PruneCommand::class,
            RedactPathsCommand::class,
            BackfillTaxonomyCommand::class,
        ]);
    }
}
