<?php

namespace Sixtec\Monitor;

use Composer\InstalledVersions;
use Illuminate\Support\Str;
use Sixtec\Monitor\Contracts\Probe;
use Sixtec\Monitor\Probes\ScheduledTasks;
use Sixtec\Monitor\Probes\Server;
use Sixtec\Monitor\Server\ServerCollector;
use Throwable;

/**
 * Runs the probes and builds the `sixtec.health/1` report — what the monitor
 * panel reads: overall status (the worst component), the component list, the
 * deploy version, the business metrics recorded through the `Monitor` facade
 * and, on a VPS, the server metrics.
 *
 * The components come from the configured probes, then the app's closure
 * checks (`Monitor::check()`) and its watched scheduled tasks
 * (`->monitored()`). `metrics` is optional within the contract: a panel that
 * does not read it ignores it.
 *
 * A probe that throws becomes a critical component with a generic message:
 * the exception text may carry a host, a user or a path, and the report
 * leaves the server.
 */
class Report
{
    public const CONTRACT = 'sixtec.health/1';

    /** Fallback when Composer does not know the installed version (a dev checkout). */
    public const AGENT_VERSION = '1.4.0';

    /**
     * The installed version of this package ("1.3.0" for the tag v1.3.0), so
     * the panel and the User-Agent never drift from the release.
     */
    public static function agentVersion(): string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('sixtec/monitor')) {
                $version = ltrim((string) InstalledVersions::getPrettyVersion('sixtec/monitor'), 'v');

                if (preg_match('/^\d+\.\d+\.\d+/', $version) === 1) {
                    return $version;
                }
            }
        } catch (Throwable) {
            // Fall back below.
        }

        return self::AGENT_VERSION;
    }

    public function __construct(private ServerCollector $collector, private Monitor $monitor) {}

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $this->collector->forget();

        $results = [];

        foreach ([...(array) config('sixtec-monitor.probes'), ...(array) config('sixtec-monitor.extra_probes')] as $class) {
            $results = [...$results, ...$this->run($class)];
        }

        $results = [...$results, ...$this->monitor->runChecks(), ...$this->run(ScheduledTasks::class)];

        $worst = array_reduce(
            $results,
            fn (Status $worst, Result $result): Status => $result->status->severity() > $worst->severity() ? $result->status : $worst,
            Status::Ok,
        );

        $report = [
            'contract' => self::CONTRACT,
            'status' => $worst === Status::Unknown ? Status::Ok->value : $worst->value,
            'system' => (string) config('app.name'),
            'environment' => (string) app()->environment(),
            'checked_at' => now()->toIso8601String(),
            'version' => array_filter([
                'commit' => $this->version(),
                'agent' => self::agentVersion(),
                'laravel' => app()->version(),
                'php' => PHP_VERSION,
                'mode' => (string) config('sixtec-monitor.mode'),
            ]),
            'checks' => array_map(fn (Result $result): array => $result->toArray(), $results),
        ];

        if (($metrics = $this->metrics()) !== null) {
            $report['metrics'] = $metrics;
        }

        if (Server::enabled() && $this->collector->available()) {
            $report['server'] = $this->collector->read((array) config('sixtec-monitor.server.services'));
        }

        return $report;
    }

    /**
     * The panel accepted the report: the metric minutes it carried are not
     * sent again. Call only after a successful push.
     *
     * @param  array<string, mixed>  $report
     */
    public function delivered(array $report): void
    {
        if (is_string($report['metrics']['to'] ?? null)) {
            $this->monitor->metrics()->delivered($report['metrics']['to']);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function metrics(): ?array
    {
        try {
            return $this->monitor->metrics()->collect();
        } catch (Throwable) {
            // Metrics unreadable (cache down): the components still go, and
            // the minutes stay for the next report.
            return null;
        }
    }

    /**
     * @param  class-string<Probe>  $class
     * @return list<Result>
     */
    private function run(string $class): array
    {
        try {
            /** @var Probe $probe */
            $probe = app($class);

            return array_values([...$probe->check()]);
        } catch (Throwable $error) {
            return [Result::critical(Str::snake(class_basename($class)), Str::headline(class_basename($class)), 'Failed: '.class_basename($error).'.')];
        }
    }

    /** Deploy commit: config, REVISION file or the app's .git. */
    public function version(): ?string
    {
        $configured = config('sixtec-monitor.version');

        if (is_string($configured) && $configured !== '') {
            return Str::limit($configured, 40, '');
        }

        $revision = base_path('REVISION');

        if (is_readable($revision)) {
            return Str::limit(trim((string) file_get_contents($revision)), 40, '') ?: null;
        }

        $head = base_path('.git/HEAD');

        if (! is_readable($head)) {
            return null;
        }

        $reference = trim((string) file_get_contents($head));

        if (str_starts_with($reference, 'ref: ')) {
            $file = base_path('.git/'.substr($reference, 5));
            $reference = is_readable($file) ? trim((string) file_get_contents($file)) : '';
        }

        return $reference !== '' ? substr($reference, 0, 12) : null;
    }
}
