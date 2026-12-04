<?php

namespace Sixtec\Monitor\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Sixtec\Monitor\Facades\Monitor;
use Sixtec\Monitor\Report;
use Sixtec\Monitor\Tests\TestCase;

class MetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        $this->travelTo(Date::parse('2026-12-04 10:00:10'));
    }

    /**
     * @return array<string, array<string, mixed>> series by name
     */
    private function series(): array
    {
        return collect(app(Report::class)->build()['metrics']['series'] ?? [])->keyBy('name')->all();
    }

    public function test_counters_are_summed_per_closed_minute_and_the_current_minute_waits(): void
    {
        Monitor::increment('orders.created');
        Monitor::increment('orders.created', 2);
        $this->travelTo(Date::parse('2026-12-04 10:01:30'));
        Monitor::increment('orders.created');

        $metrics = app(Report::class)->build()['metrics'];

        $this->assertSame('2026-12-04T10:01:00+00:00', $metrics['to']);
        $this->assertSame([
            'name' => 'orders.created',
            'type' => 'counter',
            'tags' => [],
            'points' => [['minute' => '2026-12-04T10:00:00+00:00', 'value' => 3]],
        ], $metrics['series'][0]);
    }

    public function test_the_cursor_only_moves_after_the_panel_accepts_the_report(): void
    {
        Monitor::increment('orders.created');
        $this->travelTo(Date::parse('2026-12-04 10:01:05'));

        Http::fake(['panel.test/*' => Http::sequence()
            ->push(['message' => 'down'], 500)
            ->push(['received' => true, 'state' => 'ok'], 202)
            ->push(['received' => true, 'state' => 'ok'], 202)]);

        $this->artisan('sixtec:monitor:send --scheduled')->assertSuccessful();
        $this->artisan('sixtec:monitor:send --scheduled')->assertSuccessful();
        $this->artisan('sixtec:monitor:send --scheduled')->assertSuccessful();

        $points = Http::recorded()->map(fn (array $pair): int => count($pair[0]['metrics']['series'][0]['points']))->all();

        $this->assertSame([1, 1, 0], $points, 'Resent after the failed push, not after the accepted one.');
        $this->assertSame('orders.created', Http::recorded()[2][0]['metrics']['series'][0]['name'], 'A silent series is still listed: zero is a signal.');
    }

    public function test_a_long_outage_sends_at_most_the_window(): void
    {
        config(['sixtec-monitor.metrics.window_minutes' => 5]);

        foreach (range(0, 9) as $minute) {
            $this->travelTo(Date::parse('2026-12-04 10:00:10')->addMinutes($minute));
            Monitor::increment('orders.created');
        }

        $this->travelTo(Date::parse('2026-12-04 10:10:10'));

        $this->assertCount(5, $this->series()['orders.created']['points']);
    }

    public function test_gauges_keep_the_last_value_and_timings_count_sum_and_max(): void
    {
        Monitor::gauge('invoices.pending', 12);
        Monitor::gauge('invoices.pending', 7);
        Monitor::timing('invoice.issue', 120.4);
        Monitor::timing('invoice.issue', 480);

        $this->assertSame('done', Monitor::measure('invoice.issue', fn (): string => 'done'));

        try {
            Monitor::measure('invoice.issue', fn () => throw new RuntimeException('provider down'));
        } catch (RuntimeException) {
            // The app's exception passes through; the timing is still recorded.
        }

        $this->travelTo(Date::parse('2026-12-04 10:01:10'));
        $series = $this->series();

        $this->assertSame(7, $series['invoices.pending']['points'][0]['value']);
        $this->assertSame(4, $series['invoice.issue']['points'][0]['count']);
        $this->assertSame(480, $series['invoice.issue']['points'][0]['max_ms']);
        $this->assertGreaterThanOrEqual(600, $series['invoice.issue']['points'][0]['sum_ms']);
    }

    public function test_tags_make_separate_series_in_any_order(): void
    {
        Monitor::increment('pix.received', tags: ['bank' => 'itau', 'test' => false]);
        Monitor::increment('pix.received', tags: ['test' => false, 'bank' => 'itau']);
        Monitor::increment('pix.received', tags: ['bank' => 'nubank']);

        $this->travelTo(Date::parse('2026-12-04 10:01:10'));
        $series = app(Report::class)->build()['metrics']['series'];

        $this->assertCount(2, $series);
        $this->assertSame(['bank' => 'itau', 'test' => 'false'], $series[0]['tags']);
        $this->assertSame(2, $series[0]['points'][0]['value']);
    }

    public function test_bad_names_tags_and_too_many_series_are_dropped_without_throwing(): void
    {
        config(['sixtec-monitor.metrics.max_series' => 2]);
        Log::spy();

        Monitor::increment('Orders Created');
        Monitor::increment('orders', tags: ['user' => ['id' => 1]]);
        Monitor::increment('refunds', tags: ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6]);
        Monitor::increment('one');
        Monitor::increment('two');
        Monitor::increment('three');

        $this->travelTo(Date::parse('2026-12-04 10:01:10'));

        $this->assertSame(['one', 'two'], array_keys($this->series()));
        Log::shouldHaveReceived('warning')->times(4);
    }

    public function test_show_lists_the_metrics(): void
    {
        Monitor::increment('pix.received', tags: ['bank' => 'itau']);
        $this->travelTo(Date::parse('2026-12-04 10:01:10'));

        $this->artisan('sixtec:monitor:send --show')->expectsOutputToContain('pix.received')->assertSuccessful();
    }

    public function test_without_a_key_nothing_is_recorded_or_sent(): void
    {
        config(['sixtec-monitor.key' => null]);

        Monitor::increment('orders.created');

        $this->assertArrayNotHasKey('metrics', app(Report::class)->build());
    }

    public function test_an_app_that_records_nothing_sends_no_metrics_section(): void
    {
        $this->assertArrayNotHasKey('metrics', app(Report::class)->build());
    }

    public function test_works_on_the_database_cache_store(): void
    {
        config(['sixtec-monitor.store' => 'database', 'cache.stores.database' => ['driver' => 'database', 'table' => 'cache', 'connection' => null, 'lock_connection' => null]]);

        Monitor::increment('orders.created');
        Monitor::increment('orders.created', 4);
        Monitor::timing('invoice.issue', 50);

        $this->travelTo(Date::parse('2026-12-04 10:01:10'));
        $series = $this->series();

        $this->assertSame(5, $series['orders.created']['points'][0]['value']);
        $this->assertSame(1, $series['invoice.issue']['points'][0]['count']);
    }

    public function test_a_broken_store_never_reaches_the_app(): void
    {
        config(['sixtec-monitor.store' => 'broken', 'cache.stores.broken' => ['driver' => 'redis', 'connection' => 'missing']]);
        Http::fake(['panel.test/*' => Http::response(['received' => true, 'state' => 'ok'], 202)]);

        Monitor::increment('orders.created');
        Monitor::gauge('invoices.pending', 3);

        $this->artisan('sixtec:monitor:send')->assertSuccessful();

        Http::assertSent(fn (Request $request) => ! isset($request['metrics']));
    }
}
