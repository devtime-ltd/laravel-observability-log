<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\CommandSensor;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\Jobs\Heartbeat;
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\IntegrationTestJob;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RuntimeException;

class EverythingOnTest extends TestCase
{
    private const SESSION = 'session_0123456789abcdefghijklmnop';

    private const PSEUDONYM = 'pseudonym_abcdefghijklmnop0123456789';

    private const SEND_ID = 'send_abcdefghijklmnopqrstuvwxyz';

    private const TRACE_ID_SHAPE = '/\A[0-9a-f]{32}\z/';

    private const SPAN_ID_SHAPE = '/\A(?!0{16})[0-9a-f]{16}\z/';

    private const STARTED_AT_SHAPE = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/';

    private const SERVICE = [
        'service.name' => 'shop',
        'service.version' => '1.4.2',
        'deployment.environment.name' => 'testing',
    ];

    private const UNIT_KINDS = ['http.request', 'http.outgoing', 'job.attempt'];

    protected function defineEnvironment($app): void
    {
        $config = $app['config'];

        $config->set('observability-log.channel', 'test-observability');
        $config->set('observability-log.trace.mint', true);
        $config->set('observability-log.naming', 'otel');
        $config->set('observability-log.service', ['name' => 'shop', 'version' => '1.4.2', 'environment' => 'testing']);
        $config->set('observability-log.identity', [
            'session_id' => '/\Asession_[0-9a-z]{26}\z/',
            'pseudonym_id' => '/\Apseudonym_[0-9a-z]{26}\z/',
        ]);
        $config->set('observability-log.fields', [
            'enforce' => true,
            'preset' => 'strict',
            'lines' => ['flow.send.sent' => ['flow', 'step', 'send_id']],
            'always' => [],
            'unlisted' => 'throw',
            'shapes' => ['send_id' => '/\Asend_[0-9a-z]{26}\z/'],
            'never' => ['fields' => ['due_date'], 'values' => ['/\A\d{4}-\d{2}\z/']],
        ]);
        $config->set('observability-log.alerts.names', ['flow.send.bounced' => ['provider', 'count']]);

        $config->set('logging.default', 'test-default');
        $config->set('logging.channels.test-observability', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $config->set('logging.channels.test-default', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $config->set('queue.default', 'database');
        $config->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(RequestSensor::class)->group(function ($router) {
            $router->get('/clubs/{club}/send', fn () => self::send(false));
            $router->get('/clubs/{club}/send-and-note', fn () => self::send(true));

            $router->get('/clubs/{club}/first', function () {
                Log::channel('test-observability')->info('club.viewed', ['club' => 'club_x', 'due_date' => '2027-05-14']);

                return response()->json(['trace' => TraceContext::traceId()]);
            });

            $router->get('/clubs/{club}/emit', function () {
                ObservabilityLog::emit('flow.send.sent', ['flow' => 'flow_a', 'step' => 'step_b', 'send_id' => self::SEND_ID]);

                return response()->json(['span' => TraceContext::spanId(), 'trace' => TraceContext::traceId()]);
            });

            $router->get('/clubs/{club}/fail', function () {
                throw new RuntimeException('due 2027-05-14 for ann@example.com');
            });

            $router->get('/plain', fn () => 'plain');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([RequestSensor::class, ExceptionSensor::class, JobSensor::class, CommandSensor::class, ScheduledTaskSensor::class, OutgoingHttpSensor::class, ClientSensor::class] as $sensor) {
            $sensor::using(null);
            $sensor::extend(null);
            $sensor::message(null);
        }

        foreach ([JobSensor::class, CommandSensor::class, ScheduledTaskSensor::class, OutgoingHttpSensor::class] as $sensor) {
            $this->app->forgetInstance($sensor);
        }

        Context::flush();

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
        });

        Schema::create('jobs', function ($table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        DB::table('users')->insert(['name' => 'Alice']);

        Http::fake(['*' => Http::response('ok', 200)]);
    }

    public function test_one_request_with_a_job_and_an_outgoing_call_forms_one_trace(): void
    {
        $this->withoutExceptionHandling();

        $seen = $this->get('/clubs/club_x/send')->assertOk()->json();
        $this->runQueuedJob();

        $this->assertNoInternalErrors();
        $this->assertSame([], $this->recordsWithMessage('error.exception'));

        $request = $this->entry('http.request');
        $queued = $this->entry('job.queued');
        $outgoing = $this->entry('http.outgoing');
        $attempt = $this->entry('job.attempt');

        $this->assertMatchesRegularExpression(self::TRACE_ID_SHAPE, $request['trace_id']);
        $this->assertSame($seen['trace'], $request['trace_id']);

        foreach ([$queued, $outgoing, $attempt] as $entry) {
            $this->assertSame($request['trace_id'], $entry['trace_id']);
        }

        $this->assertSame($seen['span'], $request['span_id']);
        $this->assertArrayNotHasKey('parent_span_id', $request);
        $this->assertSame($request['span_id'], $outgoing['parent_span_id']);
        $this->assertSame($request['span_id'], $attempt['parent_span_id']);
        $this->assertSame($request['span_id'], $queued['span_id']);
        $this->assertArrayNotHasKey('parent_span_id', $queued);
        $this->assertArrayNotHasKey('started_at', $queued);
        $this->assertCount(3, array_unique([$request['span_id'], $outgoing['span_id'], $attempt['span_id']]));

        foreach ([$request, $outgoing, $attempt] as $entry) {
            $this->assertMatchesRegularExpression(self::SPAN_ID_SHAPE, $entry['span_id']);
            $this->assertMatchesRegularExpression(self::STARTED_AT_SHAPE, $entry['started_at']);
        }

        $this->assertSame('processed', $attempt['status']);
        $this->assertSame(IntegrationTestJob::class, $attempt['class']);
        $this->assertSame('/clubs/{club}/send', $request['http.route']);
        $this->assertSame(200, $request['http.response.status_code']);
        $this->assertSame('api.example.com', $outgoing['server.address']);

        foreach ($this->packageRecords() as $record) {
            $kind = FieldList::kindFor($record->message);

            foreach (self::SERVICE as $key => $value) {
                $this->assertSame($value, $record->context[$key] ?? null, "{$record->message} lacks {$key}");
            }

            $this->assertSame(self::SESSION, $record->context['session_id'] ?? null, "{$record->message} lacks session_id");
            $this->assertSame(self::PSEUDONYM, $record->context['pseudonym_id'] ?? null, "{$record->message} lacks pseudonym_id");

            foreach (array_keys(Naming::map($kind)) as $legacy) {
                $this->assertArrayNotHasKey($legacy, $record->context, "{$record->message} kept the legacy {$legacy}");
            }

            $this->assertSame(in_array($kind, self::UNIT_KINDS, true), array_key_exists('started_at', $record->context), "{$record->message} started_at");
        }
    }

    public function test_context_keys_off_the_list_reach_no_line_on_the_channel_in_drop_mode(): void
    {
        config(['observability-log.fields.unlisted' => 'drop']);

        Context::add('tenant', 'acme');
        Context::add('due_date', '2027-05-14');

        $this->get('/clubs/club_x/send-and-note')->assertOk();
        $this->runQueuedJob(keepContext: true);

        $this->assertNoInternalErrors();

        $records = $this->records();
        $messages = array_map(fn (LogRecord $record) => $record->message, $records);
        sort($messages);
        $this->assertSame(['club.viewed', 'http.outgoing', 'http.request', 'job.attempt', 'job.queued'], $messages);

        foreach ($records as $record) {
            $allowed = $this->topLevel(FieldList::listFor($record->message));

            foreach ([$record->context, $record->extra] as $fields) {
                foreach (array_keys($fields) as $key) {
                    $this->assertContains($key, $allowed, "{$record->message} carried {$key}");
                }

                $this->assertArrayNotHasKey('tenant', $fields);
                $this->assertArrayNotHasKey('due_date', $fields);
            }

            $this->assertMatchesRegularExpression(self::TRACE_ID_SHAPE, $record->extra['trace_id'] ?? '', "{$record->message} lost trace_id from Context");
        }

        $handWritten = $this->recordsWithMessage('club.viewed')[0];
        $this->assertSame([], $handWritten->context);
        $this->assertSame($this->entry('http.request')['trace_id'], $handWritten->extra['trace_id']);
        $this->assertSame($this->entry('http.request')['trace_id'], $this->entry('job.attempt')['trace_id']);
    }

    public function test_a_hand_written_line_that_is_the_first_on_the_channel_is_held_to_the_list(): void
    {
        config(['observability-log.fields.unlisted' => 'drop']);

        Context::add('tenant', 'acme');

        $seen = $this->get('/clubs/club_x/first')->assertOk()->json();

        $handWritten = $this->recordsWithMessage('club.viewed')[0];

        $this->assertSame([], $handWritten->context);
        $this->assertSame(['trace_id' => $seen['trace']], $handWritten->extra);
    }

    public function test_emit_writes_a_listed_line_inside_the_current_unit_and_throws_on_a_stray_field(): void
    {
        $this->withoutExceptionHandling();

        $seen = $this->get('/clubs/club_x/emit')->assertOk()->json();

        $entry = $this->entry('flow.send.sent');

        $this->assertSame('flow_a', $entry['flow']);
        $this->assertSame('step_b', $entry['step']);
        $this->assertSame(self::SEND_ID, $entry['send_id']);
        $this->assertSame($seen['trace'], $entry['trace_id']);
        $this->assertSame($seen['span'], $entry['span_id']);
        $this->assertSame($this->entry('http.request')['span_id'], $entry['span_id']);
        $this->assertArrayNotHasKey('parent_span_id', $entry);
        $this->assertArrayNotHasKey('started_at', $entry);
        $this->assertSame([], array_diff(array_keys($entry), ['flow', 'step', 'send_id', ...FieldList::ALWAYS]));

        $this->expectException(UnlistedField::class);
        $this->expectExceptionMessage('flow.send.sent');

        ObservabilityLog::emit('flow.send.sent', ['flow' => 'flow_a', 'step' => 'step_b', 'send_id' => self::SEND_ID, 'email' => 'ann@example.com']);
    }

    public function test_alerts_heartbeats_and_the_test_alert_pass_under_enforce_and_throw(): void
    {
        config(['queue.default' => 'sync']);
        $this->app[ConsoleKernel::class]->rerouteSymfonyCommandEvents();

        ObservabilityLog::alert('flow.send.bounced', ['provider' => 'postmark', 'count' => 3]);

        $alert = $this->recordsWithMessage('flow.send.bounced')[0];
        $this->assertSame('error', $alert->level->toPsrLogLevel());
        $this->assertTrue($alert->context['alert']);
        $this->assertSame('postmark', $alert->context['provider']);
        $this->assertSame(3, $alert->context['count']);

        $this->artisan('observability-log:heartbeat', ['--queue' => true])->assertSuccessful();
        $this->artisan('observability-log:test-alert')->assertSuccessful();

        $this->assertNoInternalErrors();
        $this->assertSame([], $this->recordsWithMessage('error.exception'));

        $scheduler = $this->entry('scheduler.heartbeat');
        $queue = $this->entry('queue.heartbeat');
        $attempt = $this->entry('job.attempt');

        $this->assertIsInt($queue['wait_ms']);
        $this->assertSame(Heartbeat::class, $attempt['class']);
        $this->assertSame('processed', $attempt['status']);
        $this->assertSame($scheduler['trace_id'], $attempt['trace_id']);
        $this->assertSame($attempt['span_id'], $queue['span_id']);

        $test = $this->entry('alert.test');
        $this->assertTrue($test['alert']);

        foreach (['scheduler.heartbeat', 'queue.heartbeat', 'alert.test'] as $message) {
            $this->assertSame([], array_diff(array_keys($this->entry($message)), ['wait_ms', ...FieldList::ALWAYS]), $message);
        }

        $commands = array_column(array_map(fn (LogRecord $record) => $record->context, $this->recordsWithMessage('console.command')), 'command');
        sort($commands);
        $this->assertSame(['observability-log:heartbeat', 'observability-log:test-alert'], $commands);
    }

    public function test_a_never_value_throws_under_throw(): void
    {
        $this->expectException(ForbiddenField::class);

        ObservabilityLog::emit('flow.send.sent', ['flow' => '2027-05', 'step' => 'step_b', 'send_id' => self::SEND_ID]);
    }

    public function test_a_shape_mismatch_throws_under_throw(): void
    {
        $this->expectException(UnlistedField::class);
        $this->expectExceptionMessage('send_id');

        ObservabilityLog::emit('flow.send.sent', ['flow' => 'flow_a', 'step' => 'step_b', 'send_id' => '2027-05-14']);
    }

    public function test_a_never_value_and_a_shape_mismatch_are_dropped_under_drop(): void
    {
        config(['observability-log.fields.unlisted' => 'drop']);

        ObservabilityLog::emit('flow.send.sent', ['flow' => '2027-05', 'step' => 'step_b', 'send_id' => 'club-may']);

        $entry = $this->entry('flow.send.sent');

        $this->assertSame('step_b', $entry['step']);
        $this->assertArrayNotHasKey('flow', $entry);
        $this->assertArrayNotHasKey('send_id', $entry);
        $this->assertNoInternalErrors();
    }

    public function test_an_exception_inside_a_request_carries_its_type_but_not_its_message(): void
    {
        $this->get('/clubs/club_x/fail')->assertStatus(500);

        $this->assertNoInternalErrors();

        $request = $this->entry('http.request');
        $exception = $this->entry('error.exception');

        $this->assertSame(RuntimeException::class, $exception['exception.type']);
        $this->assertArrayNotHasKey('exception.message', $exception);
        $this->assertArrayNotHasKey('message', $exception);
        $this->assertArrayNotHasKey('class', $exception);
        $this->assertSame($request['trace_id'], $exception['trace_id']);
        $this->assertSame($request['span_id'], $exception['span_id']);
        $this->assertArrayNotHasKey('parent_span_id', $exception);
        $this->assertSame(500, $request['http.response.status_code']);

        foreach ($this->records() as $record) {
            $this->assertStringNotContainsString('ann@example.com', json_encode([$record->context, $record->extra]));
        }
    }

    public function test_with_every_new_option_at_its_default_a_request_writes_the_v0_7_0_fields(): void
    {
        config(['observability-log' => require dirname(__DIR__).'/config/observability-log.php']);
        config([
            'observability-log.channel' => 'test-plain',
            'observability-log.naming' => 'legacy',
            'logging.channels.test-plain' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ]);

        $this->get('/plain')->assertOk();

        $handler = app('log')->channel('test-plain')->getLogger()->getHandlers()[0];
        $records = $handler->getRecords();
        $this->assertCount(1, $records);

        $this->assertSame([
            'method', 'url', 'scheme', 'host', 'path', 'route', 'status', 'content_type', 'response_size',
            'user_id', 'ip', 'user_agent', 'referer', 'action',
            'duration_ms', 'memory_peak_mb', 'db_query_count', 'db_query_total_ms',
        ], array_keys($records[0]->context));
        $this->assertSame([], $records[0]->extra);
        $this->assertFalse(Context::has('trace_id'));

        $this->expectException(LogicException::class);
        $handler->popProcessor();
    }

    private static function send(bool $note): JsonResponse
    {
        ObservabilityLog::identify(self::SESSION, self::PSEUDONYM);

        Queue::push(new IntegrationTestJob(runQuery: true));
        Http::get('https://api.example.com/v1/sends?club=club_x');

        if ($note) {
            Log::channel('test-observability')->info('club.viewed', ['club' => 'club_x', 'due_date' => '2027-05-14']);
        }

        return response()->json(['span' => TraceContext::spanId(), 'trace' => TraceContext::traceId()]);
    }

    private function runQueuedJob(bool $keepContext = false): void
    {
        if (! $keepContext) {
            Context::flush();
        }

        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstances();

        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions);
    }

    /**
     * @param  list<string>  $list
     * @return list<string>
     */
    private function topLevel(array $list): array
    {
        $top = [];

        foreach ($list as $field) {
            $top[] = $field;
            $top[] = explode('.', $field)[0];
        }

        return array_values(array_unique($top));
    }

    private function assertNoInternalErrors(): void
    {
        $handler = app('log')->channel('test-default')->getLogger()->getHandlers()[0];

        $internal = array_filter($handler->getRecords(), fn (LogRecord $record) => str_starts_with($record->message, '['));

        $this->assertSame([], array_map(fn (LogRecord $record) => $record->message, array_values($internal)));
    }

    /** @return list<LogRecord> */
    private function records(): array
    {
        return app('log')->channel('test-observability')->getLogger()->getHandlers()[0]->getRecords();
    }

    /** @return list<LogRecord> */
    private function packageRecords(): array
    {
        return array_values(array_filter($this->records(), fn (LogRecord $record) => FieldList::kindFor($record->message) !== null));
    }

    /** @return list<LogRecord> */
    private function recordsWithMessage(string $message): array
    {
        return array_values(array_filter($this->records(), fn (LogRecord $record) => $record->message === $message));
    }

    /** @return array<string, mixed> */
    private function entry(string $message): array
    {
        $records = $this->recordsWithMessage($message);
        $this->assertCount(1, $records, "expected one {$message} line");

        return $records[0]->context;
    }
}
