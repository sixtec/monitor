<?php

namespace Sixtec\Monitor;

use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Sixtec\Monitor\Events\Recorder;
use Throwable;

/**
 * What the app tells the agent from its own code, through the `Monitor`
 * facade: checks written as closures, business metrics (counters, gauges,
 * timings) and the scheduled tasks to watch one by one.
 *
 * Nothing here talks to the panel or slows a request down: metrics and task
 * runs go to the cache, and the agent reads them when it builds the report.
 * Recording never throws — a metric that cannot be stored is dropped.
 */
class Monitor
{
    /** @var array<string, array{label: string, callback: Closure}> */
    private array $checks = [];

    /** @var array<string, array{label: string, event: Event, grace: ?int}> */
    private array $tasks = [];

    public function __construct(private Metrics $metrics, private Recorder $recorder) {}

    /**
     * The package's own state (metrics, task runs, scheduler heartbeat):
     * `sixtec-monitor.store`, or the app's default cache store.
     */
    public static function cache(): Repository
    {
        return Cache::store(config('sixtec-monitor.store') ?: null);
    }

    /** Whether the agent is set up to send: without a key, nothing is recorded. */
    public static function active(): bool
    {
        return filled(config('sixtec-monitor.key'));
    }

    /**
     * A check written as a closure, run on every report. It may return a
     * Result, several Results, true (ok), false (critical) or null (does not
     * apply here). An exception becomes a critical component with a generic
     * message, like a Probe class.
     *
     * @param  Closure(): (Result|iterable<Result>|bool|null)  $callback
     */
    public function check(string $key, string $label, Closure $callback): void
    {
        $this->checks[$key] = ['label' => $label, 'callback' => $callback];
    }

    /**
     * Who was using the app when an error, trace or log was recorded:
     * `tenant` (the customer company), `user` (an id, never a name) and
     * `tags`. Runs only when there is something to record.
     *
     * @param  Closure(): array{tenant?: string|int|null, user?: string|int|null, tags?: array<string, string|int|bool|null>}  $callback
     */
    public function context(Closure $callback): void
    {
        $this->recorder->contextUsing($callback);
    }

    /**
     * Last look at an event before it is recorded: return it changed, or
     * null to drop it.
     *
     * @param  Closure(array<string, mixed>): (array<string, mixed>|null)  $callback
     */
    public function beforeSend(Closure $callback): void
    {
        $this->recorder->filterUsing($callback);
    }

    /** Records an exception the app caught and handled. */
    public function captureException(Throwable $error): void
    {
        $this->recorder->error($error);
    }

    /** Counts something that happened (an order, a payment received). */
    public function increment(string $name, int $by = 1, array $tags = []): void
    {
        $this->metrics->increment($name, $by, $tags);
    }

    /** Records a level at this moment (invoices waiting, open tickets). The last value of each minute wins. */
    public function gauge(string $name, int|float $value, array $tags = []): void
    {
        $this->metrics->gauge($name, $value, $tags);
    }

    /** Records how long something took, in milliseconds. */
    public function timing(string $name, float $milliseconds, array $tags = []): void
    {
        $this->metrics->timing($name, $milliseconds, $tags);
    }

    /**
     * Runs the callback and records how long it took, even when it throws.
     * Returns what the callback returns; its exceptions are the app's and
     * pass through.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function measure(string $name, Closure $callback, array $tags = []): mixed
    {
        $start = hrtime(true);

        try {
            return $callback();
        } finally {
            $this->timing($name, (hrtime(true) - $start) / 1e6, $tags);
        }
    }

    /**
     * Watches a scheduled task (`->monitored()`): records each run and makes
     * it a component of the report — late, failed or ok.
     */
    public function watch(Event $event, ?string $name = null, ?int $graceMinutes = null): void
    {
        $label = $name ?? $this->taskLabel($event);

        if ($label === null) {
            return;
        }

        // `erp:sync --full` → `erp_sync_full`
        $key = Str::limit(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(Str::ascii($label))), '_'), 60, '');

        if ($key === '') {
            return;
        }
        $this->tasks[$key] = ['label' => $label, 'event' => $event, 'grace' => $graceMinutes];

        $event->before(fn () => ScheduledTaskState::started($key));
        $event->onSuccess(fn () => ScheduledTaskState::finished($key, 0));
        $event->onFailure(fn () => ScheduledTaskState::finished($key, (int) $event->exitCode));
    }

    /**
     * Runs the closure checks.
     *
     * @return list<Result>
     */
    public function runChecks(): array
    {
        $results = [];

        foreach ($this->checks as $key => $check) {
            $results = [...$results, ...$this->runCheck($key, $check['label'], $check['callback'])];
        }

        return $results;
    }

    /**
     * @return array<string, array{label: string, event: Event, grace: ?int}>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }

    public function metrics(): Metrics
    {
        return $this->metrics;
    }

    /**
     * @return list<Result>
     */
    private function runCheck(string $key, string $label, Closure $callback): array
    {
        try {
            $outcome = $callback();
        } catch (Throwable $error) {
            return [Result::critical($key, $label, 'Failed: '.class_basename($error).'.')];
        }

        return match (true) {
            $outcome instanceof Result => [$outcome],
            $outcome === true => [Result::ok($key, $label)],
            $outcome === false => [Result::critical($key, $label, 'Check failed.')],
            is_iterable($outcome) => array_values(array_filter([...$outcome], fn ($result): bool => $result instanceof Result)),
            default => [],
        };
    }

    /**
     * The task's name: its description (`->name()`, `->description()`) or
     * the artisan command without the PHP binary. A closure with no name
     * cannot be told apart from the others, so it is not watched.
     */
    private function taskLabel(Event $event): ?string
    {
        if (is_string($event->description) && $event->description !== '') {
            return $event->description;
        }

        if (! is_string($event->command) || $event->command === '') {
            return null;
        }

        // `'/usr/bin/php' 'artisan' erp:sync` → `erp:sync`
        return trim(preg_replace('/^.*?\bartisan[\'"]?\s+/', '', $event->command) ?? $event->command) ?: null;
    }
}
