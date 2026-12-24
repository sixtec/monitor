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

📖 **Full documentation (Portuguese): [monitor.sixtec.com.br/docs](https://monitor.sixtec.com.br/docs)**
— install, every probe and threshold, metrics, alert channels, webhooks, the
status page and troubleshooting.

## Requirements

- PHP 8.2+ with Laravel 11 or 12; PHP 8.3+ with Laravel 13.
- Server metrics (CPU, memory, disk, systemd services) need Linux; the service
  mode needs systemd. Everything else runs anywhere.
- Optional: the `pcntl` extension, so the service finishes the push in
  progress on `SIGTERM`.
- A shared cache store (Redis, Memcached or database) for exact business
  metrics and scheduled-task tracking.

## Install

```bash
composer require sixtec/monitor
php artisan sixtec:monitor:install
```

`install` gets a **push key**, sends a test report and turns on continuous
reporting. Without `--key`, it asks:

| Option | For | What happens |
| --- | --- | --- |
| **Create account** | first install | Name, work e-mail, company and the panel address (`monitor.sixtec.com.br/acme`), then a 6-digit code sent by e-mail. You leave with the organization, this application (`APP_NAME`), this environment (`APP_ENV`) and the key ready, plus a link to set your password. |
| **Log in with my account** | a new app or environment of an existing organization | The terminal shows a code; an owner or admin approves it at `monitor.sixtec.com.br/ativar`, choosing the organization and the application. |
| **I already have a push key** | keys generated in the panel | Paste it (`smk_…`, hidden input). |

If `SIXTEC_MONITOR_KEY` is already set, `install` reuses it and skips the
question. Creating an account also asks you to accept the
[Terms](https://monitor.sixtec.com.br/termos) and the
[Privacy Policy](https://monitor.sixtec.com.br/privacidade); nothing is sent if
you decline. Accounts are only created in an interactive terminal: in a
pipeline, pass `--key`.

Before touching `.env`, `install` prints the report and sends a test push. If
the panel rejects it, the command fails and **`.env` is left unchanged**. On
success it writes:

| Variable | When |
| --- | --- |
| `SIXTEC_MONITOR_KEY` | always |
| `SIXTEC_MONITOR_MODE` | always |
| `SIXTEC_MONITOR_URL` | after creating an account or logging in, or for an `smk_` key while the URL is still the legacy default |
| `SIXTEC_MONITOR_SCHEDULER_MINUTES` | scheduler mode with `--cron-minutes` above 1 |

Existing lines are replaced, not duplicated. If the config is cached, run
`php artisan config:cache` afterwards.

Then:

| Where | What `install` does | Interval |
| --- | --- | --- |
| **VPS with systemd** | Generates the `sixtec-monitor-<app>` service (`<app>` is the slug of `APP_NAME`). As root it installs and starts it; otherwise it writes the unit to `storage/app/sixtec-monitor/` and prints the three `sudo` commands. | every minute |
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
sends right away and then every `SIXTEC_MONITOR_INTERVAL` seconds (minimum 10)
and exits after
`SIXTEC_MONITOR_MAX_TIME` (1 hour) — systemd (`Restart=always`) starts it
again with clean memory and fresh config, like `queue:work --max-time`. A
`SIGTERM` (deploy, `systemctl stop`) finishes the push in progress first.

After a deploy that changes `.env` or the package version, restart it:
`sudo systemctl restart sixtec-monitor-<app>`.

Keep Laravel's cron (`schedule:run`) on in service mode too: it writes the
scheduler heartbeat and runs the tasks marked with `->monitored()`.

## Commands

| Command | Options | |
| --- | --- | --- |
| `sixtec:monitor:install` | `--key=` `--mode=service\|scheduler` `--cron-minutes=1` `--skip-test` | Creates the account or logs in (or takes `--key`), sends a test report, writes `.env`, installs the service or explains the scheduler setup. |
| `sixtec:monitor:send` | `--show` `--scheduled` | One push. `--show` prints the checks and metric series without sending; `--scheduled` is silent and always exits 0 (what the scheduler runs). |
| `sixtec:monitor:agent` | `--max-time=` `--times=` | The service loop (what systemd runs). Logs one line per push: `14:02:00 sent (ok)`. |
| `sixtec:monitor:skills` | `--claude` `--codex` `--antigravity` `--all` `--force` | Installs the skill for AI coding tools (see below). Run it on your machine, not on the server. |

## AI coding tools

The package ships a `sixtec-monitor` skill that teaches Claude Code, Codex and
Antigravity how to use the agent: when to write a check, a probe, a metric or
`->monitored()`, metric naming and tag rules, what never to put in messages,
and how to verify with `sixtec:monitor:send --show`.

```bash
php artisan sixtec:monitor:skills              # the tools the project already uses, or asks
php artisan sixtec:monitor:skills --claude     # .claude/skills/sixtec-monitor/
php artisan sixtec:monitor:skills --codex      # .agents/skills/sixtec-monitor/ (Antigravity reads it too)
php artisan sixtec:monitor:skills --all --force
```

Commit the skill so the whole team gets it, and run the command again after
updating the package (an edited copy is only replaced with `--force`).

With [Laravel Boost](https://laravel.com/docs/boost) there is nothing to run:
the package ships the skill and a short guideline in `resources/boost/`, which
`boost:install` and `boost:update` pick up.

## Configuration

Everything has a sensible default; the `.env` usually only needs the key.

| Variable | Default | |
| --- | --- | --- |
| `SIXTEC_MONITOR_KEY` | — | Push key from the panel. Without it, nothing is sent. |
| `SIXTEC_MONITOR_URL` | `https://sixtec.com.br/monitor/health` | Where reports go. `install` writes the Sixtec Monitor panel's (`…/api/v1/health`) for `smk_` keys. |
| `SIXTEC_MONITOR_PANEL` | `https://monitor.sixtec.com.br` | Panel where `install` creates the account or logs in. |
| `SIXTEC_MONITOR_MODE` | `scheduler` | `service` or `scheduler` (written by `install`). |
| `SIXTEC_MONITOR_INTERVAL` | `60` | Seconds between pushes (service). Minimum 10; the panel accepts 12 pushes per minute per key. |
| `SIXTEC_MONITOR_MAX_TIME` | `3600` | Seconds before the service renews itself. |
| `SIXTEC_MONITOR_VERSION` | — | Deploy commit. Falls back to `REVISION`, then `.git`. |
| `SIXTEC_MONITOR_QUEUES` | `default` | Comma-separated queues to watch, without spaces: `default,emails`. |
| `SIXTEC_MONITOR_QUEUE_CONNECTION` | `queue.default` | Queue connection. |
| `SIXTEC_MONITOR_SCHEDULER_MINUTES` | `1` | How often cron runs `schedule:run`. |
| `SIXTEC_MONITOR_DISK` | `filesystems.default` | Disk tested by the storage probe (every 5 min). |
| `SIXTEC_MONITOR_CACHE_STORE` | `cache.default` | Store for metrics, task runs and the scheduler heartbeat. (The Cache probe always tests `cache.default`.) |
| `SIXTEC_MONITOR_METRICS` | `true` | Business metrics on or off. |
| `SIXTEC_MONITOR_SERVER` | automatic | Server metrics; on in `service` mode, off in `scheduler` mode (on shared hosting `/proc` shows the whole machine). |

Thresholds, the probe list and the watched systemd services live in the config
file:

```bash
php artisan vendor:publish --tag=sixtec-monitor-config
```

When you override a nested block (`server`, `queues`…), copy the whole block:
the package default is merged only at the top level.

## Built-in probes

Thresholds are "from this value up" and `null` disables a level.

| Probe | Warning | Critical |
| --- | --- | --- |
| **Database** — `select 1` on the default connection | 200 ms | 1000 ms or no connection |
| **Cache** — put, get, forget on `cache.default` | — | value did not come back |
| **Queues** — pending jobs (sum of `SIXTEC_MONITOR_QUEUES`) | 500 | 2000 |
| **Queues** — how long the oldest job has been waiting (`database` and `redis` drivers; not Redis Cluster) | 5 min | 15 min |
| **Failed jobs** in the last hour (`failed_jobs` table) | 1 | 10 |
| **Horizon** (only if installed) | paused | not running |
| **Scheduler** — heartbeat age, cron every N min | 2N+1 min | 3N+1 min |
| **Storage** — write/read/delete on the disk, every 5 min | over 3 s | failed |
| **CPU** (1 s sample) | 90% | — |
| **Memory** (MemTotal − MemAvailable) | 85% | 95% |
| **Disk** (`/`) | 85% | 95% |
| **Load** (1 min, per core) | 2 | — |
| **systemd services** that are installed | — | not `active` |

`sync`/`null` queues are `skipped`; a scheduler that never ran is `unknown`.
Details: [Verificações](https://monitor.sixtec.com.br/docs/verificacoes).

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
internal host or raw exception text. The same goes for metric tags and for
the arguments of unnamed scheduled tasks (see below).

### Without a class: `Monitor::check()`

For a short check, register a closure — usually in `AppServiceProvider::boot()`.
It may return a `Result`, several, `true` (ok), `false` (critical) or `null`
(does not apply here). Exceptions are handled like in a probe class.

```php
use Sixtec\Monitor\Facades\Monitor;
use Sixtec\Monitor\Result;

Monitor::check('focus', 'Focus NFe', fn () => Http::timeout(5)->get('https://api.focusnfe.com.br/')->successful());

Monitor::check('banks', 'Banks', fn () => [
    Result::ok('itau', 'Itaú'),
    Result::critical('bb', 'Banco do Brasil', 'Return file missing.'),
]);
```

Registering the same key again replaces the previous check. `false` becomes
"Check failed."; an exception becomes "Failed: <ExceptionClass>.".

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

- **Nothing slows the request:** a metric is a few cache operations (a
  counter is two; the first use of a series per process also reads the
  registry). The agent reads
  the closed minutes when it builds the report and sends them in `metrics`.
- **Nothing breaks the app:** a metric that cannot be stored is dropped and
  logged once per process. `measure()` lets the callback's own exceptions
  through and still records the time.
- **A failed push is resent:** the minutes only count as delivered after the
  panel accepts them (up to `metrics.window_minutes`, 60).
- **Names and tags:** lowercase letters, digits, `.`, `_` and `-`, up to 64
  characters; at most 5 tags, with scalar values. Series past
  `metrics.max_series` (100) are ignored, and the registry is not pruned
  until the cache is cleared: never use an id or an e-mail as a tag — that is
  also personal data leaving the server. Invalid names are dropped and logged
  once.
- **Only with a key:** without `SIXTEC_MONITOR_KEY` (local, tests) nothing is
  recorded.
- **Cache store:** counters are exact on Redis, Memcached and the database
  store. The `file` store can lose concurrent increments, and the `array`
  store records nothing that survives the request. Point
  `SIXTEC_MONITOR_CACHE_STORE` at a shared store if the default is not one.

Alert rules (below X, above Y, zero for N minutes, within business hours) are
set in the panel, not in code: see
[Regras de métricas](https://monitor.sixtec.com.br/docs/regras-de-metricas).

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

- **Label:** the `monitored()` name, else `->name()`/`->description()`, else
  the artisan command with its arguments. The component key is `task_` plus
  the label in snake case (`erp:sync --full` → `task_erp_sync_full`).
- **Grace:** by default `tasks.grace_minutes` (5), never less than the
  scheduler interval plus one minute — on shared hosting, cron fires every 15
  minutes. A per-task `graceMinutes` replaces that default as given.
- **Not watched:** tasks restricted to other environments
  (`->environments('production')` on staging), and closures without a name.
- **`->when()` / `->skip()`:** a run skipped by the app's own condition looks
  like a missed run. Leave those tasks unmarked.
- **Several servers:** runs are recorded in the agent's cache store; with
  `onOneServer()` use a shared store so every agent sees them.

## Errors, traces and logs

Off by default. With a key of the current panel (`smk_…`), turn them on:

```dotenv
SIXTEC_MONITOR_EVENTS=true
```

| | What is recorded | When |
| --- | --- | --- |
| **Errors** | class, masked message, frames (no arguments), code around the app's lines | every exception the app reports; `dontReport` is respected |
| **Traces** | duration, queries and outgoing HTTP calls of a request, job or command | failed, slower than `SIXTEC_MONITOR_TRACES_SLOW_MS` (2000), or sampled (`SIXTEC_MONITOR_TRACES_RATE`, 0.1) |
| **Logs** | level, masked message and context | `SIXTEC_MONITOR_LOG_LEVEL` (`warning`) and above, except PHP deprecation notices |

Each one carries the deploy version and the trace it belongs to. Tell the agent
who was using the app, in a service provider:

```php
Monitor::context(fn () => [
    'tenant' => tenant()?->slug,         // the customer company
    'user' => auth()->id(),              // an id, never a name
    'tags' => ['role' => auth()->user()?->role],
]);

Monitor::beforeSend(fn (array $event) => $event);  // change it, or null to drop
Monitor::captureException($error);                 // an exception you handled
```

Events are written to `storage/framework/sixtec-monitor` after the response is
sent and go with the next push, so an error is recorded even when the database
or Redis is down, and a panel outage does not slow the app. The web server and
the agent must both be able to write to that folder.

Request bodies, headers, cookies, IPs, query strings and SQL values never leave
the server. E-mails, CPF, CNPJ, long numbers, tokens and sensitive keys are
masked. A person's name written in a free-text log message cannot be
recognised: do not write one there.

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
  "version": { "commit": "a1b2c3d", "agent": "1.4.0", "laravel": "13.9.0", "php": "8.4.25", "mode": "service" },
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
  "server": { "machine_id": "9f2c…e71a", "hostname": "vps-01", "os": "Ubuntu 24.04 LTS", "cores": 2, "uptime_seconds": 864000, "cpu_percent": 12.5, "load": [0.5, 0.4, 0.3], "memory_total_bytes": 4096000000, "memory_used_bytes": 2100000000, "swap_total_bytes": 1073741824, "swap_used_bytes": 0, "disk_total_bytes": 80000000000, "disk_used_bytes": 31000000000, "services": [{ "name": "nginx", "state": "active" }] }
}
```

`server` is only sent when server metrics are enabled. `machine_id` lets the
panel see that several apps run on the same server: it is an HMAC-SHA256 of
systemd's `/etc/machine-id` (never the raw id), or of the hostname when there
is none. The hostname itself is sent as is. `metrics` is sent once the app
has recorded any series; it covers the closed minutes in `[from, to)`, and a
series with no point there had nothing in those minutes (a counter at zero).
Both are optional within `sixtec.health/1`: a panel that does not read them
ignores them.

The panel answers `200 {"state": "ok|warning|critical", "received_at": …}`,
`404` for an unknown key, `413` above 512 KB (or 64 KB without `metrics`),
`422` with a readable `error`, and `429` above 12 pushes per minute per key.
Full contract: [API de envio](https://monitor.sixtec.com.br/docs/api).

## Security

- The key only travels in the `Authorization` header and is never logged
  (failures log the host only). The panel stores only its SHA-256.
- The service runs as the app directory owner, with `NoNewPrivileges=true`.
- Pushing never throws: a network hiccup is logged locally, and the panel
  flags the silence.
- Probe and check exceptions are reduced to their class name.
- The key is stored in plain text in `.env`, like any other secret there:
  if it leaks, generate a new one in the panel (the old one stops working at
  once).

## Troubleshooting

| Message | Fix |
| --- | --- |
| `SIXTEC_MONITOR_KEY is not set` | Add the key to `.env`; if the config is cached, `php artisan config:cache`. |
| `Push key rejected…` (404) | The key was regenerated or the environment deleted: generate a key in the panel and update `.env`. Check that `SIXTEC_MONITOR_URL` ends in `/api/v1/health`. |
| `The panel did not respond.` | Outbound HTTPS blocked: `curl -I https://monitor.sixtec.com.br/up`. |
| `Too many pushes…` (429) | Service and scheduler both pushing, or several servers sharing a key. One mode, one sender per key. |
| Scheduler `unknown` | `schedule:run` never ran, or runs with another cache store. |

More: [Problemas comuns](https://monitor.sixtec.com.br/docs/problemas-comuns).

## Testing

```bash
composer test
```

## License

MIT.
