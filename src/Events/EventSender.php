<?php

namespace Sixtec\Monitor\Events;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Sixtec\Monitor\Report;
use Throwable;

/**
 * Sends the spooled events to the panel (contract `sixtec.events/1`), in
 * batches. A file is deleted only when the panel took all of it; the batch id
 * comes from its content, so the panel recognises a resend.
 */
class EventSender
{
    public const CONTRACT = 'sixtec.events/1';

    private const MAX_EVENTS = 200;

    private const MAX_BYTES = 400 * 1024;

    /** Per run: the rest goes in the next one. */
    private const MAX_BATCHES = 10;

    public function __construct(private Spool $spool) {}

    /** Number of events delivered. */
    public function send(): int
    {
        $sent = 0;

        if (! Recorder::enabled()) {
            return $sent;
        }

        try {
            $this->spool->exclusively(function () use (&$sent): void {
                $batches = 0;

                foreach ($this->spool->ready() as $file) {
                    foreach ($this->batches($file) as $lines) {
                        if ($batches++ >= self::MAX_BATCHES || ! $this->push($lines)) {
                            return;
                        }

                        $sent += count($lines);
                    }

                    @unlink($file);
                }
            });
        } catch (Throwable $error) {
            Log::warning('sixtec/monitor: events could not be sent.', ['error' => $error::class]);
        }

        return $sent;
    }

    public static function url(): string
    {
        return (string) (config('sixtec-monitor.events.url') ?: preg_replace('#/health/?$#', '/events', (string) config('sixtec-monitor.url')));
    }

    /** @return iterable<list<string>> */
    private function batches(string $file): iterable
    {
        $batch = [];
        $bytes = 0;

        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            // A line cut short by a full disk, or too large to ever be accepted.
            if (strlen($line) > self::MAX_BYTES || json_decode($line) === null) {
                continue;
            }

            if ($batch !== [] && (count($batch) >= self::MAX_EVENTS || $bytes + strlen($line) > self::MAX_BYTES)) {
                yield $batch;
                $batch = [];
                $bytes = 0;
            }

            $batch[] = $line;
            $bytes += strlen($line);
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param  list<string>  $lines
     * @return bool whether the batch is done with (accepted, or refused for good)
     */
    private function push(array $lines): bool
    {
        $events = implode(',', $lines);
        $body = '{"contract":"'.self::CONTRACT.'","batch":"'.sha1($events).'","events":['.$events.']}';

        try {
            $response = Http::withToken((string) config('sixtec-monitor.key'))
                ->acceptJson()
                ->withUserAgent('sixtec-monitor/'.Report::agentVersion())
                ->connectTimeout(5)
                ->timeout(15)
                ->withBody($body, 'application/json')
                ->post(self::url());
        } catch (Throwable) {
            return false;
        }

        if ($response->successful()) {
            return true;
        }

        Log::warning('sixtec/monitor: events rejected.', ['status' => $response->status(), 'reason' => mb_substr((string) $response->json('error'), 0, 200)]);

        // Too large, malformed or not in the plan: sending again would not help.
        return in_array($response->status(), [403, 413, 422], true);
    }
}
