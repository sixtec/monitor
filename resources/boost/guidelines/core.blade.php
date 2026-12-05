## Sixtec Monitor (sixtec/monitor)

This app reports its health to the Sixtec Monitor panel. Use the `sixtec-monitor` skill when adding health checks, business metrics or scheduled tasks, or when debugging the agent.

- Health of an external dependency (API, gateway): `Monitor::check('key', 'Label', fn () => ...)` in a service provider, or a `Sixtec\Monitor\Contracts\Probe` class listed in `extra_probes`. Database, cache, queues, scheduler, storage and the server are already covered.
- Business events: `Monitor::increment('orders.paid')`, `Monitor::gauge()`, `Monitor::measure('invoice.issue', fn () => ...)`. Names in lowercase with `.`, `_`, `-`; tags only with few distinct values (never IDs or e-mails).
- Scheduled tasks that must run: `->monitored()` (closures also need `->name()`; not for tasks with `when()`/`skip()`).
- Check messages, labels and tags leave the server: never put secrets or personal data in them.
- Verify with `php artisan sixtec:monitor:send --show`.
