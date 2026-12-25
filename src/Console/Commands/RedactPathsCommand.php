<?php

declare(strict_types=1);

namespace FancyHeuristics\Console\Commands;

use FancyHeuristics\Models\HeuristicsEvent;
use FancyHeuristics\Models\HeuristicsPixelPing;
use FancyHeuristics\Models\HeuristicsSession;
use FancyHeuristics\Support\PathRedactor;
use Illuminate\Console\Command;

/**
 * Applies the path rules to rows stored before they existed.
 *
 *   php artisan heuristics:redact-paths --dry-run  # count only
 *   php artisan heuristics:redact-paths            # replace, cannot be undone
 *
 * Reports the redacted form, a count and the first and last date. It never
 * prints a stored value.
 */
class RedactPathsCommand extends Command
{
    protected $signature = 'heuristics:redact-paths
        {--dry-run : Count what would change, change nothing}
        {--site= : Only this site key}
        {--json : Print the report as JSON}
        {--force : Do not ask first}';

    protected $description = 'Replace token-like parts of stored paths and referrers.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $this->option('force')
            && ! $this->confirm('This replaces stored paths and cannot be undone. Continue?')) {
            return self::FAILURE;
        }

        // The rules apply here even when the app has turned them off for new rows.
        $words = config('heuristics.paths.secret_words');
        $redactor = new PathRedactor(is_array($words) ? array_values(array_map(strval(...), $words)) : null);

        $rows = [];
        foreach ($this->columns() as [$table, $column, $time, $isUrl]) {
            foreach ($this->apply($redactor, $table, $column, $time, $isUrl, $dryRun) as $row) {
                $rows[] = $row;
            }
        }

        $total = array_sum(array_column($rows, 'rows'));

        if ($this->option('json')) {
            $this->line((string) json_encode(['dryRun' => $dryRun, 'total' => $total, 'report' => $rows], JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['site', 'field', 'redacted form', 'rows', 'first', 'last'], array_map(array_values(...), $rows));
        $this->info(sprintf('%s %d value(s).', $dryRun ? 'Dry run: would redact' : 'Redacted', $total));

        return self::SUCCESS;
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: bool}> table, column, time column, is a URL */
    private function columns(): array
    {
        $events = (new HeuristicsEvent)->getTable();
        $sessions = (new HeuristicsSession)->getTable();

        return [
            [$events, 'path', 'occurred_at', false],
            [$events, 'route_pattern', 'occurred_at', false],
            [(new HeuristicsPixelPing)->getTable(), 'path', 'pinged_at', false],
            [$sessions, 'landing_path', 'started_at', false],
            [$sessions, 'exit_path', 'started_at', false],
            [$sessions, 'referrer', 'started_at', true],
        ];
    }

    /** @return list<array{site: string, field: string, form: string, rows: int, first: string, last: string}> */
    private function apply(PathRedactor $redactor, string $table, string $column, string $time, bool $isUrl, bool $dryRun): array
    {
        $connection = (new HeuristicsEvent)->getConnection();
        $site = $this->option('site');

        // One row per distinct value: a busy table has far fewer paths than rows.
        $values = $connection->table($table)
            ->select(['site_key', $column])
            ->selectRaw("COUNT(*) as n, MIN({$time}) as first_at, MAX({$time}) as last_at")
            ->whereNotNull($column)
            ->when(is_string($site) && $site !== '', fn ($q) => $q->where('site_key', $site))
            ->groupBy('site_key', $column)
            ->orderBy('site_key')
            ->get();

        $report = [];
        foreach ($values as $value) {
            $old = (string) $value->{$column};
            $new = $isUrl ? $redactor->url($old) : $redactor->path($old);

            if ($new === $old) {
                continue;
            }

            if (! $dryRun) {
                $connection->table($table)
                    ->where('site_key', $value->site_key)
                    ->where($column, $old)
                    ->update([$column => $new]);
            }

            $key = $value->site_key."\n".$new;
            $first = (string) $value->first_at;
            $last = (string) $value->last_at;
            $known = $report[$key] ?? null;

            $report[$key] = [
                'site' => (string) $value->site_key,
                'field' => substr($table, strlen((string) config('heuristics.table_prefix', 'heuristics_'))).'.'.$column,
                'form' => $new,
                'rows' => (int) $value->n + ($known['rows'] ?? 0),
                'first' => $known === null ? $first : min($known['first'], $first),
                'last' => $known === null ? $last : max($known['last'], $last),
            ];
        }

        return array_values($report);
    }
}
