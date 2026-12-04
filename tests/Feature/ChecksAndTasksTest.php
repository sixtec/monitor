<?php

namespace Sixtec\Monitor\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sixtec\Monitor\Facades\Monitor;
use Sixtec\Monitor\Report;
use Sixtec\Monitor\Result;
use Sixtec\Monitor\Tests\TestCase;

class ChecksAndTasksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo(Date::parse('2026-12-04 10:30:00'));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function components(): array
    {
        return collect(app(Report::class)->build()['checks'])->keyBy('key')->all();
    }

    private function runTask(Event $event, int $exitCode = 0): void
    {
        $event->callBeforeCallbacks(app());
        $event->finish(app(), $exitCode);
    }

    public function test_closure_checks_accept_results_booleans_and_null(): void
    {
        Monitor::check('asaas', 'Asaas', fn () => Result::warning('asaas', 'Asaas', 'Slow (2.4 s).'));
        Monitor::check('focus', 'Focus NFe', fn () => true);
        Monitor::check('firebase', 'Firebase', fn () => false);
        Monitor::check('sefaz', 'SEFAZ', fn () => null);
        Monitor::check('banks', 'Banks', fn () => [Result::ok('itau', 'Itaú'), Result::critical('bb', 'Banco do Brasil')]);
        Monitor::check('crashing', 'Crashing', fn () => throw new RuntimeException('token=secret'));

        $components = $this->components();

        $this->assertSame('warning', $components['asaas']['status']);
        $this->assertSame('ok', $components['focus']['status']);
        $this->assertSame('critical', $components['firebase']['status']);
        $this->assertArrayNotHasKey('sefaz', $components, 'Null: the check does not apply here.');
        $this->assertSame(['ok', 'critical'], [$components['itau']['status'], $components['bb']['status']]);
        $this->assertSame('Failed: RuntimeException.', $components['crashing']['message']);
        $this->assertStringNotContainsString('secret', (string) json_encode($components));
    }

    public function test_a_watched_task_waits_for_its_first_run_then_goes_critical_when_missed(): void
    {
        app(Schedule::class)->command('erp:sync --full')->hourly()->monitored();

        $task = $this->components()['task_erp_sync_full'];
        $this->assertSame('erp:sync --full', $task['label']);
        $this->assertSame('unknown', $task['status'], 'Deployed after 10:00: it has not missed anything yet.');

        $this->travelTo(Date::parse('2026-12-04 11:10:00'));

        $this->assertSame('critical', $this->components()['task_erp_sync_full']['status']);
        $this->assertSame('Did not run at 11:00.', $this->components()['task_erp_sync_full']['message']);
    }

    public function test_a_task_run_is_ok_running_or_failed(): void
    {
        $event = app(Schedule::class)->command('billing:charge')->hourly()->monitored();

        $this->travelTo(Date::parse('2026-12-04 11:00:05'));
        $event->callBeforeCallbacks(app());
        $this->travelTo(Date::parse('2026-12-04 11:02:00'));

        $this->assertSame(['ok', 'Running since 11:00.'], [$this->components()['task_billing_charge']['status'], $this->components()['task_billing_charge']['message']]);

        $event->finish(app(), 0);
        $this->travelTo(Date::parse('2026-12-04 11:30:00'));

        $this->assertSame('Last run at 11:00 · 115s.', $this->components()['task_billing_charge']['message']);

        $this->travelTo(Date::parse('2026-12-04 12:00:05'));
        $this->runTask($event, 1);

        $this->assertSame(['critical', 'Failed at 12:00 (exit code 1).'], [$this->components()['task_billing_charge']['status'], $this->components()['task_billing_charge']['message']]);
    }

    public function test_grace_follows_the_scheduler_interval_on_shared_hosting(): void
    {
        config(['sixtec-monitor.scheduler.expected_minutes' => 15]);
        app(Schedule::class)->command('reports:send')->hourly()->monitored();

        $this->travelTo(Date::parse('2026-12-04 11:12:00'));

        $this->assertSame('unknown', $this->components()['task_reports_send']['status'], 'Cron every 15 min: 11:00 is not late yet at 11:12.');
    }

    public function test_tasks_outside_this_environment_or_without_a_name_are_not_watched(): void
    {
        $schedule = app(Schedule::class);
        $schedule->command('backup:run')->daily()->environments('production')->monitored();
        $schedule->call(fn () => null)->daily()->monitored();
        $schedule->call(fn () => null)->name('prune-tokens')->daily()->monitored('prune tokens', graceMinutes: 30);

        $tasks = array_keys(array_filter($this->components(), fn (array $check): bool => str_starts_with($check['key'], 'task_')));

        $this->assertSame(['task_prune_tokens'], $tasks);
    }

    public function test_monitored_keeps_the_chain(): void
    {
        $event = app(Schedule::class)->command('erp:sync')->monitored()->hourly();

        $this->assertSame('0 * * * *', $event->expression);
    }
}
