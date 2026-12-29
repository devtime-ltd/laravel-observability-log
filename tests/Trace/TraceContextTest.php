<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\CommandSensor;
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use DevtimeLtd\LaravelObservabilityLog\Tests\Trace\TraceProbeJob;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

const TRACE_ID_SHAPE = '/\A[0-9a-f]{12}4[0-9a-f]{3}[89ab][0-9a-f]{15}\z/';
const SPAN_ID_SHAPE = '/\A(?!0{16})[0-9a-f]{16}\z/';
const STARTED_AT_SHAPE = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/';

/** @return list<LogRecord> */
function traceRecords(?string $message = null): array
{
    $records = Log::channel('trace-test')->getLogger()->getHandlers()[0]->getRecords();

    return array_values(array_filter(
        $records,
        static fn (LogRecord $record) => $message === null || $record->message === $message
    ));
}

/** @return list<array<string, mixed>> */
function traceEntries(string $message): array
{
    return array_map(static fn (LogRecord $record) => $record->context, traceRecords($message));
}

/** @return array<string, mixed> */
function traceEntry(string $message): array
{
    $entries = traceEntries($message);
    expect($entries)->toHaveCount(1);

    return $entries[0];
}

function expectUnitShape(array $entry): void
{
    expect($entry['trace_id'])->toMatch(TRACE_ID_SHAPE)
        ->and($entry['span_id'])->toMatch(SPAN_ID_SHAPE)
        ->and($entry['started_at'])->toMatch(STARTED_AT_SHAPE);
}

function routeCommandEvents(): void
{
    $kernel = app(ConsoleKernel::class);
    $kernel->rerouteSymfonyCommandEvents();
    $kernel->setArtisan(null);
}

function traceCommand(string $name, Closure $during): void
{
    $input = new ArrayInput([]);
    CommandSensor::recordStarting(new CommandStarting($name, $input, new NullOutput));

    try {
        $during();
    } finally {
        CommandSensor::recordFinished(new CommandFinished($name, $input, new NullOutput, 0));
    }
}

beforeEach(function () {
    config([
        'logging.channels.trace-test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.trace.mint' => true,
        'observability-log.requests.channel' => 'trace-test',
        'observability-log.exceptions.channel' => 'trace-test',
        'observability-log.jobs.channel' => 'trace-test',
        'observability-log.commands.channel' => 'trace-test',
        'observability-log.schedule.channel' => 'trace-test',
        'observability-log.outgoing_http.channel' => 'trace-test',
        'queue.default' => 'sync',
    ]);

    foreach ([RequestSensor::class, JobSensor::class, CommandSensor::class, ScheduledTaskSensor::class, OutgoingHttpSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
        app()->forgetInstance($sensor);
    }

    Context::flush();
    TraceProbeJob::$seen = [];

    Route::middleware(RequestSensor::class)->group(function () {
        Route::get('/trace/hello', fn () => 'hello');
        Route::get('/trace/error', fn () => throw new RuntimeException('boom'));
    });
});

describe('ids', function () {
    it('mints a trace id that is 32 lowercase hex and a UUID v4, and a non-zero 16 hex span id', function () {
        foreach (range(1, 50) as $i) {
            expect(TraceContext::newTraceId())->toMatch(TRACE_ID_SHAPE)
                ->and(TraceContext::newSpanId())->toMatch(SPAN_ID_SHAPE);
        }
    });

    it('gives each request a new trace', function () {
        $this->get('/trace/hello')->assertOk();
        $this->get('/trace/hello')->assertOk();

        [$first, $second] = traceEntries('http.request');

        expect($first['trace_id'])->not->toBe($second['trace_id'])
            ->and($first['span_id'])->not->toBe($second['span_id']);
    });
});

describe('requests', function () {
    it('makes the request a root span that stays current after its entry is written', function () {
        $this->get('/trace/hello')->assertOk();

        $entry = traceEntry('http.request');

        expectUnitShape($entry);
        expect($entry)->not->toHaveKey('parent_span_id')
            ->and(Context::get('trace_id'))->toBe($entry['trace_id'])
            ->and(TraceContext::traceId())->toBe($entry['trace_id'])
            ->and(TraceContext::spanId())->toBe($entry['span_id']);
    });

    it('keeps the trace id in Context during the request so hand-written lines carry it', function () {
        Route::middleware(RequestSensor::class)->get('/trace/context', function () {
            return response()->json([
                'context' => Context::get('trace_id'),
                'trace' => TraceContext::traceId(),
                'span' => TraceContext::spanId(),
                'traceparent' => TraceContext::traceparent(),
            ]);
        });

        $seen = $this->get('/trace/context')->json();
        $entry = traceEntry('http.request');

        expect($seen['context'])->toBe($entry['trace_id'])
            ->and($seen['trace'])->toBe($entry['trace_id'])
            ->and($seen['span'])->toBe($entry['span_id'])
            ->and($seen['traceparent'])->toBe('00-'.$entry['trace_id'].'-'.$entry['span_id'].'-01')
            ->and(traceRecords('http.request')[0]->extra['trace_id'] ?? null)->toBe($entry['trace_id']);
    });

    it('stamps an exception inside the request with the request trace and span only', function () {
        $this->get('/trace/error')->assertStatus(500);

        $request = traceEntry('http.request');
        $exception = traceEntry('error.exception');

        expect($exception['trace_id'])->toBe($request['trace_id'])
            ->and($exception['span_id'])->toBe($request['span_id'])
            ->and($exception)->not->toHaveKey('parent_span_id')
            ->and($exception)->not->toHaveKey('started_at');
    });

    it('stamps a project line written through the pipeline with the current unit', function () {
        Route::middleware(RequestSensor::class)->get('/trace/stamp', fn () => response()->json(TraceContext::stamp('', ['flow' => 'f1'])));

        $stamped = $this->get('/trace/stamp')->json();
        $request = traceEntry('http.request');

        expect($stamped)->toBe([
            'flow' => 'f1',
            'trace_id' => $request['trace_id'],
            'span_id' => $request['span_id'],
        ]);
    });

    it('mints and keeps a trace for point lines written outside any unit', function () {
        $first = TraceContext::stamp('', []);
        $second = TraceContext::stamp('client.error', []);

        expect($first['trace_id'])->toMatch(TRACE_ID_SHAPE)
            ->and($first)->not->toHaveKey('span_id')
            ->and($second['trace_id'])->toBe($first['trace_id'])
            ->and(Context::get('trace_id'))->toBe($first['trace_id']);
    });

    it('does not overwrite ids a sensor or hook already set', function () {
        RequestSensor::extend(fn ($request, $response, array $entry) => [...$entry, 'span_id' => 'set-by-hook']);

        $this->get('/trace/hello')->assertOk();

        expect(traceEntry('http.request')['span_id'])->toBe('set-by-hook');
    });

    it('ignores the legacy trace_id headers while mint is on', function () {
        config(['observability-log.trace_id' => ['X-Request-Id']]);

        $this->get('/trace/hello', ['X-Request-Id' => 'legacy-123'])->assertOk();

        expect(traceEntry('http.request')['trace_id'])->toMatch(TRACE_ID_SHAPE);
    });

    it('ignores a legacy trace_id callable while mint is on', function () {
        config(['observability-log.trace_id' => fn () => 'from-callable']);

        $this->get('/trace/hello')->assertOk();

        expect(traceEntry('http.request')['trace_id'])->toMatch(TRACE_ID_SHAPE);
    });

    it('sets the response header to the trace id when configured', function () {
        config(['observability-log.trace.response_header' => 'X-Trace-Id']);

        $response = $this->get('/trace/hello')->assertOk();

        expect($response->headers->get('X-Trace-Id'))->toBe(traceEntry('http.request')['trace_id']);
    });

    it('sets no response header when none is configured', function () {
        $response = $this->get('/trace/hello')->assertOk();

        expect($response->headers->has('X-Trace-Id'))->toBeFalse();
    });

    it('still mints and sets the response header when the request channel is off', function () {
        config([
            'observability-log.requests.channel' => null,
            'observability-log.trace.response_header' => 'X-Trace-Id',
        ]);

        $response = $this->get('/trace/hello')->assertOk();

        expect($response->headers->get('X-Trace-Id'))->toMatch(TRACE_ID_SHAPE);
    });
});

describe('after the response', function () {
    it('keeps the request trace for terminating callbacks and the jobs they dispatch', function () {
        $seen = [];

        Route::middleware(RequestSensor::class)->get('/trace/terminating', function () use (&$seen) {
            app()->terminating(function () use (&$seen) {
                $seen = [
                    'context' => Context::get('trace_id'),
                    'span' => TraceContext::spanId(),
                    'stamped' => TraceContext::stamp('', []),
                ];
                Queue::push(new TraceProbeJob);
            });

            return 'ok';
        });

        config(['observability-log.trace.response_header' => 'X-Trace-Id']);
        $response = $this->get('/trace/terminating')->assertOk();

        $request = traceEntry('http.request');
        $attempt = traceEntry('job.attempt');

        expect($response->headers->get('X-Trace-Id'))->toBe($request['trace_id'])
            ->and($seen['context'])->toBe($request['trace_id'])
            ->and($seen['span'])->toBe($request['span_id'])
            ->and($seen['stamped'])->toBe(['trace_id' => $request['trace_id'], 'span_id' => $request['span_id']])
            ->and($attempt['trace_id'])->toBe($request['trace_id'])
            ->and($attempt['parent_span_id'])->toBe($request['span_id']);
    });

    it('keeps the request trace for a job dispatched after the response', function () {
        Route::middleware(RequestSensor::class)->get('/trace/after-response', function () {
            dispatch(new TraceProbeJob)->afterResponse();

            return 'ok';
        });

        $this->get('/trace/after-response')->assertOk();

        $request = traceEntry('http.request');
        $attempt = traceEntry('job.attempt');

        expect($attempt['trace_id'])->toBe($request['trace_id'])
            ->and($attempt['parent_span_id'])->toBe($request['span_id'])
            ->and(TraceProbeJob::$seen[0]['trace_id'])->toBe($request['trace_id']);
    });

    it('gives the next request in the same process a fresh trace and no parent', function () {
        Route::middleware(RequestSensor::class)->get('/trace/seen', fn () => response()->json([
            'context' => Context::get('trace_id'),
            'span' => TraceContext::spanId(),
        ]));

        $this->get('/trace/hello')->assertOk();
        $seen = $this->get('/trace/seen')->json();

        [$first, $second] = traceEntries('http.request');

        expectUnitShape($second);
        expect($second['trace_id'])->not->toBe($first['trace_id'])
            ->and($second)->not->toHaveKey('parent_span_id')
            ->and($seen['context'])->toBe($second['trace_id'])
            ->and($seen['span'])->toBe($second['span_id']);
    });

    it('leaks nothing into the next request once scoped instances are reset, as Octane does', function () {
        $this->get('/trace/hello')->assertOk();

        app()->forgetScopedInstances();
        Context::flush();

        $this->get('/trace/hello')->assertOk();

        [$first, $second] = traceEntries('http.request');

        expect($second['trace_id'])->not->toBe($first['trace_id'])
            ->and($second)->not->toHaveKey('parent_span_id');
    });

    it('lets a command that starts after the request begin its own trace and leave nothing behind', function () {
        $this->get('/trace/hello')->assertOk();

        traceCommand('trace:after', fn () => null);

        $request = traceEntry('http.request');
        $command = traceEntry('console.command');

        expect($command['trace_id'])->not->toBe($request['trace_id'])
            ->and($command)->not->toHaveKey('parent_span_id')
            ->and(Context::has('trace_id'))->toBeFalse()
            ->and(TraceContext::spanId())->toBeNull();
    });

    it('lets a worker job that starts after the request begin its own trace', function () {
        $this->get('/trace/hello')->assertOk();

        $job = fakeJob();
        Context::flush();
        JobSensor::recordProcessing(new JobProcessing('redis', $job));
        JobSensor::recordProcessed(new JobProcessed('redis', $job));

        expect(traceEntry('job.attempt')['trace_id'])->not->toBe(traceEntry('http.request')['trace_id'])
            ->and(traceEntry('job.attempt'))->not->toHaveKey('parent_span_id');
    });
});

describe('client beacons', function () {
    beforeEach(function () {
        ClientSensor::using(null);
        ClientSensor::extend(null);
        ClientSensor::message(null);
        config(['observability-log.client.channel' => 'trace-test']);

        Route::middleware(RequestSensor::class)->post('/trace/beacon', function () {
            ClientSensor::record(request(), request()->all());

            return 'ok';
        });
    });

    it('accepts a page trace id that is 32 lowercase hex', function () {
        $this->post('/trace/beacon', ['kind' => 'error', 'message' => 'boom', 'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736'])->assertOk();

        expect(traceEntry('client.error')['trace_id'])->toBe('4bf92f3577b34da6a3ce929d0e0e4736');
    });

    it('falls back to the beacon request trace for any other trace id', function (mixed $sent) {
        $this->post('/trace/beacon', ['kind' => 'error', 'message' => 'boom', 'trace_id' => $sent])->assertOk();

        $beacon = traceEntry('http.request');
        $client = traceEntry('client.error');

        expect($client['trace_id'])->toBe($beacon['trace_id'])
            ->and($client['span_id'])->toBe($beacon['span_id']);
    })->with([
        'free text' => 'due 2027-05-14',
        'upper case' => '4BF92F3577B34DA6A3CE929D0E0E4736',
        'all zeros' => '00000000000000000000000000000000',
        'too long' => '4bf92f3577b34da6a3ce929d0e0e47360',
        'not a string' => [['a' => 'b']],
    ]);

    it('keeps the page trace id as sent while mint is off', function () {
        config(['observability-log.trace.mint' => false]);

        $this->post('/trace/beacon', ['kind' => 'error', 'message' => 'boom', 'trace_id' => 'trace-from-the-page'])->assertOk();

        expect(traceEntry('client.error')['trace_id'])->toBe('trace-from-the-page');
    });
});

describe('incoming traceparent', function () {
    $valid = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    it('continues a valid traceparent when accept lists it', function () use ($valid) {
        config(['observability-log.trace.accept' => ['traceparent']]);

        $this->get('/trace/hello', ['traceparent' => $valid])->assertOk();

        $entry = traceEntry('http.request');

        expect($entry['trace_id'])->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($entry['parent_span_id'])->toBe('00f067aa0ba902b7')
            ->and($entry['span_id'])->toMatch(SPAN_ID_SHAPE)
            ->and($entry['span_id'])->not->toBe('00f067aa0ba902b7');
    });

    it('ignores a valid traceparent when accept does not list it', function () use ($valid) {
        $this->get('/trace/hello', ['traceparent' => $valid])->assertOk();

        $entry = traceEntry('http.request');

        expect($entry['trace_id'])->not->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($entry)->not->toHaveKey('parent_span_id');
    });

    it('ignores a malformed traceparent silently', function (string $header) {
        config(['observability-log.trace.accept' => ['traceparent']]);

        $this->get('/trace/hello', ['traceparent' => $header])->assertOk();

        $entry = traceEntry('http.request');

        expect($entry['trace_id'])->toMatch(TRACE_ID_SHAPE)
            ->and($entry['trace_id'])->not->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($entry)->not->toHaveKey('parent_span_id');
    })->with([
        'all-zero trace id' => '00-00000000000000000000000000000000-00f067aa0ba902b7-01',
        'all-zero parent id' => '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01',
        'upper case' => '00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-01',
        'version ff' => 'ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        'version 00 with extra field' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-extra',
        'short trace id' => '00-4bf92f3577b34da6a3ce929d0e0e47-00f067aa0ba902b7-01',
        'garbage' => 'not-a-traceparent',
        'empty' => '',
    ]);
});

describe('outgoing http', function () {
    it('gives each outgoing call a child span and sends traceparent only to listed hosts', function () {
        config(['observability-log.trace.propagate_to' => ['api.example.com', '*.partner.test']]);
        Http::fake();

        Route::middleware(RequestSensor::class)->get('/trace/outgoing', function () {
            Http::get('https://api.example.com/a');
            Http::get('https://deep.sub.partner.test/b');
            Http::get('https://partner.test/c');
            Http::get('https://elsewhere.test/d');
            Http::get('https://notpartner.test/e');

            return 'ok';
        });

        $this->get('/trace/outgoing')->assertOk();

        $request = traceEntry('http.request');
        $outgoing = collect(traceEntries('http.outgoing'))->keyBy('host');

        expect($outgoing)->toHaveCount(5);

        foreach ($outgoing as $entry) {
            expectUnitShape($entry);
            expect($entry['trace_id'])->toBe($request['trace_id'])
                ->and($entry['parent_span_id'])->toBe($request['span_id'])
                ->and($entry['span_id'])->not->toBe($request['span_id']);
        }

        expect($outgoing->pluck('span_id')->unique())->toHaveCount(5);

        $headers = collect(Http::recorded())->mapWithKeys(
            fn (array $pair) => [parse_url($pair[0]->url(), PHP_URL_HOST) => $pair[0]->header('traceparent')]
        );

        expect($headers['api.example.com'])->toBe(['00-'.$request['trace_id'].'-'.$outgoing['api.example.com']['span_id'].'-01'])
            ->and($headers['deep.sub.partner.test'])->toBe(['00-'.$request['trace_id'].'-'.$outgoing['deep.sub.partner.test']['span_id'].'-01'])
            ->and($headers['partner.test'])->toBe([])
            ->and($headers['elsewhere.test'])->toBe([])
            ->and($headers['notpartner.test'])->toBe([]);
    });

    it('matches propagate_to hosts case-insensitively', function () {
        config(['observability-log.trace.propagate_to' => ['API.Example.com', '*.Partner.TEST']]);

        traceCommand('trace:hosts', function () {
            expect(TraceContext::propagate(new PsrRequest('GET', 'https://api.example.com/'))->hasHeader('traceparent'))->toBeTrue()
                ->and(TraceContext::propagate(new PsrRequest('GET', 'https://x.partner.test/'))->hasHeader('traceparent'))->toBeTrue()
                ->and(TraceContext::propagate(new PsrRequest('GET', 'https://partner.test/'))->hasHeader('traceparent'))->toBeFalse();
        });
    });

    it('reads propagate_to entries written with a scheme, a port or a path', function () {
        config(['observability-log.trace.propagate_to' => ['https://api.example.com', 'internal.test:8443', '*.partner.test/']]);

        traceCommand('trace:entries', function () {
            $sent = fn (string $url) => TraceContext::propagate(new PsrRequest('GET', $url))->hasHeader('traceparent');

            expect($sent('https://api.example.com/x'))->toBeTrue()
                ->and($sent('https://internal.test:8443/x'))->toBeTrue()
                ->and($sent('https://internal.test/x'))->toBeFalse()
                ->and($sent('http://internal.test:8080/x'))->toBeFalse()
                ->and($sent('https://a.partner.test/x'))->toBeTrue();
        });
    });

    it('keeps at most 100 outgoing calls that never complete', function () {
        config(['observability-log.trace.propagate_to' => ['api.example.com']]);

        traceCommand('trace:leaky', function () {
            $requests = [];

            foreach (range(1, 150) as $i) {
                $requests[] = $request = new ClientRequest(new PsrRequest('GET', 'https://api.example.com/'.$i));
                TraceContext::startOutgoing($request);
                TraceContext::propagate($request->toPsrRequest());
            }

            $state = app(TraceContext::class);
            $leaves = (fn () => $this->leaves)->call($state);

            expect($leaves)->toHaveCount(TraceContext::MAX_PENDING)
                ->and((fn () => $this->propagated)->call($state))->toHaveCount(TraceContext::MAX_PENDING)
                ->and($leaves)->toHaveKey('outgoing:'.spl_object_hash($requests[149]->toPsrRequest()))
                ->and($leaves)->not->toHaveKey('outgoing:'.spl_object_hash($requests[0]->toPsrRequest()));
        });
    });

    it('leaves a traceparent the application set itself alone', function () {
        config(['observability-log.trace.propagate_to' => ['api.example.com']]);
        Http::fake();

        traceCommand('trace:own-header', function () {
            Http::withHeaders(['traceparent' => 'app-value'])->get('https://api.example.com/a');
        });

        expect(Http::recorded()[0][0]->header('traceparent'))->toBe(['app-value']);
    });

    it('hands the current unit back after the outgoing call ends', function () {
        Http::fake();
        $spans = [];

        traceCommand('trace:outer-http', function () use (&$spans) {
            $spans['before'] = TraceContext::spanId();
            Http::get('https://api.example.com/a');
            $spans['after'] = TraceContext::spanId();
        });

        expect($spans['after'])->toBe($spans['before'])
            ->and(traceEntry('http.outgoing')['parent_span_id'])->toBe($spans['before']);
    });

    it('closes the outgoing span on a connection failure', function () {
        Http::fake(['*' => Http::failedConnection()]);

        traceCommand('trace:failing-http', function () {
            try {
                Http::get('https://api.example.com/a');
            } catch (Throwable) {
            }
        });

        $command = traceEntry('console.command');
        $outgoing = traceEntry('http.outgoing');

        expectUnitShape($outgoing);
        expect($outgoing['parent_span_id'])->toBe($command['span_id']);
    });
});

describe('jobs', function () {
    it('runs a sync job as a child of the request and restores the request afterwards', function () {
        Route::middleware(RequestSensor::class)->get('/trace/sync-job', function () {
            Queue::push(new TraceProbeJob);

            return response()->json([
                'span' => TraceContext::spanId(),
                'trace' => Context::get('trace_id'),
                'hidden' => Context::allHidden(),
            ]);
        });

        $after = $this->get('/trace/sync-job')->json();

        $request = traceEntry('http.request');
        $attempt = traceEntry('job.attempt');

        expectUnitShape($attempt);
        expect($attempt['trace_id'])->toBe($request['trace_id'])
            ->and($attempt['parent_span_id'])->toBe($request['span_id'])
            ->and(TraceProbeJob::$seen[0]['span_id'])->toBe($attempt['span_id'])
            ->and($after['span'])->toBe($request['span_id'])
            ->and($after['trace'])->toBe($request['trace_id'])
            ->and($after['hidden'])->toBe([])
            ->and(traceRecords('http.request')[0]->extra['trace_id'])->toBe($request['trace_id'])
            ->and(traceRecords('http.request')[0]->extra)->not->toHaveKey(TraceContext::PARENT_KEY);
    });

    it('writes the parent span id as hidden context on the payload copy only', function () {
        $seen = [];

        traceCommand('trace:dispatch', function () use (&$seen) {
            $seen['span'] = TraceContext::spanId();
            $seen['trace'] = TraceContext::traceId();
            $seen['payload'] = Context::dehydrate();
            $seen['live_hidden'] = Context::allHidden();
        });

        expect(unserialize($seen['payload']['hidden'][TraceContext::PARENT_KEY]))->toBe($seen['span'])
            ->and(unserialize($seen['payload']['data']['trace_id']))->toBe($seen['trace'])
            ->and($seen['live_hidden'])->toBe([]);
    });

    it('continues the dispatcher trace in each attempt of a retried job, with the same parent', function () {
        $dispatcher = [];

        traceCommand('trace:dispatch', function () use (&$dispatcher) {
            $dispatcher = [
                'trace' => TraceContext::traceId(),
                'span' => TraceContext::spanId(),
                'payload' => Context::dehydrate(),
            ];
        });

        foreach ([1, 2] as $attempt) {
            Context::flush();
            Context::hydrate($dispatcher['payload']);
            $job = fakeJob(['attempts' => $attempt]);

            JobSensor::recordProcessing(new JobProcessing('redis', $job));
            JobSensor::recordExceptionOccurred(new JobExceptionOccurred('redis', $job, new RuntimeException('retry me')));
        }

        $attempts = traceEntries('job.attempt');

        expect($attempts)->toHaveCount(2);

        foreach ($attempts as $entry) {
            expectUnitShape($entry);
            expect($entry['trace_id'])->toBe($dispatcher['trace'])
                ->and($entry['parent_span_id'])->toBe($dispatcher['span']);
        }

        expect($attempts[0]['span_id'])->not->toBe($attempts[1]['span_id'])
            ->and($attempts[0]['attempt'])->toBe(1)
            ->and($attempts[1]['attempt'])->toBe(2);
    });

    it('keeps a worker job attempt current until the next job so its exception report carries the span', function () {
        $job = fakeJob();

        JobSensor::recordProcessing(new JobProcessing('redis', $job));
        JobSensor::recordExceptionOccurred(new JobExceptionOccurred('redis', $job, new RuntimeException('boom')));
        $stamped = TraceContext::stamp('error.exception', []);

        expect($stamped['span_id'])->toBe(traceEntry('job.attempt')['span_id']);
    });

    it('mints a new trace for a job that arrives with no trace', function () {
        $job = fakeJob();

        JobSensor::recordProcessing(new JobProcessing('redis', $job));
        JobSensor::recordProcessed(new JobProcessed('redis', $job));

        $entry = traceEntry('job.attempt');

        expectUnitShape($entry);
        expect($entry)->not->toHaveKey('parent_span_id');
    });

    it('ignores a hidden parent that arrives without a trace id', function () {
        Context::addHidden(TraceContext::PARENT_KEY, 'aaaaaaaaaaaaaaaa');
        $job = fakeJob();

        JobSensor::recordProcessing(new JobProcessing('redis', $job));
        JobSensor::recordProcessed(new JobProcessed('redis', $job));

        expect(traceEntry('job.attempt'))->not->toHaveKey('parent_span_id');
    });
});

describe('binding', function () {
    it('binds the scoped instance when the provider registers, before anything boots', function () {
        $app = new Illuminate\Foundation\Application(dirname(__DIR__, 2));
        $app->instance('config', new Illuminate\Config\Repository);

        (new DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider($app))->register();

        expect($app->bound(TraceContext::class))->toBeTrue()
            ->and($app->isShared(TraceContext::class))->toBeTrue();
    });
});

describe('queue workers', function () {
    it('resets on Looping and returns null so the worker is not paused', function () {
        traceCommand('trace:looping', function () {
            expect(TraceContext::spanId())->not->toBeNull();

            expect(Event::until(new Looping('redis', 'default')))->toBeNull()
                ->and(TraceContext::spanId())->toBeNull()
                ->and(Context::has('trace_id'))->toBeFalse();
        });
    });

    it('forgets its state with the other scoped instances', function () {
        TraceContext::startUnit('command', new stdClass);
        expect(TraceContext::spanId())->not->toBeNull();

        app()->forgetScopedInstances();

        expect(TraceContext::spanId())->toBeNull();
    });
});

describe('commands', function () {
    it('makes a nested Artisan::call a child of the outer command and hands the outer one back', function () {
        routeCommandEvents();
        $seen = [];

        Artisan::command('trace:inner', function () use (&$seen) {
            $seen['inner'] = TraceContext::spanId();
        });

        Artisan::command('trace:outer', function () use (&$seen) {
            $seen['before'] = TraceContext::spanId();
            Artisan::call('trace:inner');
            $seen['after'] = TraceContext::spanId();
        });

        Artisan::call('trace:outer');

        $commands = collect(traceEntries('console.command'))->keyBy('command');
        $outer = $commands['trace:outer'];
        $inner = $commands['trace:inner'];

        expectUnitShape($outer);
        expectUnitShape($inner);
        expect($outer)->not->toHaveKey('parent_span_id')
            ->and($inner['trace_id'])->toBe($outer['trace_id'])
            ->and($inner['parent_span_id'])->toBe($outer['span_id'])
            ->and($seen['inner'])->toBe($inner['span_id'])
            ->and($seen['before'])->toBe($outer['span_id'])
            ->and($seen['after'])->toBe($outer['span_id'])
            ->and(Context::has('trace_id'))->toBeFalse();
    });

    it('continues the trace a scheduler parent process handed down', function () {
        $traceId = TraceContext::newTraceId();
        Context::add('trace_id', $traceId);
        Context::addHidden(TraceContext::PARENT_KEY, 'aaaaaaaaaaaaaaaa');

        traceCommand('trace:child', fn () => null);

        $entry = traceEntry('console.command');

        expect($entry['trace_id'])->toBe($traceId)
            ->and($entry['parent_span_id'])->toBe('aaaaaaaaaaaaaaaa')
            ->and(Context::hasHidden(TraceContext::PARENT_KEY))->toBeFalse();
    });

    it('does not trust a trace id in Context without the hidden parent', function () {
        Context::add('trace_id', '4bf92f3577b34da6a3ce929d0e0e4736');

        traceCommand('trace:child', fn () => null);

        $entry = traceEntry('console.command');

        expect($entry['trace_id'])->not->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
            ->and($entry)->not->toHaveKey('parent_span_id')
            ->and(Context::get('trace_id'))->toBe('4bf92f3577b34da6a3ce929d0e0e4736');
    });

    it('starts traces even when the command sensor has no channel', function () {
        config(['observability-log.commands.channel' => null]);
        $seen = null;

        traceCommand('trace:quiet', function () use (&$seen) {
            $seen = TraceContext::spanId();
        });

        expect($seen)->toMatch(SPAN_ID_SHAPE);
    });
});

describe('scheduled tasks', function () {
    it('gives each closure in one schedule:run its own trace and leaves nothing behind', function () {
        $seen = [];
        routeCommandEvents();
        $schedule = app(Schedule::class);

        $schedule->call(function () use (&$seen) {
            $seen['first'] = ['trace' => TraceContext::traceId(), 'span' => TraceContext::spanId()];
        })->everyMinute()->name('first');

        $schedule->call(function () use (&$seen) {
            $seen['second'] = ['trace' => TraceContext::traceId(), 'span' => TraceContext::spanId()];
        })->everyMinute()->name('second');

        Artisan::call('schedule:run');

        $tasks = collect(traceEntries('schedule.task'))->keyBy('task');
        $run = collect(traceEntries('console.command'))->firstWhere('command', 'schedule:run');

        expect($tasks)->toHaveCount(2);

        foreach (['first', 'second'] as $name) {
            expectUnitShape($tasks[$name]);
            expect($tasks[$name])->not->toHaveKey('parent_span_id')
                ->and($tasks[$name]['trace_id'])->toBe($seen[$name]['trace'])
                ->and($tasks[$name]['span_id'])->toBe($seen[$name]['span']);
        }

        expect($tasks['first']['trace_id'])->not->toBe($tasks['second']['trace_id'])
            ->and($run['trace_id'])->not->toBe($tasks['first']['trace_id'])
            ->and($run['trace_id'])->not->toBe($tasks['second']['trace_id'])
            ->and(Context::has('trace_id'))->toBeFalse()
            ->and(TraceContext::traceId())->toBeNull()
            ->and(TraceContext::spanId())->toBeNull();
    });

    it('keeps the failed task trace on the exception report that follows', function () {
        routeCommandEvents();
        $schedule = app(Schedule::class);
        $schedule->call(fn () => throw new RuntimeException('task boom'))->everyMinute()->name('failing');
        $schedule->call(fn () => null)->everyMinute()->name('after');

        Artisan::call('schedule:run');

        $tasks = collect(traceEntries('schedule.task'))->keyBy('task');
        $exception = traceEntry('error.exception');

        expect($tasks['failing']['status'])->toBe('failed')
            ->and($exception['trace_id'])->toBe($tasks['failing']['trace_id'])
            ->and($exception['span_id'])->toBe($tasks['failing']['span_id'])
            ->and($tasks['after']['trace_id'])->not->toBe($tasks['failing']['trace_id']);
    });

    it('gives a skipped task its own trace and clears it afterwards', function () {
        routeCommandEvents();
        $schedule = app(Schedule::class);
        $schedule->call(fn () => null)->everyMinute()->name('ran');
        $schedule->call(fn () => null)->everyMinute()->name('skipped')->when(fn () => false);

        Artisan::call('schedule:run');

        $tasks = collect(traceEntries('schedule.task'))->keyBy('task');

        expectUnitShape($tasks['skipped']);
        expect($tasks['skipped']['status'])->toBe('skipped')
            ->and($tasks['skipped']['trace_id'])->not->toBe($tasks['ran']['trace_id'])
            ->and(Context::has('trace_id'))->toBeFalse();
    });
});

describe('with mint off', function () {
    beforeEach(function () {
        config([
            'observability-log.trace.mint' => false,
            'observability-log.trace.propagate_to' => ['api.example.com'],
            'observability-log.trace.response_header' => 'X-Trace-Id',
        ]);
    });

    it('adds no span fields and leaves Context alone', function () {
        Http::fake();

        Route::middleware(RequestSensor::class)->get('/trace/off', function () {
            Http::get('https://api.example.com/a');

            return response()->json([
                'context' => Context::has('trace_id'),
                'trace' => TraceContext::traceId(),
                'span' => TraceContext::spanId(),
                'traceparent' => TraceContext::traceparent(),
            ]);
        });

        $response = $this->get('/trace/off');
        $seen = $response->json();

        expect($seen)->toBe(['context' => false, 'trace' => null, 'span' => null, 'traceparent' => null])
            ->and($response->headers->has('X-Trace-Id'))->toBeFalse()
            ->and(Http::recorded()[0][0]->hasHeader('traceparent'))->toBeFalse();

        foreach (['http.request', 'http.outgoing'] as $message) {
            expect(traceEntry($message))->not->toHaveKeys(['trace_id'])
                ->and(traceEntry($message))->not->toHaveKey('span_id')
                ->and(traceEntry($message))->not->toHaveKey('parent_span_id')
                ->and(traceEntry($message))->not->toHaveKey('started_at');
        }
    });

    it('resolves nothing trace-related from the container', function () {
        Http::fake();
        routeCommandEvents();

        Route::middleware(RequestSensor::class)->get('/trace/cheap', function () {
            Http::get('https://api.example.com/a');
            Queue::push(new TraceProbeJob);

            return 'ok';
        });

        $this->get('/trace/cheap')->assertOk();
        app(Schedule::class)->call(fn () => null)->everyMinute();
        Artisan::call('schedule:run');
        Event::until(new Looping('redis', 'default'));
        TraceContext::stamp('', []);

        expect(traceEntries('job.attempt'))->toHaveCount(1)
            ->and(traceEntries('schedule.task'))->toHaveCount(1)
            ->and(app()->resolved(TraceContext::class))->toBeFalse();
    });

    it('returns entries from stamp untouched', function () {
        expect(TraceContext::stamp('http.request', ['a' => 1]))->toBe(['a' => 1])
            ->and(TraceContext::stamp('', []))->toBe([]);
    });

    it('keeps the legacy trace id behaviour', function () {
        config(['observability-log.trace_id' => ['X-Request-Id']]);

        $this->get('/trace/hello', ['X-Request-Id' => 'legacy-123'])->assertOk();

        expect(traceEntry('http.request')['trace_id'])->toBe('legacy-123');
    });

    it('puts nothing on queued payloads', function () {
        traceCommand('trace:off', function () {
            expect(Context::dehydrate())->toBeNull();
        });
    });
});
