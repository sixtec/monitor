---
name: sixtec-monitor
description: Instrument a Laravel app with the Sixtec Monitor agent (sixtec/monitor). Use when adding health checks for databases, queues, payment gateways or third-party APIs, business metrics (orders, payments, invoices, timings), monitoring of scheduled tasks, custom probes, or when debugging the agent, its .env variables or a component shown as critical, warning, unknown or "no signal" in the Sixtec Monitor panel.
---

# Sixtec Monitor

`sixtec/monitor` is an agent that lives inside the Laravel app. Every minute it
builds a health report and pushes it to the Sixtec Monitor panel
(https://monitor.sixtec.com.br), which shows each component, opens incidents
and alerts the team. The app tells the panel about itself in three ways:

| Need | Tool |
| --- | --- |
| "Is X working right now?" (an API, a gateway, a file that must exist) | `Monitor::check()` or a `Probe` class |
| "Is the business still happening?" (orders, payments, invoices, timings) | `Monitor::increment()`, `gauge()`, `timing()`, `measure()` |
| "Did this scheduled task run, and did it succeed?" | `->monitored()` on the schedule |

Database, cache, queues, failed jobs, Horizon, the scheduler, storage and the
server (CPU, memory, disk, systemd services) are already covered by built-in
probes: do not write checks for them.

Full documentation (Portuguese): https://monitor.sixtec.com.br/docs

## Rules that always apply

- **Nothing sensitive leaves the server.** Check messages, labels, metric tags
  and the arguments of unnamed scheduled tasks are sent to the panel. Never put
  tokens, passwords, DSNs, internal hostnames, raw exception messages, e-mails,
  CPF/CNPJ, customer names or record IDs in them.
- **Never let monitoring break the app.** Checks run in the agent process, not
  in requests; metrics never throw. Do not wrap metric calls in try/catch and do
  not add checks that are slow: use `Http::timeout(5)` (or less) on every call.
- **Keys and names are stable.** A check key or metric name identifies its
  history, incidents and alert rules in the panel. Renaming one starts a new
  component or series; do it only on purpose.
- **Thresholds and alerts live in the panel**, not in code: alert channels,
  metric rules ("below X", "zero for N minutes", business hours) are configured
  there.

## Health checks

### Closure: `Monitor::check()`

Register in `AppServiceProvider::boot()` (or a dedicated provider):

```php
use Illuminate\Support\Facades\Http;
use Sixtec\Monitor\Facades\Monitor;
use Sixtec\Monitor\Result;

Monitor::check('focus', 'Focus NFe', fn () => Http::timeout(5)->get('https://api.focusnfe.com.br/')->successful());

Monitor::check('banks', 'Banks', fn () => [
    Result::ok('itau', 'Itaú'),
    Result::critical('bb', 'Banco do Brasil', 'Return file missing.'),
]);
```

The closure may return:

| Return | Becomes |
| --- | --- |
| `true` | ok |
| `false` | critical, "Check failed." |
| `null` | nothing (the check does not apply here, e.g. not configured) |
| a `Result` or an iterable of `Result` | those components |
| throws | critical, "Failed: <ExceptionClass>." (the message is never sent) |

Registering the same key again replaces the previous check.

### Class: `Probe`

For longer logic, implement `Sixtec\Monitor\Contracts\Probe` and list it in
`extra_probes` in `config/sixtec-monitor.php`
(`php artisan vendor:publish --tag=sixtec-monitor-config` if the file is not
there yet):

```php
namespace App\Monitoring;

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

### `Result`

`Result::ok|warning|critical($key, $label, $message = null, $latencyMs = null, $metrics = [])`
and `Result::skipped|unknown($key, $label, $message = null)`.

- `critical`: broken, alert now. `warning`: degraded. `skipped`: does not apply
  (never alerts). `unknown`: could not be measured (never alerts).
- `Result::byThreshold($value, $warning, $critical)` returns the `Status` for
  "higher is worse" values; a `null` threshold never fires.
- `key`: up to 100 characters, lowercase snake case (`asaas`, `nfe_return`).
  `label`: up to 200. `message`: up to 1000, short and human ("API answered
  HTTP 503", "3 return files missing since 08:00").
- `$metrics` is a flat array of scalars shown with the component
  (`['pending' => 12]`).

## Business metrics

Record what the app does, at the place where it happens. The panel draws the
series and alerts when the business stops (for example, no paid order in the
last hour during business hours), which no CPU or database check would catch.

```php
use Sixtec\Monitor\Facades\Monitor;

Monitor::increment('orders.paid');                               // counter, summed per minute
Monitor::increment('pix.received', tags: ['bank' => 'itau']);    // each tag combination is a series
Monitor::increment('emails.sent', 5);                            // add more than one
Monitor::gauge('invoices.pending', $pending);                    // gauge, last value of the minute
Monitor::timing('invoice.issue', $milliseconds);                 // timing, count/sum/max per minute
$invoice = Monitor::measure('invoice.issue', fn () => $focus->issue($order));  // times the callback, returns its value
```

- **Where:** after the fact is true (after the commit, after the gateway
  confirmed), not before. For "paid", record in the payment webhook or the
  listener of the paid event, not when the checkout starts.
- **Names:** lowercase letters, digits, `.`, `_` and `-`, up to 64 characters.
  Use `noun.past_participle` for counters (`orders.created`, `payments.failed`)
  and `noun.action` for timings (`invoice.issue`). Invalid names are dropped and
  logged once.
- **Tags:** at most 5, scalar values with few distinct values: channel, bank,
  gateway, plan, status. Never IDs, e-mails, URLs with IDs or free text: each
  value creates a series, only 100 series per app are kept (`metrics.max_series`)
  and tags leave the server.
- `measure()` lets the callback's exceptions through and still records the time.
- Metrics are only recorded when `SIXTEC_MONITOR_KEY` is set, so local runs and
  tests record nothing. Do not mock the facade in tests just for that.
- Counters are exact on Redis, Memcached or the database cache store. On the
  `file` store concurrent increments can be lost; on `array` nothing survives
  the request. If the default store is not shared, set
  `SIXTEC_MONITOR_CACHE_STORE`.

## Scheduled tasks

Mark tasks whose absence or failure matters:

```php
// routes/console.php
use Illuminate\Support\Facades\Schedule;

Schedule::command('billing:charge')->dailyAt('03:00')->monitored();
Schedule::command('erp:sync')->hourly()->monitored(graceMinutes: 20);
Schedule::call(fn () => Token::prune())->name('prune-tokens')->daily()->monitored();
Schedule::command('reports:send', ['--to' => 'finance'])->weekly()->monitored('Weekly finance report');
```

Each marked task becomes a component: critical when its last due run did not
start (after the grace) or failed, ok otherwise.

- **Label:** the `monitored()` name, else `->name()`/`->description()`, else the
  command with its arguments. Give a name when the arguments are sensitive or
  noisy. The component key is `task_` plus the label in snake case.
- **Grace:** default 5 minutes (at least the cron interval plus one). Raise it
  with `graceMinutes:` for tasks that wait on others or run long.
- **Closures need `->name()`**, otherwise they are not watched.
- **Do not mark** tasks with `->when()` or `->skip()`: a run skipped by the
  condition looks like a missed run.
- Tasks restricted with `->environments()` are only watched where they run.
- With `onOneServer()` on several servers, the cache store must be shared.

## Verifying changes

```bash
php artisan sixtec:monitor:send --show   # builds the report and prints checks and metric series, sends nothing
php artisan sixtec:monitor:send          # one real push (needs SIXTEC_MONITOR_KEY)
```

`--show` runs every probe and check, so it is the quickest way to see a new
check's status and message. Metric series only appear when a key is set and
the minute has closed.

For a probe class, test `check()` directly with `Http::fake()`. Never let a
test call the real panel.

## Configuration

The `.env` usually only needs the key; `php artisan sixtec:monitor:install`
writes it, the URL and the mode.

| Variable | Default | |
| --- | --- | --- |
| `SIXTEC_MONITOR_KEY` | — | Push key (`smk_…`). Without it nothing is sent or recorded. Never commit it. |
| `SIXTEC_MONITOR_MODE` | `scheduler` | `service` (systemd, VPS) or `scheduler` (cron, shared hosting). |
| `SIXTEC_MONITOR_QUEUES` | `default` | Comma-separated queues to watch: `default,emails`. |
| `SIXTEC_MONITOR_CACHE_STORE` | `cache.default` | Store for metrics, task runs and the scheduler heartbeat. Must be shared across servers. |
| `SIXTEC_MONITOR_METRICS` | `true` | Business metrics on or off. |
| `SIXTEC_MONITOR_EVENTS` | `false` | Errors, traces and logs. Set who was using the app with `Monitor::context()`. |
| `SIXTEC_MONITOR_SERVER` | automatic | Server metrics; on in service mode. |

Thresholds of the built-in probes and the watched systemd services are in
`config/sixtec-monitor.php`. When overriding a nested block (`server`,
`queues`, `metrics`…), copy the whole block: only the top level is merged with
the package default.

## Troubleshooting

| Symptom | Cause |
| --- | --- |
| `SIXTEC_MONITOR_KEY is not set` | No key in `.env`, or the config is cached: `php artisan config:cache`. |
| `Push key rejected…` | The key was regenerated in the panel or the environment deleted. |
| `Too many pushes…` | Service and scheduler both pushing, or several servers with one key. |
| Scheduler `unknown` | `schedule:run` never ran, or runs with another cache store. |
| Task "Did not run" | Cron stopped, the task uses `when()`/`skip()`, or it ran later than the grace. |
| Metric missing | No key, invalid name, `array` cache store, or past 100 series. |
| Environment "no signal" | The agent stopped pushing: `systemctl status sixtec-monitor-<app>` or the cron. |

After changing `.env` or upgrading the package on a server in service mode:
`sudo systemctl restart sixtec-monitor-<app>`.
