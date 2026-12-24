<?php

namespace Sixtec\Monitor\Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Sixtec\Monitor\Events\Masker;
use Sixtec\Monitor\Events\Recorder;
use Sixtec\Monitor\Facades\Monitor;
use Sixtec\Monitor\Tests\TestCase;

class EventsTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->path = sys_get_temp_dir().'/sixtec-monitor-'.bin2hex(random_bytes(4));

        $app['config']->set([
            'sixtec-monitor.url' => 'https://panel.test/api/v1/health',
            'sixtec-monitor.key' => $this->name() === 'test_legacy_keys_record_nothing' ? 'sxs_old' : 'smk_test-key',
            'sixtec-monitor.version' => 'v1.2.3',
            'sixtec-monitor.events.enabled' => true,
            'sixtec-monitor.events.path' => $this->path,
            'sixtec-monitor.traces.sample_rate' => 0,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);

        parent::tearDown();
    }

    /** @return list<array<string, mixed>> */
    private function events(?string $kind = null): array
    {
        $lines = array_merge(...array_map(fn (string $file): array => file($file, FILE_IGNORE_NEW_LINES), glob($this->path.'/events-*.ndjson') ?: []) ?: [[]]);
        $events = array_map(fn (string $line): array => json_decode($line, true), $lines);

        return array_values(array_filter($events, fn (array $event): bool => $kind === null || $event['kind'] === $kind));
    }

    /** Moves the spooled files to an earlier bucket, as if the ten seconds were over. */
    private function closeFiles(): void
    {
        foreach (glob($this->path.'/events-*.ndjson') ?: [] as $file) {
            rename($file, $this->path.'/events-'.(intdiv(time(), 10) - 5).'.ndjson');
        }
    }

    public function test_an_error_carries_where_who_and_version(): void
    {
        Monitor::context(fn (): array => ['tenant' => 'acme', 'user' => 7, 'tags' => ['role' => 'admin']]);
        Route::get('payslip/{token}', fn () => throw new RuntimeException('Failed for ana@acme.com, CPF 123.456.789-09'));

        $this->get('/payslip/aVeryLongSecretToken1234567890?key=abc')->assertStatus(500);

        [$error] = $this->events('error');
        $this->assertSame('RuntimeException', $error['class']);
        $this->assertSame('Failed for [email], CPF [cpf]', $error['message']);
        $this->assertSame(['acme', '7', ['role' => 'admin'], 'v1.2.3'], [$error['tenant'], $error['user'], $error['tags'], $error['version']]);
        $this->assertSame('GET /payslip/{token}', $error['name']);
        $this->assertNotEmpty($error['frames']);

        // The failed request keeps its trace, linked to the error; the log line Laravel writes for it is not repeated.
        [$trace] = $this->events('trace');
        $this->assertSame($error['trace_id'], $trace['trace_id']);
        $this->assertSame('error', $trace['reason']);
        $this->assertSame([], $this->events('log'));
        $this->assertStringNotContainsString('aVeryLongSecretToken', json_encode($this->events()));
    }

    public function test_database_errors_go_without_values_or_host(): void
    {
        Route::get('save', fn () => DB::table('missing_table')->insert(['name' => 'Maria da Silva', 'cpf' => '12345678909']));

        $this->get('/save')->assertStatus(500);

        $json = json_encode($this->events());
        $this->assertStringNotContainsString('Maria', $json);
        $this->assertStringNotContainsString('12345678909', $json);
        $this->assertStringContainsString('insert into', $this->events('error')[0]['message']);
    }

    public function test_exceptions_the_app_does_not_report_are_not_errors(): void
    {
        Route::get('gone', fn () => abort(404));

        $this->get('/gone')->assertNotFound();

        $this->assertSame([], $this->events());
    }

    public function test_slow_traces_are_kept_with_queries_and_outgoing_calls(): void
    {
        config(['sixtec-monitor.traces.slow_ms' => 0]);
        Http::fake(['api.weather.test/*' => Http::response([])]);
        Route::get('report', function (): string {
            DB::select("select 'secret' as a, ? as b", ['value']);
            Http::get('https://api.weather.test/v1/forecast?key=abc123');

            return 'ok';
        });

        $this->get('/report')->assertOk();

        [$trace] = $this->events('trace');
        $this->assertSame(['slow', 200, 'GET /report', 'http'], [$trace['reason'], $trace['status'], $trace['name'], $trace['source']]);
        $this->assertSame(1, $trace['totals']['db']['count']);
        $this->assertSame(["select '?' as a, ? as b", 'GET api.weather.test/v1/forecast → 200'], array_column($trace['spans'], 'label'));
    }

    public function test_fast_requests_outside_the_sample_leave_no_trace(): void
    {
        Route::get('fast', fn (): string => 'ok');

        $this->get('/fast')->assertOk();

        $this->assertSame([], $this->events());
    }

    public function test_logs_respect_the_level_and_filter_the_context(): void
    {
        Log::info('Too quiet');
        Log::warning('Refused for ana@acme.com', ['password' => 'x', 'api_token' => 'y', 'order' => 12, 'note' => 'tel 87999998888']);

        $logs = $this->events('log');
        $this->assertCount(1, $logs);
        $this->assertSame('Refused for [email]', $logs[0]['message']);
        $this->assertSame(['password' => '[filtered]', 'api_token' => '[filtered]', 'order' => 12, 'note' => 'tel [number]'], $logs[0]['context']);
    }

    public function test_a_failed_job_links_its_error_to_its_trace(): void
    {
        FailingJob::dispatch();

        $this->artisan('queue:work', ['--once' => true, '--tries' => 1]);

        [$error] = $this->events('error');
        [$trace] = $this->events('trace');
        $this->assertSame($trace['trace_id'], $error['trace_id']);
        $this->assertSame(['job', FailingJob::class], [$error['source'], $error['name']]);
    }

    public function test_a_failing_context_callback_does_not_lose_the_error(): void
    {
        Monitor::context(fn () => throw new RuntimeException('session down'));

        report(new RuntimeException('real problem'));

        $this->assertSame('real problem', $this->events('error')[0]['message']);
    }

    public function test_before_send_changes_or_drops_events(): void
    {
        Monitor::beforeSend(fn (array $event): ?array => $event['message'] === 'drop' ? null : [...$event, 'message' => 'changed']);

        report(new RuntimeException('drop'));
        report(new RuntimeException('keep'));

        $this->assertSame(['changed'], array_column($this->events('error'), 'message'));
    }

    public function test_sends_the_spool_and_removes_it_only_when_accepted(): void
    {
        report(new RuntimeException('one'));
        Log::error('two');
        $this->closeFiles();

        $answers = [500, 200];
        Http::fake([
            'panel.test/api/v1/health' => Http::response(['state' => 'ok']),
            'panel.test/api/v1/events' => function () use (&$answers) {
                return Http::response([], array_shift($answers));
            },
        ]);

        Artisan::call('sixtec:monitor:send');
        $this->assertCount(2, $this->events());

        Artisan::call('sixtec:monitor:send');
        $this->assertSame([], $this->events());

        $batches = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/events'))->map(fn (array $pair) => $pair[0]->data())->values();
        $this->assertSame('sixtec.events/1', $batches[0]['contract']);
        $this->assertCount(2, $batches[0]['events']);
        // Same content, same batch: the panel can tell a resend.
        $this->assertSame($batches[0]['batch'], $batches[1]['batch']);
    }

    public function test_legacy_keys_record_nothing(): void
    {
        report(new RuntimeException('one'));

        $this->assertSame([], $this->events());
    }

    public function test_php_deprecation_notices_are_not_logs(): void
    {
        logger()->warning('Setting "headers" is deprecated in /app/vendor/x.php on line 25');
        logger()->warning('Stock is low');
        app(Recorder::class)->flush();

        $this->assertSame(['Stock is low'], array_column($this->events('log'), 'message'));
    }

    #[DataProvider('databaseMessages')]
    public function test_database_messages_keep_the_schema_and_lose_the_data(string $message, string $expected): void
    {
        $this->assertSame($expected, Masker::exception(new PDOException($message)));
    }

    public static function databaseMessages(): array
    {
        return [
            ["SQLSTATE[42S02]: Base table or view not found: 1146 Table 'app.sales' doesn't exist", "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'app.sales' doesn't exist"],
            ["SQLSTATE[42S22]: Column not found: 1054 Unknown column 'total' in 'field list'", "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'total' in 'field list'"],
            ["1062 Duplicate entry 'Maria Silva' for key 'people.name'", "1062 Duplicate entry '?' for key 'people.name'"],
            ["1366 Incorrect value: 'Maria' for column 'age' at 'Joana'", "1366 Incorrect value: '?' for column 'age' at '?'"],
            ["near key 'Maria Silva' and 'Joana'", "near key '?' and '?'"],
        ];
    }

    public function test_an_error_before_the_route_still_says_where(): void
    {
        $this->assertSame('GET /orders/{token}', Recorder::requestName(\Illuminate\Http\Request::create('/orders/a1b2c3d4e5f6a7b8c9d0e1f2?cpf=1')));
    }

    #[DataProvider('texts')]
    public function test_masks_personal_data(string $text, string $expected): void
    {
        $this->assertSame($expected, Masker::text($text));
    }

    public static function texts(): array
    {
        return [
            ['CNPJ 12.345.678/0001-90', 'CNPJ [cnpj]'],
            ['cpf 12345678909', 'cpf [number]'],
            ['token=abc123 ok', 'token=[filtered] ok'],
            ['Authorization failed: Bearer eyJhbGci.x.y', 'Authorization failed: Bearer [filtered]'],
            ['Order 1234 not found', 'Order 1234 not found'],
        ];
    }
}

class FailingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('job broke');
    }
}
