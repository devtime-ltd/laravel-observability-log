<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\LogRecordEncoder;
use DevtimeLtd\LaravelObservabilityLog\Export\Warnings;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportSpoolFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;

uses(ExportSpoolFiles::class);

const COLLECTOR_MAX_BODY_BYTES = 1024 * 1024;

function collectorEndpoint(): string
{
    return rtrim(getenv('OTLP_COLLECTOR_URL'), '/').'/v1/logs';
}

/** @return list<array<string, mixed>> the requests the collector wrote for this test's service */
function collectorRequests(int $records): array
{
    $service = ['key' => 'service.name', 'value' => ['stringValue' => config('observability-log.service.name')]];
    $deadline = microtime(true) + 10;

    do {
        $requests = [];

        foreach (@file(getenv('OTLP_COLLECTOR_OUTPUT')) ?: [] as $line) {
            $request = json_decode($line, true);

            if (in_array($service, $request['resourceLogs'][0]['resource']['attributes'] ?? [], true)) {
                $requests[] = $request;
            }
        }

        if (count(collectorRecords($requests)) >= $records) {
            return $requests;
        }

        usleep(50_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException(sprintf('The collector wrote %d of %d records.', count(collectorRecords($requests)), $records));
}

/** @return list<array<string, mixed>> */
function collectorRecords(array $requests): array
{
    $records = [];

    foreach ($requests as $request) {
        foreach ($request['resourceLogs'] as $resource) {
            foreach ($resource['scopeLogs'] as $scope) {
                array_push($records, ...$scope['logRecords']);
            }
        }
    }

    return $records;
}

beforeEach(function () {
    if (! getenv('OTLP_COLLECTOR_URL') || ! getenv('OTLP_COLLECTOR_OUTPUT')) {
        $this->markTestSkipped('Needs a running collector: set OTLP_COLLECTOR_URL to its address and OTLP_COLLECTOR_OUTPUT to the file it writes.');
    }

    DenyRules::flush();
    Warnings::flush();
    Context::flush();

    foreach ([RequestSensor::class, ExceptionSensor::class, ClientSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
    }

    $this->startSpool();

    config([
        'logging.default' => 'null',
        'logging.channels.null' => ['driver' => 'monolog', 'handler' => NullHandler::class],
        'logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => collectorEndpoint()],
        'logging.channels.spooled' => [
            'driver' => ExportHandler::DRIVER,
            'endpoint' => collectorEndpoint(),
            'transport' => 'spool',
            'spool_path' => $this->spoolDirectory,
        ],
        'observability-log.channel' => 'export',
        'observability-log.naming' => 'otel',
        'observability-log.trace' => ['mint' => true, 'accept' => ['traceparent']],
        'observability-log.service' => [
            'name' => 'shop-'.bin2hex(random_bytes(8)),
            'version' => '1.4.2',
            'environment' => 'testing',
            'instance_id' => 'instance-1',
        ],
    ]);
});

afterEach(function () {
    if (! isset($this->spoolDirectory)) {
        return;
    }

    RequestSensor::extend(null);
    Context::flush();
    $this->endSpool();
});

it('receives a request line and an exception line as they were sent', function () {
    $traceId = bin2hex(random_bytes(16));
    $sent = new TestHandler;
    Log::channel('export')->getLogger()->pushHandler($sent);
    RequestSensor::extend(fn ($request, $response, array $entry) => $entry + [
        'basket_total' => 12.5,
        'is_trade' => true,
        'tags' => ['new', 'gift'],
        'items' => [['sku' => 'A1', 'quantity' => 2]],
    ]);
    Route::get('/orders/{order}', fn () => throw new RuntimeException('no stock'))->middleware(RequestSensor::class);

    $this->withHeader('traceparent', "00-{$traceId}-00f067aa0ba902b7-01")->get('/orders/7?page=2')->assertStatus(500);
    ExportHandler::flushAll();

    $requests = collectorRequests(records: 2);
    $records = collectorRecords($requests);
    $lines = array_column($records, null, 'eventName');
    $encoded = array_map(LogRecordEncoder::record(...), $sent->getRecords());

    expect($requests)->toHaveCount(1)
        ->and($requests[0]['resourceLogs'])->toHaveCount(1)
        ->and($requests[0]['resourceLogs'][0]['scopeLogs'])->toHaveCount(1)
        ->and($records)->toEqual(json_decode(json_encode($encoded), true))
        ->and(array_keys($lines))->toEqualCanonicalizing(['http.request', 'error.exception']);

    $entry = $requests[0]['resourceLogs'][0];

    expect(array_column($entry['resource']['attributes'], 'value', 'key'))->toEqualCanonicalizing([
        'service.name' => ['stringValue' => config('observability-log.service.name')],
        'service.version' => ['stringValue' => '1.4.2'],
        'deployment.environment.name' => ['stringValue' => 'testing'],
        'service.instance.id' => ['stringValue' => 'instance-1'],
    ])
        ->and($entry['schemaUrl'])->toBe(LogRecordEncoder::SCHEMA_URL)
        ->and($entry['scopeLogs'][0]['schemaUrl'])->toBe(LogRecordEncoder::SCHEMA_URL)
        ->and($entry['scopeLogs'][0]['scope'])->toBe([
            'name' => 'devtime-ltd/laravel-observability-log',
            'version' => LogRecordEncoder::scopeVersion(),
        ]);

    foreach ($lines as $name => $line) {
        expect($line)->toMatchArray([
            'severityNumber' => 17,
            'severityText' => 'ERROR',
            'body' => ['stringValue' => $name],
            'traceId' => $traceId,
            'flags' => 1,
        ])
            ->and($line['spanId'])->toMatch('/\A(?!0{16})[0-9a-f]{16}\z/')
            ->and($line['timeUnixNano'])->toMatch('/\A\d{19}\z/')->toBe($line['observedTimeUnixNano']);
    }

    expect($lines['http.request']['spanId'])->toBe($lines['error.exception']['spanId'])
        ->and(array_column($lines['http.request']['attributes'], 'value', 'key'))->toMatchArray([
            'http.request.method' => ['stringValue' => 'GET'],
            'http.route' => ['stringValue' => '/orders/{order}'],
            'http.response.status_code' => ['intValue' => '500'],
            'url.query' => ['stringValue' => 'page=2'],
            'parent_span_id' => ['stringValue' => '00f067aa0ba902b7'],
            'basket_total' => ['doubleValue' => 12.5],
            'is_trade' => ['boolValue' => true],
            'tags' => ['arrayValue' => ['values' => [['stringValue' => 'new'], ['stringValue' => 'gift']]]],
            'items' => ['arrayValue' => ['values' => [['kvlistValue' => ['values' => [
                ['key' => 'sku', 'value' => ['stringValue' => 'A1']],
                ['key' => 'quantity', 'value' => ['intValue' => '2']],
            ]]]]]],
        ])
        ->and(array_column($lines['error.exception']['attributes'], 'value', 'key'))->toMatchArray([
            'exception.type' => ['stringValue' => 'RuntimeException'],
            'exception.message' => ['stringValue' => 'no stock'],
        ])->toHaveKey('exception.stacktrace')
        ->and($this->warnings())->toBe('');
});

it('receives a browser error under the names of a server exception', function () {
    config(['observability-log.client.channel' => 'export']);

    ClientSensor::record(Request::create('/_observability', 'POST'), [
        'kind' => 'error',
        'message' => 'no stock',
        'type' => 'TypeError',
        'stack' => "TypeError: no stock\n    at f (https://shop.test/a.js:1:2)",
        'url' => 'https://shop.test/orders/7',
    ]);
    ExportHandler::flushAll();

    $record = collectorRecords(collectorRequests(records: 1))[0];
    $attributes = array_column($record['attributes'], 'value', 'key');

    expect($record['eventName'])->toBe('client.error')
        ->and($attributes)->toMatchArray([
            'exception.type' => ['stringValue' => 'TypeError'],
            'exception.message' => ['stringValue' => 'no stock'],
            'exception.stacktrace' => ['stringValue' => "TypeError: no stock\n    at f (https://shop.test/a.js:1:2)"],
            'url.full' => ['stringValue' => 'https://shop.test/orders/7'],
            'url.path' => ['stringValue' => '/orders/7'],
        ])
        ->and($attributes)->not->toHaveKey('exception');
});

it('receives the same records from direct and spool transports', function () {
    config([
        'logging.channels.both' => ['driver' => 'stack', 'channels' => ['export', 'spooled']],
        'observability-log.channel' => 'both',
    ]);
    Route::get('/orders/{order}', fn () => throw new RuntimeException('no stock'))->middleware(RequestSensor::class);

    $this->get('/orders/7?page=2')->assertStatus(500);
    Log::channel('both')->warning('Stock is "low" in the café', [
        'basket_total' => 12.0,
        'items' => [['sku' => 'A1', 'quantity' => 2]],
        'empty' => [],
    ]);
    ExportHandler::flushAll();

    $direct = collectorRequests(records: 3);

    expect($direct)->toHaveCount(1)
        ->and(collectorRecords($direct))->toHaveCount(3)
        ->and($this->spoolFiles())->toBe(['spooled.ndjson']);

    $this->artisan('observability-log:export', ['channel' => 'spooled'])
        ->expectsOutput('[spooled] sent: 3')
        ->assertSuccessful();

    $requests = collectorRequests(records: 6);

    expect($requests)->toHaveCount(2)
        ->and($requests[1])->toBe($direct[0])
        ->and($this->spoolFiles())->toBe([])
        ->and($this->warnings())->toBe('');
});

it('accepts a request with either compression', function (string $compression) {
    config(['logging.channels.export.compression' => $compression]);

    Log::channel('export')->info('orders.placed', ['note' => 'café']);
    ExportHandler::flushAll();

    [$record] = collectorRecords(collectorRequests(records: 1));

    expect($record['body'])->toBe(['stringValue' => 'orders.placed'])
        ->and($record['attributes'])->toBe([['key' => 'note', 'value' => ['stringValue' => 'café']]])
        ->and($this->warnings())->toBe('');
})->with(['gzip', 'none']);

it('receives two spool lines with different services as two resources', function () {
    $services = [config('observability-log.service.name'), 'warehouse'];

    foreach ($services as $service) {
        Log::channel('spooled')->info('orders.placed', ['service.name' => $service, 'sent_by' => $service]);
    }

    ExportHandler::flushAll();

    expect(file($this->spoolDirectory.'/spooled.ndjson'))->toHaveCount(2);

    $this->artisan('observability-log:export', ['channel' => 'spooled'])
        ->expectsOutput('[spooled] sent: 2')
        ->assertSuccessful();

    $requests = collectorRequests(records: 2);

    expect($requests)->toHaveCount(1)
        ->and($requests[0]['resourceLogs'])->toHaveCount(2);

    foreach ($services as $index => $service) {
        $resource = $requests[0]['resourceLogs'][$index];
        $records = $resource['scopeLogs'][0]['logRecords'];

        expect(array_column($resource['resource']['attributes'], 'value', 'key'))->toHaveKey('service.name', ['stringValue' => $service])
            ->and($records)->toHaveCount(1)
            ->and($records[0]['attributes'])->toBe([['key' => 'sent_by', 'value' => ['stringValue' => $service]]]);
    }

    expect($this->warnings())->toBe('');
});

it('receives every record of a 1,000 record request', function () {
    foreach (range(1, 1000) as $number) {
        Log::channel('export')->info('orders.placed', ['number' => $number]);
    }

    $requests = collectorRequests(records: 1000);
    $numbers = array_map(
        static fn (array $record) => (int) array_column($record['attributes'], 'value', 'key')['number']['intValue'],
        collectorRecords($requests),
    );

    expect($requests)->toHaveCount(1)
        ->and($numbers)->toBe(range(1, 1000))
        ->and($this->warnings())->toBe('');
});

it('refuses an oversized body, which is dropped as final', function (string $compression) {
    config(['logging.channels.export.compression' => $compression]);
    $text = str_repeat('x', COLLECTOR_MAX_BODY_BYTES);

    Log::channel('export')->info('orders.oversized', ['text' => $text]);
    ExportHandler::flushAll();
    Log::channel('export')->info('orders.placed');
    ExportHandler::flushAll();

    $reply = (new Client(collectorEndpoint(), compression: $compression))->send(json_encode(['resourceLogs' => [
        LogRecordEncoder::resourceLogs(['service.name' => $text], []),
    ]]));

    expect(array_column(collectorRecords(collectorRequests(records: 1)), 'eventName'))->toBe(['orders.placed'])
        ->and($this->warnings())->toContain('1 lines were dropped, because the reply was HTTP 400 (http: request body too large).')
        ->and($reply->status)->toBe(400)
        ->and($reply->isFinal())->toBeTrue();
})->with(['gzip', 'none']);

it('writes a denied value nowhere', function (array $rules) {
    $forbidden = 'forbidden-'.bin2hex(random_bytes(8));
    config([
        ...$rules,
        'observability-log.service.version' => null,
        'observability-log.export.resource_attributes' => ['service.version' => $forbidden],
    ]);
    Context::add('secret_code', $forbidden);
    RequestSensor::extend(fn ($request, $response, array $entry) => $entry + ['secret_code' => $forbidden, 'kept' => 'kept-text']);
    Route::get('/orders', fn () => 'ok')->middleware(RequestSensor::class);

    $this->get('/orders')->assertOk();
    Log::channel('export')->info('orders.placed', ['secret_code' => $forbidden, 'kept' => 'kept-text']);
    ExportHandler::flushAll();

    $records = collectorRecords(collectorRequests(records: 2));

    expect(array_column($records, 'eventName'))->toBe(['http.request', 'orders.placed'])
        ->and(array_column($records[0]['attributes'], 'value', 'key'))->toHaveKey('kept')
        ->and(array_column($records[1]['attributes'], 'value', 'key'))->toBe(['kept' => ['stringValue' => 'kept-text']])
        ->and(str_contains(file_get_contents(getenv('OTLP_COLLECTOR_OUTPUT')), $forbidden))->toBeFalse();
})->with([
    'denied name' => [['observability-log.fields.never.fields' => ['secret_code', 'service.version']]],
    'denied value' => [['observability-log.fields.never.values' => ['/\Aforbidden-/']]],
]);
