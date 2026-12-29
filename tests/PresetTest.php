<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\CommandSensor;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\IntegrationTestJob;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\ThrowingJob;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RuntimeException;
use Throwable;

class PresetTest extends TestCase
{
    private const STRICT_EXCLUDED = [
        'user_id', 'ip', 'user_agent', 'referer', 'referrer', 'url', 'path', 'query_string', 'route_params',
        'redirect_to', 'headers', 'content_type', 'exception_context', 'error_message', 'from', 'to',
        'email', 'name', 'user.id', 'client.address', 'user_agent.original', 'url.full', 'url.path', 'url.query',
        'exception.message',
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $config = $app['config'];

        foreach (['requests', 'exceptions', 'jobs', 'commands', 'schedule', 'outgoing_http', 'client'] as $section) {
            $config->set('observability-log.'.$section.'.channel', 'test-observability');
        }

        $config->set('observability-log.client.collect', ['error', 'vital', 'action', 'pageview']);
        $config->set('observability-log.client.actions', ['copy']);
        $config->set('observability-log.capture_headers', true);
        $config->set('observability-log.outgoing_http.capture_query_string', true);
        $config->set('observability-log.db_slow_query_threshold', 0);
        $config->set('observability-log.fields.enforce', true);

        $config->set('logging.default', 'test-default');
        $config->set('logging.channels.test-observability', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $config->set('logging.channels.test-default', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $config->set('queue.default', 'sync');
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(RequestSensor::class)->group(function ($router) {
            $router->get('/users/{id}/posts/{post}', fn () => response()->json(DB::table('users')->get()))->name('posts.show');
            $router->get('/away', fn () => redirect('/elsewhere'));
            $router->get('/error', function () {
                throw new RuntimeException('outer', 0, new class('inner') extends RuntimeException
                {
                    public function context(): array
                    {
                        return ['email' => 'a@example.com'];
                    }
                });
            });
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

        DB::table('users')->insert(['name' => 'Alice']);
    }

    public function test_no_sensor_emits_a_field_outside_the_standard_list(): void
    {
        config(['observability-log.fields.preset' => 'standard', 'observability-log.fields.unlisted' => 'throw']);

        $this->exercise();

        $this->assertNoInternalErrors();
        $this->assertEveryKindWritten();

        foreach ($this->records() as $record) {
            $kind = FieldList::kindFor($record->message);
            $allowed = $this->topLevel(array_merge(FieldList::ALWAYS, Standard::lists()[$kind]));

            foreach (array_keys($record->context) as $key) {
                $this->assertContains($key, $allowed, "{$record->message} carried {$key}");
            }

            $this->assertArrayNotHasKey('headers', $record->context);
            $this->assertArrayNotHasKey('route_params', $record->context);
            $this->assertArrayNotHasKey('exception_context', $record->context);

            foreach ($record->context['previous'] ?? [] as $previous) {
                $this->assertArrayNotHasKey('context', $previous);
            }

            if (is_array($record->context['trace'] ?? null)) {
                foreach ($record->context['trace'] as $frame) {
                    $this->assertArrayNotHasKey('args', $frame);
                }
            }
        }
    }

    public function test_the_standard_list_holds_under_otel_naming(): void
    {
        config([
            'observability-log.fields.preset' => 'standard',
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.naming' => 'otel',
        ]);

        $this->exercise();

        $this->assertNoInternalErrors();
        $this->assertEveryKindWritten();

        $request = $this->recordWithMessage('http.request');
        $this->assertSame('/users/{id}/posts/{post}', $request->context['http.route']);
        $this->assertSame('posts.show', $request->context['laravel.route.name']);

        $attempt = $this->recordsWithMessage('job.attempt');
        $failed = array_values(array_filter($attempt, fn (LogRecord $record) => $record->context['status'] === 'failed'));
        $this->assertSame('boom from job', $failed[0]->context['exception.message']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['legacy', ['url', 'path']])]
    #[\PHPUnit\Framework\Attributes\TestWith(['otel', ['url.full', 'url.path', 'url', 'path']])]
    public function test_standard_output_holds_no_url_or_path(string $naming, array $absent): void
    {
        config([
            'observability-log.fields.preset' => 'standard',
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.naming' => $naming,
        ]);

        $this->exercise();
        $this->assertNoInternalErrors();
        $this->assertEveryKindWritten();

        foreach ($this->records() as $record) {
            foreach ($absent as $field) {
                $this->assertArrayNotHasKey($field, $record->context, "{$record->message} carried {$field}");
            }
        }

        $request = $this->recordWithMessage('http.request');
        $this->assertSame('/users/{id}/posts/{post}', $request->context[$naming === 'otel' ? 'http.route' : 'route_pattern']);
        $this->assertSame('posts.show', $request->context[$naming === 'otel' ? 'laravel.route.name' : 'route']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['legacy', 'url'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['otel', 'url.full'])]
    public function test_add_restores_the_url_on_one_line_only(string $naming, string $field): void
    {
        config([
            'observability-log.fields.preset' => 'standard',
            'observability-log.fields.add' => ['http.request' => ['url']],
            'observability-log.naming' => $naming,
        ]);

        $this->exercise();

        $this->assertSame('http://localhost/users/42/posts/7?q=1', $this->recordWithMessage('http.request')->context[$field]);

        foreach (['error.exception', 'http.outgoing', 'client.pageview'] as $message) {
            $this->assertArrayNotHasKey($field, $this->recordWithMessage($message)->context);
        }
    }

    public function test_strict_output_holds_none_of_the_excluded_fields(): void
    {
        config(['observability-log.fields.preset' => 'strict']);

        Context::add('trace_id', 'abc');
        Context::add('email', 'a@example.com');
        RequestSensor::extend(fn ($request, $response, array $entry) => $entry + ['email' => 'a@example.com']);
        JobSensor::extend(fn ($event, array $entry) => $entry + ['name' => 'Ann']);

        $this->exercise();

        $this->assertNoInternalErrors();
        $this->assertEveryKindWritten();

        foreach ($this->records() as $record) {
            foreach (self::STRICT_EXCLUDED as $field) {
                $this->assertArrayNotHasKey($field, $record->context, "{$record->message} carried {$field}");
            }

            $this->assertSame(['trace_id' => 'abc'], $record->extra);

            if ($record->message === 'error.exception') {
                $this->assertArrayNotHasKey('message', $record->context);
            }

            foreach ($record->context['previous'] ?? [] as $previous) {
                $this->assertSame(['class'], array_keys($previous));
            }

            if (is_array($record->context['exception'] ?? null)) {
                $this->assertArrayNotHasKey('message', $record->context['exception']);
            }

            foreach ($record->context['db_slow_queries'] ?? [] as $query) {
                $this->assertArrayNotHasKey('sql', $query);
            }
        }

        $outgoing = $this->recordsWithMessage('http.outgoing');
        foreach ($outgoing as $record) {
            $this->assertEmpty(array_diff(array_keys($record->context), ['method', 'host', 'status', 'response_size', 'duration_ms', 'trace_id']));
        }
    }

    public function test_strict_throws_only_on_fields_the_package_does_not_emit(): void
    {
        config(['observability-log.fields.preset' => 'strict', 'observability-log.fields.unlisted' => 'throw']);

        $this->exercise();
        $this->assertNoInternalErrors();

        RequestSensor::extend(fn ($request, $response, array $entry) => $entry + ['email' => 'a@example.com']);

        $this->withoutExceptionHandling();
        $this->expectException(UnlistedField::class);
        $this->expectExceptionMessage('Fields not on the list for "http.request": email');

        $this->get('/users/42/posts/7');
    }

    private function exercise(): void
    {
        $this->get('/users/42/posts/7?q=1', ['Referer' => 'https://example.com/from', 'User-Agent' => 'test-agent'])->assertOk();
        $this->get('/away')->assertRedirect();
        $this->get('/error')->assertStatus(500);

        config(['observability-log.exceptions.trace_args' => true]);
        app(ExceptionHandler::class)->report(new RuntimeException('with args'));
        config(['observability-log.exceptions.trace_args' => false]);

        Event::dispatch(new JobQueued('redis', 'default', 'job-77', new \stdClass, '{}', 5));
        Queue::push(new IntegrationTestJob(runQuery: true));

        try {
            Queue::push(new ThrowingJob);
        } catch (Throwable) {
        }

        $this->app[ConsoleKernel::class]->rerouteSymfonyCommandEvents();
        $this->artisan('list')->assertSuccessful();

        $task = new ScheduledEvent(new CacheEventMutex(app('cache')), 'php artisan inspire');
        $task->expression = '0 12 * * *';
        $task->timezone = 'Europe/London';
        ScheduledTaskSensor::recordStarting(new ScheduledTaskStarting($task));
        DB::table('users')->count();
        $task->exitCode = 0;
        ScheduledTaskSensor::recordFinished(new ScheduledTaskFinished($task, 0.1));

        $failing = new ScheduledEvent(new CacheEventMutex(app('cache')), 'php artisan fail');
        ScheduledTaskSensor::recordStarting(new ScheduledTaskStarting($failing));
        ScheduledTaskSensor::recordFailed(new ScheduledTaskFailed($failing, new RuntimeException('task failed')));

        Http::fake(['*' => Http::response('ok', 200)]);
        Http::withHeaders(['X-Api-Key' => 'secret'])->get('https://api.example.com/v1/things?key=secret');

        $failedRequest = new ClientRequest(new PsrRequest('GET', 'https://down.example.com/v1?key=secret'));
        Event::dispatch(new RequestSending($failedRequest));
        Event::dispatch(new ConnectionFailed($failedRequest, new ConnectionException('refused')));

        $browser = Request::create('/_observability', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '203.0.113.9']);
        $page = ['url' => 'https://example.test/week/12?x=1', 'referrer' => 'https://example.test/', 'page_id' => 'p1', 'viewport' => ['w' => 390, 'h' => 844]];
        ClientSensor::record($browser, $page + ['kind' => 'error', 'message' => 'boom', 'type' => 'TypeError', 'source' => 'https://example.test/app.js', 'line' => 1, 'col' => 2, 'stack' => 'at foo', 'handled' => false]);
        ClientSensor::record($browser, $page + ['kind' => 'vital', 'name' => 'LCP', 'value' => 1200, 'rating' => 'good']);
        ClientSensor::record($browser, $page + ['kind' => 'action', 'name' => 'copy', 'props' => ['button' => 'share']]);
        ClientSensor::record($browser, $page + ['kind' => 'pageview', 'from' => '/a', 'to' => '/b', 'nav_type' => 'spa']);
    }

    /**
     * @param  list<string>  $list
     * @return list<string>
     */
    private function topLevel(array $list): array
    {
        return array_values(array_unique(array_map(fn (string $field) => explode('.', $field)[0], $list)));
    }

    private function assertEveryKindWritten(): void
    {
        $kinds = array_unique(array_map(fn (LogRecord $record) => FieldList::kindFor($record->message), $this->records()));
        sort($kinds);

        $expected = array_keys(Standard::lists());
        sort($expected);

        $this->assertSame($expected, $kinds);
    }

    private function assertNoInternalErrors(): void
    {
        $this->assertSame([], array_map(fn (LogRecord $record) => $record->message, $this->internalErrors()));
    }

    /** @return list<LogRecord> */
    private function internalErrors(): array
    {
        $handler = app('log')->channel('test-default')->getLogger()->getHandlers()[0];

        return array_values(array_filter($handler->getRecords(), fn (LogRecord $record) => str_starts_with($record->message, '[')));
    }

    /** @return list<LogRecord> */
    private function records(): array
    {
        return app('log')->channel('test-observability')->getLogger()->getHandlers()[0]->getRecords();
    }

    /** @return list<LogRecord> */
    private function recordsWithMessage(string $message): array
    {
        return array_values(array_filter($this->records(), fn (LogRecord $record) => $record->message === $message));
    }

    private function recordWithMessage(string $message): LogRecord
    {
        return $this->recordsWithMessage($message)[0];
    }
}
