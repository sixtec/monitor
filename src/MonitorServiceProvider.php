<?php

namespace Sixtec\Monitor;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Sixtec\Monitor\Console\InstallAgent;
use Sixtec\Monitor\Console\InstallSkills;
use Sixtec\Monitor\Console\RunAgent;
use Sixtec\Monitor\Console\SendReport;
use Sixtec\Monitor\Events\Listeners;
use Sixtec\Monitor\Events\Recorder;
use Sixtec\Monitor\Events\Spool;
use Sixtec\Monitor\Server\ServerCollector;

/**
 * Registers the package: config, commands, the `Monitor` facade, the
 * `->monitored()` macro for scheduled tasks and two scheduler tasks in the
 * app — the heartbeat checked by the Scheduler probe and, in `scheduler`
 * mode, the report push.
 */
class MonitorServiceProvider extends ServiceProvider
{
    public const HEARTBEAT_KEY = 'sixtec-monitor:scheduler:heartbeat';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sixtec-monitor.php', 'sixtec-monitor');

        $this->app->singleton(ServerCollector::class, fn (): ServerCollector => new ServerCollector);
        $this->app->singleton(Metrics::class);
        $this->app->singleton(Spool::class);
        $this->app->singleton(Recorder::class);
        $this->app->singleton(Monitor::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/sixtec-monitor.php' => config_path('sixtec-monitor.php'),
        ], 'sixtec-monitor-config');

        // $schedule->command('erp:sync')->hourly()->monitored();
        Event::macro('monitored', function (?string $name = null, ?int $graceMinutes = null): Event {
            /** @var Event $this */
            app(Monitor::class)->watch($this, $name, $graceMinutes);

            return $this;
        });

        // Errors, traces and logs: off until SIXTEC_MONITOR_EVENTS=true.
        if (Recorder::enabled()) {
            $this->app->make(Listeners::class)->register($this->app->make('events'));
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([SendReport::class, RunAgent::class, InstallAgent::class, InstallSkills::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (blank(config('sixtec-monitor.key'))) {
                return;
            }

            $schedule->call(fn () => Monitor::cache()->forever(self::HEARTBEAT_KEY, now()->getTimestamp()))
                ->name('sixtec-monitor:heartbeat')
                ->everyMinute();

            if (config('sixtec-monitor.mode') === 'scheduler') {
                $schedule->command('sixtec:monitor:send --scheduled')
                    ->name('sixtec-monitor:send')
                    ->everyMinute()
                    ->withoutOverlapping(5);
            }
        });
    }
}
