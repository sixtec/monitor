<?php

namespace Sixtec\Monitor;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Business metrics, recorded in the cache one bucket per minute and read by
 * the agent when it builds the report.
 *
 * - counter: what happened in the minute (orders, payments) — summed.
 * - gauge: a level (invoices waiting) — the last value of the minute.
 * - timing: how long something took — count, sum and max of the minute.
 *
 * Each series (type + name + tags) is listed in a registry, so the agent
 * knows what to read and the panel knows a series exists even in a minute
 * with nothing in it: a counter that stops counting is a signal.
 *
 * The report carries every closed minute since the last delivered one (at
 * most `window_minutes`). The cursor only moves after the panel accepts the
 * report, so a push that fails is resent with the next one.
 *
 * Counters are exact on stores with atomic increments (Redis, Memcached,
 * database). On the `file` store, concurrent increments can be lost; the
 * `array` store lives only as long as the process and records nothing useful.
 */
class Metrics
{
    private const PREFIX = 'sixtec-monitor:metrics:';

    private const REGISTRY = self::PREFIX.'series';

    private const CURSOR = self::PREFIX.'cursor';

    private const NAME = '/^[a-z0-9][a-z0-9_.\-]{0,63}$/';

    private const MAX_TAGS = 5;

    /** @var array<string, true> series already confirmed in the registry by this process */
    private array $registered = [];

    /** @var array<string, true> problems already logged by this process */
    private array $warned = [];

    public function increment(string $name, int $by, array $tags): void
    {
        $this->record('counter', $name, $tags, function (Repository $cache, string $bucket) use ($by): void {
            $this->add($cache, $bucket, $by);
        });
    }

    public function gauge(string $name, int|float $value, array $tags): void
    {
        $this->record('gauge', $name, $tags, function (Repository $cache, string $bucket) use ($value): void {
            $cache->put($bucket, $value, $this->ttl());
        });
    }

    public function timing(string $name, float $milliseconds, array $tags): void
    {
        $milliseconds = max(0, (int) round($milliseconds));

        $this->record('timing', $name, $tags, function (Repository $cache, string $bucket) use ($milliseconds): void {
            $this->add($cache, "{$bucket}:count", 1);
            $this->add($cache, "{$bucket}:sum", $milliseconds);

            // Read-then-write: two processes finishing in the same instant
            // may keep the smaller one. The max is an indication; count and
            // sum are exact.
            if ($milliseconds > (int) $cache->get("{$bucket}:max", -1)) {
                $cache->put("{$bucket}:max", $milliseconds, $this->ttl());
            }
        });
    }

    /**
     * The `metrics` section of the report: every series and its points for
     * the closed minutes not yet delivered. Null when the app records none.
     *
     * @return array{from: string, to: string, series: list<array{name: string, type: string, tags: array<string, string>, points: list<array<string, int|float|string>>}>}|null
     */
    public function collect(): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $cache = Monitor::cache();
        $registry = (array) $cache->get(self::REGISTRY, []);

        if ($registry === []) {
            return null;
        }

        $to = Date::now()->startOfMinute()->getTimestamp();
        $from = max($to - $this->windowMinutes() * 60, (int) $cache->get(self::CURSOR, 0));
        $minutes = $from < $to ? range($from, $to - 60, 60) : [];

        $keys = [];

        foreach ($registry as $id => $series) {
            foreach ($minutes as $minute) {
                foreach ($this->suffixes($series['type']) as $suffix) {
                    $keys[] = $this->bucket($id, $minute).$suffix;
                }
            }
        }

        $values = $keys === [] ? [] : $cache->many($keys);

        return [
            'from' => $this->time($from),
            'to' => $this->time($to),
            'series' => array_values(array_map(fn (array $series, string $id): array => [
                'name' => $series['name'],
                'type' => $series['type'],
                'tags' => $series['tags'],
                'points' => $this->points($id, $series['type'], $minutes, $values),
            ], $registry, array_keys($registry))),
        ];
    }

    /** The panel accepted the report: the minutes it carried are not sent again. */
    public function delivered(string $to): void
    {
        try {
            Monitor::cache()->forever(self::CURSOR, Date::parse($to)->getTimestamp());
        } catch (Throwable) {
            // The same minutes go out again with the next report.
        }
    }

    /**
     * @param  Closure(Repository, string): void  $write
     */
    private function record(string $type, string $name, array $tags, Closure $write): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $tags = $this->tags($name, $tags);

            if ($tags === null || ! $this->valid($name)) {
                return;
            }

            $id = substr(sha1($type."\0".$name."\0".json_encode($tags)), 0, 16);

            if (! $this->register($id, ['type' => $type, 'name' => $name, 'tags' => $tags])) {
                return;
            }

            $write(Monitor::cache(), $this->bucket($id, Date::now()->startOfMinute()->getTimestamp()));
        } catch (Throwable $error) {
            $this->warnOnce('store', 'sixtec/monitor: a metric could not be recorded; check the cache store.', ['error' => class_basename($error)]);
        }
    }

    /**
     * Adds the series to the registry the first time it is seen, under a
     * lock when the store has one: two processes adding different series at
     * once must not overwrite each other.
     *
     * @param  array{type: string, name: string, tags: array<string, string>}  $series
     */
    private function register(string $id, array $series): bool
    {
        if (isset($this->registered[$id])) {
            return true;
        }

        $cache = Monitor::cache();

        if (! array_key_exists($id, (array) $cache->get(self::REGISTRY, []))) {
            $add = function () use ($cache, $id, $series): void {
                $registry = (array) $cache->get(self::REGISTRY, []);

                if (! array_key_exists($id, $registry) && count($registry) < $this->maxSeries()) {
                    $registry[$id] = $series;
                    $cache->forever(self::REGISTRY, $registry);
                }
            };

            $cache->getStore() instanceof LockProvider
                ? $cache->getStore()->lock(self::REGISTRY.':lock', 5)->block(3, $add)
                : $add();

            if (! array_key_exists($id, (array) $cache->get(self::REGISTRY, []))) {
                $this->warnOnce('full', 'sixtec/monitor: metric series limit reached; new series are ignored.', ['max_series' => $this->maxSeries()]);

                return false;
            }
        }

        return $this->registered[$id] = true;
    }

    /** Creates the bucket at zero if needed (a database store only increments what exists), then adds. */
    private function add(Repository $cache, string $key, int $amount): void
    {
        $cache->add($key, 0, $this->ttl());
        $cache->increment($key, $amount);
    }

    /**
     * @param  list<int>  $minutes
     * @param  array<string, mixed>  $values
     * @return list<array<string, int|float|string>>
     */
    private function points(string $id, string $type, array $minutes, array $values): array
    {
        $points = [];

        foreach ($minutes as $minute) {
            $bucket = $this->bucket($id, $minute);

            $point = match ($type) {
                'timing' => is_numeric($values["{$bucket}:count"] ?? null)
                    ? ['count' => (int) $values["{$bucket}:count"], 'sum_ms' => (int) ($values["{$bucket}:sum"] ?? 0), 'max_ms' => (int) ($values["{$bucket}:max"] ?? 0)]
                    : null,
                default => is_numeric($values[$bucket] ?? null) ? ['value' => $values[$bucket] + 0] : null,
            };

            if ($point !== null) {
                $points[] = ['minute' => $this->time($minute), ...$point];
            }
        }

        return $points;
    }

    /**
     * The cache keys of a minute, as suffixes of its bucket.
     *
     * @return list<string>
     */
    private function suffixes(string $type): array
    {
        return $type === 'timing' ? [':count', ':sum', ':max'] : [''];
    }

    /**
     * Tags as short strings, sorted so the same set is the same series. Null
     * when they would make an invalid series.
     *
     * @return array<string, string>|null
     */
    private function tags(string $name, array $tags): ?array
    {
        if (count($tags) > self::MAX_TAGS) {
            $this->warnOnce("tags:{$name}", 'sixtec/monitor: a metric has more than '.self::MAX_TAGS.' tags and was ignored.', ['metric' => $name]);

            return null;
        }

        $clean = [];

        foreach ($tags as $key => $value) {
            if (! is_string($key) || ! $this->valid($key) || ! (is_scalar($value) && mb_strlen((string) $value) <= 64)) {
                $this->warnOnce("tags:{$name}", 'sixtec/monitor: a metric has an invalid tag and was ignored (lowercase keys; scalar values up to 64 characters).', ['metric' => $name]);

                return null;
            }

            $clean[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        ksort($clean);

        return $clean;
    }

    private function valid(string $name): bool
    {
        if (preg_match(self::NAME, $name) === 1) {
            return true;
        }

        $this->warnOnce("name:{$name}", 'sixtec/monitor: invalid metric name ignored (lowercase letters, digits, ".", "_" and "-", up to 64).', ['metric' => mb_substr($name, 0, 80)]);

        return false;
    }

    private function warnOnce(string $problem, string $message, array $context = []): void
    {
        if (isset($this->warned[$problem])) {
            return;
        }

        $this->warned[$problem] = true;

        try {
            Log::warning($message, $context);
        } catch (Throwable) {
            // Not even the log: nothing else to do.
        }
    }

    private function enabled(): bool
    {
        return Monitor::active() && (bool) config('sixtec-monitor.metrics.enabled', true);
    }

    private function bucket(string $id, int $minute): string
    {
        return self::PREFIX.$id.':'.$minute;
    }

    private function time(int $timestamp): string
    {
        return Date::createFromTimestamp($timestamp, (string) config('app.timezone', 'UTC'))->toIso8601String();
    }

    private function windowMinutes(): int
    {
        return max(1, (int) config('sixtec-monitor.metrics.window_minutes', 60));
    }

    private function maxSeries(): int
    {
        return max(1, (int) config('sixtec-monitor.metrics.max_series', 100));
    }

    /** Buckets live a little longer than the window: after that, they could never be sent. */
    private function ttl(): int
    {
        return ($this->windowMinutes() + 10) * 60;
    }
}
