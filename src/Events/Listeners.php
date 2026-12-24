<?php

namespace Sixtec\Monitor\Events;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Str;
use Throwable;

/** Connects the recorder to what Laravel already announces: no change in the app's code. */
class Listeners
{
    /** Commands that run forever or only start others; their jobs and tasks have their own traces. */
    private const IGNORED_COMMANDS = ['queue:*', 'schedule:*', 'horizon*', 'octane:*', 'reverb:*', 'pulse:*', 'sixtec:*', 'package:*', 'config:*', 'route:*', 'view:*', 'event:*', 'optimize*', 'serve', 'tinker', 'test', 'list', 'help', 'about'];

    /** @var array<int, float> */
    private array $nested = [];

    private bool $first = true;

    /** The command being traced: another one it calls does not end it. */
    private ?string $command = null;

    public function __construct(private Application $app, private Recorder $recorder) {}

    public function register(Dispatcher $events): void
    {
        $this->errors();

        $events->listen(MessageLogged::class, function (MessageLogged $event): void {
            // PHP deprecation notices, which Laravel announces even with their
            // channel off: a few per request, they would bury every other log.
            if ($event->level === 'warning' && $event->context === [] && preg_match('/ in \S.* on line \d+$/', (string) $event->message) === 1) {
                return;
            }

            $this->recorder->log($event->level, (string) $event->message, $event->context);
        });

        $this->requests($events);
        $this->jobs($events);
        $this->commands($events);
        $this->spans($events);
    }

    private function errors(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        // Same path as the app's log: what is in `dontReport` is not an error here either.
        if (method_exists($handler, 'reportable')) {
            $handler->reportable(function (Throwable $error): void {
                $this->recorder->error($error);
            });
        }
    }

    private function requests(Dispatcher $events): void
    {
        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            // A sub-request inside another one belongs to it.
            if (! $this->recorder->tracing()) {
                $start = $this->first && ! $this->app->runningInConsole() ? (float) $event->request->server('REQUEST_TIME_FLOAT') : 0.0;
                $this->first = false;
                $this->recorder->begin('http', Recorder::requestName($event->request), $start > 0 ? $start : null);
            }
        });

        $events->listen(RequestHandled::class, function (RequestHandled $event): void {
            Recorder::ignores(Recorder::requestName($event->request)) && $event->response->getStatusCode() < 500
                ? $this->recorder->reset()
                : $this->recorder->finish($event->response->getStatusCode());
        });

        // After the response reached the browser.
        $this->app->terminating(fn () => $this->recorder->flush());

        // Fatal errors and exit() skip the line above.
        register_shutdown_function(fn () => $this->recorder->flush());
    }

    private function jobs(Dispatcher $events): void
    {
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($this->recorder->tracing()) {
                $this->nested[] = microtime(true);

                return;
            }

            $this->recorder->begin('job', $event->job->resolveName());
        });

        $end = function (JobProcessed|JobExceptionOccurred $event): void {
            $failed = $event instanceof JobExceptionOccurred;

            if ($this->nested !== []) {
                $this->recorder->span('job', $event->job->resolveName(), (microtime(true) - array_pop($this->nested)) * 1000, $failed);

                return;
            }

            $this->recorder->finish(null, $failed);
            $this->recorder->flush();
        };

        $events->listen(JobProcessed::class, $end);
        $events->listen(JobExceptionOccurred::class, $end);
    }

    private function commands(Dispatcher $events): void
    {
        $events->listen(CommandStarting::class, function (CommandStarting $event): void {
            if (filled($event->command) && ! $this->recorder->tracing() && ! Str::is(self::IGNORED_COMMANDS, $event->command) && ! Recorder::ignores($event->command)) {
                $this->command = $event->command;
                $this->recorder->begin('command', $event->command);
            }
        });

        $events->listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($this->command !== null && $this->command === $event->command) {
                $this->command = null;
                $this->recorder->finish(null, $event->exitCode !== 0);
                $this->recorder->flush();
            }
        });
    }

    private function spans(Dispatcher $events): void
    {
        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $this->recorder->tracing() && $this->recorder->span('db', Masker::sql($event->sql), (float) $event->time);
        });

        $events->listen(ResponseReceived::class, function (ResponseReceived $event): void {
            $seconds = $event->response->transferStats?->getTransferTime() ?? 0;
            $this->recorder->span('http', $this->target($event->request).' → '.$event->response->status(), $seconds * 1000, $event->response->failed());
        });

        $events->listen(ConnectionFailed::class, function (ConnectionFailed $event): void {
            $this->recorder->span('http', $this->target($event->request).' → no answer', 0, true);
        });
    }

    /** Method, host and path of an outgoing call: the query string carries API keys. */
    private function target(ClientRequest $request): string
    {
        $url = parse_url($request->url());

        return $request->method().' '.($url['host'] ?? '?').Masker::path($url['path'] ?? '/');
    }
}
