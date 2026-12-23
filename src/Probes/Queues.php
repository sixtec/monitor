<?php

namespace Sixtec\Monitor\Probes;

use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\Connections\PhpRedisClusterConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Sixtec\Monitor\Contracts\Probe;
use Sixtec\Monitor\Monitor;
use Sixtec\Monitor\Result;
use Throwable;

/**
 * Queues: pending jobs per queue, how long the oldest one has been waiting
 * (database and Redis queues) and the jobs that failed in the last hour. A
 * queue with an old job sitting still is the classic sign of a dead worker.
 */
class Queues implements Probe
{
    public function check(): iterable
    {
        $connection = (string) (config('sixtec-monitor.queues.connection') ?: config('queue.default'));
        $driver = (string) config("queue.connections.{$connection}.driver");

        if (in_array($driver, ['sync', 'null', ''], true)) {
            yield Result::skipped('queues', 'Queues', "The {$connection} connection does not queue ({$driver}).");

            return;
        }

        $config = config('sixtec-monitor.queues');
        $pending = [];
        $wait = null;

        // "default, emails" (with a space) still means the "emails" queue, even
        // with a config file published before names were trimmed.
        foreach (array_filter(array_map(fn ($name) => trim((string) $name), (array) $config['names'])) as $queue) {
            $pending[$queue] = Queue::connection($connection)->size($queue);
        }

        if ($driver === 'database') {
            $oldest = DB::connection(config("queue.connections.{$connection}.connection"))
                ->table((string) config("queue.connections.{$connection}.table", 'jobs'))
                ->whereIn('queue', array_keys($pending))
                ->whereNull('reserved_at')
                ->min('available_at');
            $wait = $oldest ? max(0, now()->getTimestamp() - (int) $oldest) : 0;
        }

        if ($driver === 'redis') {
            $wait = $this->redisWait($connection, array_keys($pending));
        }

        $total = array_sum($pending);
        $status = Result::byThreshold($total, $config['pending']['warning'], $config['pending']['critical']);

        if ($wait !== null) {
            $byWait = Result::byThreshold($wait, $config['wait_seconds']['warning'], $config['wait_seconds']['critical']);
            $status = $byWait->severity() > $status->severity() ? $byWait : $status;
        }

        $parts = array_map(fn (string $queue, int $count): string => "{$queue}: {$count}", array_keys($pending), $pending);
        $message = implode(', ', $parts).($wait ? ' · waiting '.$this->duration($wait) : '');

        yield new Result('queues', 'Queues', $status, $message, null, ['pending' => $total, 'wait_seconds' => $wait]);

        yield from $this->failures();
    }

    /**
     * Longest wait among the queues of a Redis connection, in seconds. Null
     * when it cannot be measured (Redis Cluster, a custom queue class).
     *
     * @param  list<string>  $queues
     */
    private function redisWait(string $connection, array $queues): ?int
    {
        $queue = Queue::connection($connection);

        if (! $queue instanceof RedisQueue) {
            return null;
        }

        $redis = $queue->getConnection();

        if ($redis instanceof PhpRedisClusterConnection || $redis instanceof PredisClusterConnection) {
            return null;
        }

        $now = now()->getTimestamp();
        $wait = 0;

        foreach ($queues as $name) {
            $key = $queue->getQueue($name);

            // Delayed jobs and retries only join the queue when a worker looks
            // for work: with none running they stay here, past their time.
            $due = array_values((array) $redis->zrangebyscore($key.':delayed', '-inf', $now, ['withscores' => true, 'limit' => ['offset' => 0, 'count' => 1]]));

            if ($due !== []) {
                $wait = max($wait, $now - (int) $due[0]);
            }

            $head = $redis->lindex($key, 0);

            if (is_string($head) && $head !== '') {
                $wait = max($wait, $now - $this->waitingSince($head, 'sixtec-monitor:queue-head:'.sha1($connection.'|'.$name), $now));
            }
        }

        return max(0, $wait);
    }

    /**
     * Since when the next job of a Redis queue has been waiting. Laravel
     * stores when a job was created, which is when the wait began only for a
     * job pushed without delay and never attempted. For the others (and for
     * Laravel versions without that field) it counts from the first report
     * that found the job there: later than the truth, never a false alarm.
     */
    private function waitingSince(string $payload, string $cacheKey, int $now): int
    {
        $job = json_decode($payload, true);

        if (is_array($job) && is_numeric($job['createdAt'] ?? null) && array_key_exists('delay', $job) && $job['delay'] === null && (int) ($job['attempts'] ?? 0) === 0) {
            return (int) $job['createdAt'];
        }

        // Only a hash is kept: the payload may carry personal data.
        $id = sha1($payload);

        try {
            $known = Monitor::cache()->get($cacheKey);

            if (is_array($known) && ($known['id'] ?? null) === $id) {
                return (int) $known['since'];
            }

            Monitor::cache()->put($cacheKey, ['id' => $id, 'since' => $now], now()->addDay());
        } catch (Throwable) {
            // Cache down: the Cache probe reports it.
        }

        return $now;
    }

    /**
     * @return iterable<Result>
     */
    private function failures(): iterable
    {
        $table = (string) config('queue.failed.table', 'failed_jobs');
        $connection = config('queue.failed.database');

        if (! in_array(config('queue.failed.driver'), ['database', 'database-uuids'], true) || ! Schema::connection($connection)->hasTable($table)) {
            return;
        }

        $failed = DB::connection($connection)->table($table)->where('failed_at', '>=', now()->subHour())->count();
        $thresholds = config('sixtec-monitor.queues.failed_per_hour');

        yield new Result(
            'failed_jobs',
            'Failed jobs (1h)',
            Result::byThreshold($failed, $thresholds['warning'], $thresholds['critical']),
            match ($failed) {
                0 => 'No failures in the last hour',
                1 => '1 job failed in the last hour',
                default => "{$failed} jobs failed in the last hour",
            },
            null,
            ['failed' => $failed],
        );
    }

    private function duration(int $seconds): string
    {
        return $seconds < 120 ? "{$seconds}s" : (int) round($seconds / 60).' min';
    }
}
