<?php

namespace Sixtec\Monitor\Events;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Psr\Log\LogLevel;
use Sixtec\Monitor\Report;
use Throwable;
use WeakMap;

/**
 * Collects, in memory, the errors, log lines and spans of the request, job or
 * command in progress, and hands them to the spool when it ends (after the
 * response was sent). Nothing here throws or calls the network.
 */
class Recorder
{
    private const MAX_ERRORS = 10;

    private const MAX_LOGS = 50;

    private const LEVELS = [LogLevel::DEBUG, LogLevel::INFO, LogLevel::NOTICE, LogLevel::WARNING, LogLevel::ERROR, LogLevel::CRITICAL, LogLevel::ALERT, LogLevel::EMERGENCY];

    /** @var array{id: string, type: string, name: string, start: float, spans: list<array<string, mixed>>, totals: array<string, array{count: int, ms: float}>, failed: bool}|null */
    private ?array $trace = null;

    /** @var array{id: string, type: string, name: string}|null the one that just ended: a failed job is reported after it */
    private ?array $last = null;

    /** @var list<array<string, mixed>> */
    private array $events = [];

    private int $errors = 0;

    private int $logs = 0;

    private bool $busy = false;

    /** @var WeakMap<Throwable, true> */
    private WeakMap $seen;

    private ?Closure $context = null;

    private ?Closure $filter = null;

    private ?string $version = null;

    public function __construct(private Spool $spool)
    {
        $this->seen = new WeakMap;
    }

    /** @param Closure(): array<string, mixed> $callback */
    public function contextUsing(Closure $callback): void
    {
        $this->context = $callback;
    }

    /** @param Closure(array<string, mixed>): (array<string, mixed>|null) $callback */
    public function filterUsing(Closure $callback): void
    {
        $this->filter = $callback;
    }

    /** Events exist only in the current panel; keys of the legacy one (sxs_) have nowhere to send them. */
    public static function enabled(?string $kind = null): bool
    {
        $key = (string) config('sixtec-monitor.key');

        return $key !== '' && ! str_starts_with($key, 'sxs_')
            && (bool) config('sixtec-monitor.events.enabled', false)
            && ($kind === null || (bool) config("sixtec-monitor.{$kind}.enabled", true));
    }

    public function tracing(): bool
    {
        return $this->trace !== null;
    }

    public function begin(string $type, string $name, ?float $start = null): void
    {
        $this->guard(function () use ($type, $name, $start): void {
            $this->last = null;
            $this->errors = $this->logs = 0;
            $this->trace = [
                'id' => bin2hex(random_bytes(16)),
                'type' => $type,
                'name' => mb_substr($name, 0, 250),
                'start' => $start ?? microtime(true),
                'spans' => [],
                'totals' => [],
                'failed' => false,
            ];
        });
    }

    public function span(string $kind, string $label, float $milliseconds, bool $failed = false): void
    {
        if ($this->trace === null || $this->busy) {
            return;
        }

        $this->guard(function () use ($kind, $label, $milliseconds, $failed): void {
            $total = $this->trace['totals'][$kind] ?? ['count' => 0, 'ms' => 0.0];
            $this->trace['totals'][$kind] = ['count' => $total['count'] + 1, 'ms' => $total['ms'] + $milliseconds];

            if (count($this->trace['spans']) < (int) config('sixtec-monitor.traces.max_spans', 200)) {
                $this->trace['spans'][] = [
                    'kind' => $kind,
                    'label' => mb_substr($label, 0, 1000),
                    'start_ms' => round(max(0, (microtime(true) - $this->trace['start']) * 1000 - $milliseconds), 1),
                    'duration_ms' => round($milliseconds, 1),
                ] + ($failed ? ['failed' => true] : []);
            }
        });
    }

    /** Ends the trace; it is kept when sampled, slow or failed. */
    public function finish(?int $status = null, bool $failed = false): void
    {
        $this->guard(function () use ($status, $failed): void {
            if ($this->trace === null) {
                return;
            }

            $trace = $this->trace;
            $duration = (microtime(true) - $trace['start']) * 1000;
            $failed = $failed || $trace['failed'] || ($status !== null && $status >= 500);
            $rate = (float) config('sixtec-monitor.traces.sample_rate', 0.1);

            $reason = match (true) {
                $failed => 'error',
                $duration >= (int) config('sixtec-monitor.traces.slow_ms', 2000) => 'slow',
                $rate > 0 && random_int(1, 1_000_000) <= $rate * 1_000_000 => 'sample',
                default => null,
            };

            if ($reason !== null && self::enabled('traces')) {
                $this->push('trace', [
                    'started_at' => $this->time($trace['start']),
                    'duration_ms' => (int) round($duration),
                    'status' => $status,
                    'failed' => $failed,
                    'reason' => $reason,
                    'totals' => array_map(fn (array $total): array => ['count' => $total['count'], 'ms' => (int) round($total['ms'])], $trace['totals']),
                    'spans' => $trace['spans'],
                ]);
            }

            $this->last = ['id' => $trace['id'], 'type' => $trace['type'], 'name' => $trace['name']];
            $this->trace = null;
        });
    }

    public function error(Throwable $error): void
    {
        if (! self::enabled('errors') || isset($this->seen[$error])) {
            return;
        }

        $this->guard(function () use ($error): void {
            $this->seen[$error] = true;

            if ($this->trace !== null) {
                $this->trace['failed'] = true;
            }

            if ($this->trace !== null && ++$this->errors > self::MAX_ERRORS) {
                return;
            }

            $this->push('error', ExceptionData::from($error));
        });
        $this->flushWhenIdle();
    }

    /** @param array<array-key, mixed> $context */
    public function log(string $level, string $message, array $context): void
    {
        $exception = $context['exception'] ?? null;

        // The line Laravel writes for a reported exception: already recorded as an error.
        if ($this->busy || ! self::enabled('logs') || str_starts_with($message, 'sixtec/monitor:')
            || ($exception instanceof Throwable && isset($this->seen[$exception])) || $this->rank($level) < $this->rank((string) config('sixtec-monitor.logs.level', 'warning'))) {
            return;
        }

        $this->guard(function () use ($level, $message, $context): void {
            if ($this->trace !== null && ++$this->logs > self::MAX_LOGS) {
                return;
            }

            $this->push('log', [
                'level' => $level,
                'message' => mb_substr(Masker::text($message), 0, 1000),
                'context' => Masker::context($context),
            ]);
        });
        $this->flushWhenIdle();
    }

    /** Writes what was collected to the spool. */
    public function flush(): void
    {
        $this->guard(function (): void {
            $events = $this->events;
            $this->events = [];
            $this->spool->append($events);
        });
    }

    /** Forgets the request or job that ended, for processes that serve many. */
    public function reset(): void
    {
        $this->flush();
        $this->trace = $this->last = null;
    }

    /** Outside a request or job nothing else will flush. */
    private function flushWhenIdle(): void
    {
        $this->trace === null && $this->flush();
    }

    /** @param array<string, mixed> $data */
    private function push(string $kind, array $data): void
    {
        $origin = $this->trace ?? $this->last;

        $event = [
            'kind' => $kind,
            'id' => bin2hex(random_bytes(16)),
            'at' => $this->time(microtime(true)),
            'version' => $this->version ??= (string) app(Report::class)->version(),
            'trace_id' => $origin['id'] ?? null,
            'source' => $origin['type'] ?? (app()->runningInConsole() ? 'command' : 'http'),
            // Before the route is known (a middleware that failed), the masked path.
            'name' => $origin['name'] ?? (app()->runningInConsole() ? null : self::requestName(request())),
            ...$this->context(),
            ...$data,
        ];

        if ($this->filter !== null) {
            $event = ($this->filter)($event);
        }

        if (is_array($event)) {
            $this->events[] = $event;
        }
    }

    /**
     * What the app says about who was using it: `tenant` (the customer
     * company), `user` (an id) and `tags`. Everything else is ignored.
     *
     * @return array{tenant: ?string, user: ?string, tags: array<string, string>}
     */
    private function context(): array
    {
        try {
            $given = $this->context === null ? [] : (array) ($this->context)();
        } catch (Throwable) {
            $given = [];
        }

        $short = fn (mixed $value): ?string => is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 100) : null;
        $tags = [];

        foreach (array_slice((array) ($given['tags'] ?? []), 0, 10, true) as $key => $value) {
            if (is_string($key) && ($value = $short($value)) !== null) {
                $tags[mb_substr($key, 0, 40)] = $value;
            }
        }

        return ['tenant' => $short($given['tenant'] ?? null), 'user' => $short($given['user'] ?? null), 'tags' => $tags];
    }

    /** Never throws, and what happens inside (a query of the context callback) is not recorded. */
    private function guard(Closure $callback): void
    {
        if ($this->busy) {
            return;
        }

        $this->busy = true;

        try {
            $callback();
        } catch (Throwable) {
            // Losing an event is better than breaking the app.
        } finally {
            $this->busy = false;
        }
    }

    private function rank(string $level): int
    {
        $rank = array_search(strtolower($level), self::LEVELS, true);

        return $rank === false ? 3 : $rank;
    }

    private function time(float $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) $timestamp).sprintf('.%03dZ', (int) (($timestamp - floor($timestamp)) * 1000));
    }

    /** Route pattern (never the real address, which may carry a token), or the masked path. */
    public static function requestName(Request $request): string
    {
        $route = $request->route();
        $path = is_object($route) && method_exists($route, 'uri') ? '/'.ltrim($route->uri(), '/') : Masker::path('/'.ltrim($request->path(), '/'));

        return $request->method().' '.$path;
    }

    public static function ignores(string $name): bool
    {
        return Str::is((array) config('sixtec-monitor.traces.ignore', []), ltrim((string) preg_replace('/^[A-Z]+ /', '', $name), '/'));
    }
}
