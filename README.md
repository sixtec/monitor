# Sixtec Monitor

The monitoring agent for the Laravel apps Sixtec runs. Like the Sentry SDK, it
lives inside the app; unlike it, it also installs a **Linux service** that keeps
reporting the health of the **application** and the **server** to the Sixtec
monitor panel.

- **Application:** database, cache, queues and failed jobs, Horizon, scheduler,
  storage — plus the app's own probes (payment gateway, third-party APIs…).
- **Server** (VPS): CPU, memory, swap, disk, load and the systemd services
  (nginx, php-fpm, MySQL, Redis, supervisor…), read from `/proc`.

The panel shows each component, alerts the team on critical, and marks the
system as **"no signal"** when reports stop arriving — silence is a signal too.

Laravel 11, 12 and 13 · PHP 8.2+.

## Install

```bash
composer require sixtec/monitor
php artisan sixtec:monitor:install
```

`install` gets a **push key**, sends a test report and turns on continuous
reporting. Without `--key`, it asks:

| Option | For | What happens |
| --- | --- | --- |
| **Create account** | first install | Name, work e-mail, company and the panel address (`acme.monitor.sixtec.com.br`), then a 6-digit code sent by e-mail. You leave with the organization, this application (`APP_NAME`), this environment (`APP_ENV`) and the key ready, plus a link to set your password. |
| **Log in with my account** | a new app or environment of an existing organization | The terminal shows a code; an owner or admin approves it at `monitor.sixtec.com.br/ativar`, choosing the organization and the application. |
| **I already have a push key** | keys generated in the panel | Paste it (`smk_…`). |

Either way `install` writes `SIXTEC_MONITOR_KEY` and `SIXTEC_MONITOR_URL` to
`.env`. Accounts are only created in an interactive terminal: in a pipeline,
pass `--key`.

Then:

| Where | What `install` does | Interval |
| --- | --- | --- |
| **VPS with systemd** | Generates the `sixtec-monitor-<app>` service. As root it installs and starts it; otherwise it writes the unit to `storage/app/sixtec-monitor/` and prints the three `sudo` commands. | every minute |
| **Shared hosting** (no systemd) | Uses the app's own scheduler, which cron already runs. Nothing to install on the system. | the cron's |

```bash
# non-interactive (CI, deploy scripts)
php artisan sixtec:monitor:install --key=smk_... --mode=service
php artisan sixtec:monitor:install --key=smk_... --mode=scheduler --cron-minutes=15
```

Keys starting with `sxs_` belong to the legacy panel at sixtec.com.br and keep
working as before (there, set the agent interval in the monitor to match: 1
minute for the service, the cron interval on shared hosting).

### The service

```bash
systemctl status sixtec-monitor-lawify
journalctl -u sixtec-monitor-lawify -f
```

It runs `php artisan sixtec:monitor:agent` as the owner of the app directory,
sends every `SIXTEC_MONITOR_INTERVAL` seconds and exits after
`SIXTEC_MONITOR_MAX_TIME` (1 hour) — systemd (`Restart=always`) starts it
again with clean memory and fresh config, like `queue:work --max-time`. A
`SIGTERM` (deploy, `systemctl stop`) finishes the push in progress first.

After a deploy that changes `.env` or the package version, restart it:
`sudo systemctl restart sixtec-monitor-<app>`.

## Commands

| Command | |
| --- | --- |
| `sixtec:monitor:install` | Creates the account or logs in (or takes `--key`), writes key, URL and mode to `.env`, sends a test report, installs the service or explains the scheduler setup. |
| `sixtec:monitor:send` | One push. `--show` prints the report without sending. |
| `sixtec:monitor:agent` | The service loop (what systemd runs). |

## Configuration

Everything has a sensible default; the `.env` usually only needs the key.

| Variable | Default | |
| --- | --- | --- |
| `SIXTEC_MONITOR_KEY` | — | Push key from the panel. Without it, nothing is sent. |
| `SIXTEC_MONITOR_URL` | `https://sixtec.com.br/monitor/health` | Where reports go. `install` writes the Sixtec Monitor panel's (`…/api/v1/health`) for `smk_` keys. |
| `SIXTEC_MONITOR_PANEL` | `https://monitor.sixtec.com.br` | Panel where `install` creates the account or logs in. |
| `SIXTEC_MONITOR_MODE` | `scheduler` | `service` or `scheduler` (written by `install`). |
| `SIXTEC_MONITOR_INTERVAL` | `60` | Seconds between pushes (service). |
| `SIXTEC_MONITOR_MAX_TIME` | `3600` | Seconds before the service renews itself. |
| `SIXTEC_MONITOR_VERSION` | — | Deploy commit. Falls back to `REVISION`, then `.git`. |
| `SIXTEC_MONITOR_QUEUES` | `default` | Comma-separated queues to watch. |
| `SIXTEC_MONITOR_QUEUE_CONNECTION` | `queue.default` | Queue connection. |
| `SIXTEC_MONITOR_SCHEDULER_MINUTES` | `1` | How often cron runs `schedule:run`. |
| `SIXTEC_MONITOR_DISK` | `filesystems.default` | Disk tested by the storage probe (every 5 min). |
| `SIXTEC_MONITOR_CACHE_STORE` | `cache.default` | Store for metrics, task runs and the scheduler heartbeat. |
| `SIXTEC_MONITOR_METRICS` | `true` | Business metrics on or off. |
| `SIXTEC_MONITOR_SERVER` | automatic | Server metrics; on in `service` mode, off in `scheduler` mode (on shared hosting `/proc` shows the whole machine). |

Thresholds, the probe list and the watched systemd services live in the config
file:

```bash
php artisan vendor:publish --tag=sixtec-monitor-config
```

## Your own probes

Implement `Sixtec\Monitor\Contracts\Probe` and list the class in
`extra_probes`. A probe may return several results, or none when it does not
apply. An exception becomes a critical component with a generic message — the
exception text never leaves the server.

```php
use Illuminate\Support\Facades\Http;
use Sixtec\Monitor\Contracts\Probe;
use Sixtec\Monitor\Result;

class AsaasProbe implements Probe
{
    public function check(): iterable
    {
        if (blank(config('services.asaas.key'))) {
            return; // not configured here: no component
        }

        $response = Http::timeout(5)->withToken(config('services.asaas.key'))->get('https://api.asaas.com/v3/myAccount');

        yield $response->successful()
            ? Result::ok('asaas', 'Asaas', 'API reachable', (int) ($response->handlerStats()['total_time'] * 1000))
            : Result::critical('asaas', 'Asaas', "API answered HTTP {$response->status()}");
    }
}
```

```php
// config/sixtec-monitor.php
'extra_probes' => [App\Monitoring\AsaasProbe::class],
```

Statuses: `ok`, `warning`, `critical`, `skipped` (does not apply) and
`unknown` (could not be measured — never alerts).

**Keep messages safe.** They leave the server: no DSN, password, token,
internal host or raw exception text.

### Without a class: `Monitor::check()`

For a short check, register a closure — usually in `AppServiceProvider::boot()`.
It may return a `Result`, several, `true` (ok), `false` (critical) or `null`
(does not apply here). Exceptions are handled like in a probe class.

```php
use Sixtec\Monitor\Facades\Monitor;

Monitor::check('focus', 'Focus NFe', fn () => Http::timeout(5)->get('https://api.focusnfe.com.br/')->successful());
```

## Business metrics

What the app does, recorded from its own code — and the silence when it stops
doing it: "no order in the last hour" catches a broken checkout that no
database, queue or CPU would show.

```php
use Sixtec\Monitor\Facades\Monitor;

Monitor::increment('orders.created');                          // counter: summed per minute
Monitor::increment('pix.received', tags: ['bank' => 'itau']);  // tags make separate series
Monitor::gauge('invoices.pending', $pending);                  // gauge: last value of the minute
Monitor::timing('invoice.issue', $milliseconds);               // timing: count, sum, max
$invoice = Monitor::measure('invoice.issue', fn () => $focus->issue($order));  // times the callback
```

- **Nothing slows the request:** a metric is a cache write. The agent reads
  the closed minutes when it builds the report and sends them in `metrics`.
- **Nothing breaks the app:** a metric that cannot be stored is dropped and
  logged once per process. `measure()` lets the callback's own exceptions
  through and still records the time.
- **A failed push is resent:** the minutes only count as delivered after the
  panel accepts them (up to `metrics.window_minutes`, 60).
- **Names and tags:** lowercase letters, digits, `.`, `_` and `-`, up to 64
  characters; at most 5 tags, with scalar values. Series past
  `metrics.max_series` (100) are ignored: never use an id or an e-mail as a
  tag — that is also personal data leaving the server.
- **Cache store:** counters are exact on Redis, Memcached and the database
  store. The `file` store can lose concurrent increments, and the `array`
  store records nothing that survives the request. Point
  `SIXTEC_MONITOR_CACHE_STORE` at a shared store if the default is not one.

Alert rules (below X, above Y, zero for N minutes, within business hours) are
set in the panel, not in code.

## Scheduled tasks

The Scheduler probe tells whether cron runs at all. To know whether *each*
task ran, mark it:

```php
// routes/console.php
Schedule::command('billing:charge')->dailyAt('03:00')->monitored();
Schedule::command('erp:sync')->hourly()->monitored(graceMinutes: 20);
Schedule::call(fn () => Token::prune())->name('prune-tokens')->daily()->monitored();
```

Each one becomes a component:

| State | Status |
| --- | --- |
| The last due run (by its cron, after the grace) did not start | critical — "Did not run at 03:00." |
| The last run failed (non-zero exit or exception) | critical — "Failed at 03:00 (exit code 1)." |
| Running now, or the last run succeeded | ok — "Last run at 03:00 · 42s." |
| Just deployed, first due run still ahead | unknown |
| The app is in maintenance mode | unknown |

- **Grace:** `tasks.grace_minutes` (5), never less than the scheduler interval
  plus one minute — on shared hosting, cron fires every 15 minutes.
- **Not watched:** tasks restricted to other environments
  (`->environments('production')` on staging), and closures without a name.
- **`->when()` / `->skip()`:** a run skipped by the app's own condition looks
  like a missed run. Leave those tasks unmarked.

## The report

`POST` to the panel with `Authorization: Bearer <key>`, contract
`sixtec.health/1`:

```json
{
  "contract": "sixtec.health/1",
  "status": "warning",
  "system": "Lawify",
  "environment": "production",
  "checked_at": "2026-09-26T11:02:13-03:00",
  "version": { "commit": "a1b2c3d", "agent": "1.1.0", "laravel": "13.9.0", "php": "8.4.25", "mode": "service" },
  "checks": [
    { "key": "database", "label": "Database", "status": "ok", "message": "SELECT 1 in 3 ms", "latency_ms": 3, "metrics": {} },
    { "key": "queues", "label": "Queues", "status": "warning", "message": "default: 640 · waiting 6 min", "latency_ms": null, "metrics": { "pending": 640, "wait_seconds": 372 } },
    { "key": "task_billing_charge", "label": "billing:charge", "status": "ok", "message": "Last run at 03:00 · 42s.", "latency_ms": null, "metrics": { "last_run_at": 1796356800, "duration_seconds": 42, "exit_code": 0 } }
  ],
  "metrics": {
    "from": "2026-09-26T11:01:00-03:00",
    "to": "2026-09-26T11:02:00-03:00",
    "series": [
      { "name": "orders.created", "type": "counter", "tags": {}, "points": [{ "minute": "2026-09-26T11:01:00-03:00", "value": 37 }] },
      { "name": "invoice.issue", "type": "timing", "tags": {}, "points": [{ "minute": "2026-09-26T11:01:00-03:00", "count": 12, "sum_ms": 5400, "max_ms": 900 }] },
      { "name": "pix.received", "type": "counter", "tags": { "bank": "itau" }, "points": [] }
    ]
  },
  "server": { "machine_id": "9f2c…e71a", "hostname": "vps-01", "os": "Ubuntu 24.04 LTS", "cores": 2, "cpu_percent": 12.5, "load": [0.5, 0.4, 0.3], "memory_total_bytes": 4096000000, "memory_used_bytes": 2100000000, "disk_total_bytes": 80000000000, "disk_used_bytes": 31000000000, "services": [{ "name": "nginx", "state": "active" }] }
}
```

`server` is only sent when server metrics are enabled. `machine_id` lets the
panel see that several apps run on the same server: it is an HMAC-SHA256 of
systemd's `/etc/machine-id` (never the raw id), or of the hostname when there
is none. `metrics` is only sent
when the app records any; it covers the closed minutes in `[from, to)`, and a
series with no point there had nothing in those minutes (a counter at zero).
Both are optional within `sixtec.health/1`: a panel that does not read them
ignores them.

## Security

- The key only travels in the `Authorization` header and is never logged
  (failures log the host only). The panel stores only its SHA-256.
- The service runs as the app directory owner, with `NoNewPrivileges=true`.
- Pushing never throws: a network hiccup is logged locally, and the panel
  flags the silence.

## Testing

```bash
composer test
```

## License

MIT.
