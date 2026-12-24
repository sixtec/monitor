<?php

use Sixtec\Monitor\Probes\Cache;
use Sixtec\Monitor\Probes\Database;
use Sixtec\Monitor\Probes\Horizon;
use Sixtec\Monitor\Probes\Queues;
use Sixtec\Monitor\Probes\Scheduler;
use Sixtec\Monitor\Probes\Server;
use Sixtec\Monitor\Probes\Storage;

return [

    /*
    |--------------------------------------------------------------------------
    | Monitor panel
    |--------------------------------------------------------------------------
    |
    | Where the report goes, and the environment's push key (smk_…), shown in
    | the panel when the environment is created or a new key is generated
    | (the environment › Configurações › "Gerar nova chave"). Without a key,
    | the agent sends nothing.
    |
    | Keys starting with sxs_ belong to the legacy panel at sixtec.com.br
    | (Operação › Monitores › the system › "Como o agente envia").
    |
    */

    'url' => env('SIXTEC_MONITOR_URL', 'https://sixtec.com.br/monitor/health'),

    'key' => env('SIXTEC_MONITOR_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Sixtec Monitor account
    |--------------------------------------------------------------------------
    |
    | Where `sixtec:monitor:install` creates the account or logs in ("Create
    | account", "Log in with my account"). The install then writes
    | SIXTEC_MONITOR_URL pointing to this panel. Keys from this panel start
    | with smk_; sxs_ keys belong to the legacy panel at sixtec.com.br.
    |
    */

    'panel' => env('SIXTEC_MONITOR_PANEL', 'https://monitor.sixtec.com.br'),

    /*
    |--------------------------------------------------------------------------
    | Mode
    |--------------------------------------------------------------------------
    |
    | `service`: a systemd service (`php artisan sixtec:monitor:agent`) keeps
    | running and sends every `interval`. This is the mode for VPS.
    |
    | `scheduler`: the app's own Laravel scheduler (`schedule:run`, via cron)
    | sends. This is the mode for shared hosting, where there is no systemd —
    | the interval becomes the cron's.
    |
    | `sixtec:monitor:install` detects the mode and writes it to .env.
    |
    */

    'mode' => env('SIXTEC_MONITOR_MODE', 'scheduler'),

    'interval' => (int) env('SIXTEC_MONITOR_INTERVAL', 60),

    /*
    | The service renews itself after this many seconds (systemd starts it
    | again), like `queue:work --max-time`: a PHP process running for months
    | piles up memory.
    */
    'max_time' => (int) env('SIXTEC_MONITOR_MAX_TIME', 3600),

    /*
    | Deploy version (commit) sent with the report. When empty, the agent
    | tries the REVISION file at the app root, then .git.
    */
    'version' => env('SIXTEC_MONITOR_VERSION'),

    /*
    | Cache store for the package's own state: business metrics, scheduled
    | task runs and the scheduler heartbeat. Null = the app's default store.
    | It must be shared by every process (Redis, database, Memcached, file);
    | the `array` store forgets everything when the process ends.
    */
    'store' => env('SIXTEC_MONITOR_CACHE_STORE'),

    /*
    |--------------------------------------------------------------------------
    | Business metrics
    |--------------------------------------------------------------------------
    |
    | Monitor::increment(), gauge(), timing() and measure(), recorded one
    | bucket per minute and sent with the report. `max_series` caps the
    | name + tags combinations (a user id as a tag would explode it); new
    | series past the cap are ignored. `window_minutes` is how far back a
    | report goes when pushes were failing.
    |
    */

    'metrics' => [
        'enabled' => env('SIXTEC_MONITOR_METRICS', true),
        'max_series' => 100,
        'window_minutes' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduled tasks
    |--------------------------------------------------------------------------
    |
    | Tasks marked ->monitored() become components: critical when their last
    | due run did not start, or failed. `grace_minutes` is how late a run may
    | start before it counts as missed — never less than the scheduler's own
    | interval plus one minute. Per task: ->monitored(graceMinutes: 30).
    |
    */

    'tasks' => [
        'grace_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Probes
    |--------------------------------------------------------------------------
    |
    | The built-in probes and the app's own (`extra_probes`, classes that
    | implement Sixtec\Monitor\Contracts\Probe). Remove what does not apply.
    |
    */

    'probes' => [
        Database::class,
        Cache::class,
        Queues::class,
        Horizon::class,
        Scheduler::class,
        Storage::class,
        Server::class,
    ],

    'extra_probes' => [],

    'database' => [
        'warning_ms' => 200,
        'critical_ms' => 1000,
    ],

    'queues' => [
        // Queue connection (default: queue.default) and the watched queues.
        'connection' => env('SIXTEC_MONITOR_QUEUE_CONNECTION'),
        'names' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIXTEC_MONITOR_QUEUES', 'default'))))),
        'pending' => ['warning' => 500, 'critical' => 2000],
        // Age of the oldest waiting job, in seconds (database and Redis queues).
        'wait_seconds' => ['warning' => 300, 'critical' => 900],
        // Failed jobs in the last hour.
        'failed_per_hour' => ['warning' => 1, 'critical' => 10],
    ],

    'scheduler' => [
        // How often cron runs schedule:run. Usually 15 on shared hosting.
        'expected_minutes' => (int) env('SIXTEC_MONITOR_SCHEDULER_MINUTES', 1),
    ],

    'storage' => [
        // Disk under test (writes, reads and deletes a small file). Default:
        // filesystems.default. The test runs at most every `every_minutes`:
        // on S3/Spaces each test is three billed requests.
        'disk' => env('SIXTEC_MONITOR_DISK'),
        'every_minutes' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Server
    |--------------------------------------------------------------------------
    |
    | CPU, memory, disk, load and the systemd services, read from /proc. Null
    | = automatic: enabled in `service` mode (VPS). On shared hosting /proc
    | shows the whole machine, shared by every customer, and the numbers
    | mislead — so it stays off.
    |
    */

    'server' => [
        'enabled' => env('SIXTEC_MONITOR_SERVER'),
        'cpu' => ['warning' => 90, 'critical' => null],
        'memory' => ['warning' => 85, 'critical' => 95],
        'disk' => ['warning' => 85, 'critical' => 95],
        // Watched systemd services; the ones not installed are ignored.
        // Stopped or failed = critical.
        'services' => [
            'nginx', 'apache2', 'caddy',
            'php8.2-fpm', 'php8.3-fpm', 'php8.4-fpm', 'php-fpm',
            'mysql', 'mariadb', 'postgresql', 'redis-server', 'redis',
            'supervisor', 'docker',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Errors, traces and logs
    |--------------------------------------------------------------------------
    |
    | Off by default: they leave the server with more detail than the health
    | report. Personal data and secrets are masked here, before being written
    | (request bodies, headers, cookies, IPs, query strings and SQL values
    | never go). Requires a key of the current panel (smk_).
    |
    | Events wait in `path` (default: storage/framework/sixtec-monitor) and go
    | with the next push. The web server and the agent must both be able to
    | write there. Above `max_spool_mb`, new events are dropped.
    |
    */

    'events' => [
        'enabled' => env('SIXTEC_MONITOR_EVENTS', false),
        // Default: the panel URL with /events in place of /health.
        'url' => env('SIXTEC_MONITOR_EVENTS_URL'),
        'path' => env('SIXTEC_MONITOR_EVENTS_PATH'),
        'max_spool_mb' => (int) env('SIXTEC_MONITOR_EVENTS_MAX_MB', 20),
    ],

    'errors' => [
        'enabled' => env('SIXTEC_MONITOR_ERRORS', true),
        // Lines of the app's code around each frame (0 = none).
        'source_lines' => (int) env('SIXTEC_MONITOR_SOURCE_LINES', 5),
    ],

    'traces' => [
        'enabled' => env('SIXTEC_MONITOR_TRACES', true),
        // Share of requests, jobs and commands kept. Failed ones and those
        // slower than `slow_ms` are always kept.
        'sample_rate' => (float) env('SIXTEC_MONITOR_TRACES_RATE', 0.1),
        'slow_ms' => (int) env('SIXTEC_MONITOR_TRACES_SLOW_MS', 2000),
        'max_spans' => 200,
        // Route patterns and commands left out.
        'ignore' => ['up'],
    ],

    'logs' => [
        'enabled' => env('SIXTEC_MONITOR_LOGS', true),
        'level' => env('SIXTEC_MONITOR_LOG_LEVEL', 'warning'),
    ],

];
