<?php

namespace Sixtec\Monitor\Events;

use Closure;
use Throwable;

/**
 * Events waiting to be sent, in files on the local disk (one JSON per line).
 * Not in the cache or the database on purpose: an error must be recorded
 * precisely when Redis or MySQL is down.
 *
 * Each file covers ten seconds. The sender only takes files whose ten seconds
 * are over, so it never reads one still being written.
 */
class Spool
{
    private const SECONDS = 10;

    /** @param list<array<string, mixed>> $events */
    public function append(array $events): bool
    {
        if ($events === [] || ! $this->prepare() || $this->size() >= $this->maxBytes()) {
            return false;
        }

        $lines = '';

        foreach ($events as $event) {
            $json = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $lines .= is_string($json) ? $json."\n" : '';
        }

        $file = $this->path().'/events-'.$this->bucket(time()).'.ndjson';
        $new = ! is_file($file);
        $written = @file_put_contents($file, $lines, FILE_APPEND | LOCK_EX) !== false;

        // The web server and cron may be different users of the same group.
        $written && $new && @chmod($file, 0664);

        return $written;
    }

    /**
     * Files ready to go, oldest first. What is older than a day is dropped.
     *
     * @return list<string>
     */
    public function ready(): array
    {
        $files = [];

        foreach (glob($this->path().'/events-*.ndjson') ?: [] as $file) {
            $bucket = (int) substr(basename($file, '.ndjson'), 7);

            if ($bucket < $this->bucket(time() - 86400)) {
                @unlink($file);
            } elseif ($bucket < $this->bucket(time())) {
                $files[$bucket] = $file;
            }
        }

        ksort($files);

        return array_values($files);
    }

    /** One sender at a time; a second one leaves without waiting. */
    public function exclusively(Closure $callback): void
    {
        if (! is_dir($this->path()) || ($lock = @fopen($this->path().'/lock', 'c')) === false) {
            return;
        }

        @chmod($this->path().'/lock', 0664);

        try {
            flock($lock, LOCK_EX | LOCK_NB) && $callback();
        } finally {
            fclose($lock);
        }
    }

    public function path(): string
    {
        return rtrim((string) (config('sixtec-monitor.events.path') ?: storage_path('framework/sixtec-monitor')), '/');
    }

    private function bucket(int $timestamp): int
    {
        return intdiv($timestamp, self::SECONDS);
    }

    private function prepare(): bool
    {
        if (is_dir($this->path())) {
            return true;
        }

        try {
            $created = @mkdir($this->path(), 0775, true) || is_dir($this->path());
            @chmod($this->path(), 0775);
            @file_put_contents($this->path().'/.gitignore', "*\n");

            return $created;
        } catch (Throwable) {
            return false;
        }
    }

    private function size(): int
    {
        return array_sum(array_map(fn (string $file): int => (int) @filesize($file), glob($this->path().'/events-*.ndjson') ?: []));
    }

    private function maxBytes(): int
    {
        return max(1, (int) config('sixtec-monitor.events.max_spool_mb', 20)) * 1024 * 1024;
    }
}
