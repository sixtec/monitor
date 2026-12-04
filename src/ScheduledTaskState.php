<?php

namespace Sixtec\Monitor;

use Throwable;

/**
 * The last runs of a watched scheduled task, kept in the cache: when it
 * started, when it finished, the last success and the last failure. Written
 * by the task's own before/after callbacks — in background tasks, by
 * `schedule:finish` — and read by the ScheduledTasks probe.
 *
 * Recording never throws: a task must not fail because the cache did.
 */
class ScheduledTaskState
{
    private const PREFIX = 'sixtec-monitor:task:';

    public static function started(string $key): void
    {
        self::merge($key, ['started_at' => now()->getTimestamp()]);
    }

    public static function finished(string $key, int $exitCode): void
    {
        $now = now()->getTimestamp();
        $state = self::get($key);

        self::merge($key, [
            'finished_at' => $now,
            'exit_code' => $exitCode,
            'duration_seconds' => isset($state['started_at']) ? max(0, $now - (int) $state['started_at']) : null,
            $exitCode === 0 ? 'succeeded_at' : 'failed_at' => $now,
        ]);
    }

    /**
     * @return array{started_at?: int, finished_at?: int, succeeded_at?: int, failed_at?: int, exit_code?: int, duration_seconds?: ?int}
     */
    public static function get(string $key): array
    {
        return (array) Monitor::cache()->get(self::PREFIX.$key, []);
    }

    /**
     * When the agent first saw the task: a task deployed a minute ago has
     * not missed its run yet.
     */
    public static function firstSeen(string $key): int
    {
        Monitor::cache()->add(self::PREFIX.$key.':seen', now()->getTimestamp(), now()->addYears(5));

        return (int) Monitor::cache()->get(self::PREFIX.$key.':seen', now()->getTimestamp());
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private static function merge(string $key, array $changes): void
    {
        if (! Monitor::active()) {
            return;
        }

        try {
            Monitor::cache()->forever(self::PREFIX.$key, [...self::get($key), ...$changes]);
        } catch (Throwable) {
            // The probe will report the run as missing — better than a task
            // that fails because of the monitor.
        }
    }
}
