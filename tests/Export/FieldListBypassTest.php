<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\LogRecord;

function exportBodySentBy(Closure $write): string
{
    $server = ExportStubServer::shared();
    $server->forget();

    $write();
    ExportHandler::flushAll();

    return $server->received()['body'];
}

function exportRequest(Closure $hook): void
{
    RequestSensor::extend($hook);
    Route::get('/orders', fn () => 'ok')->middleware(RequestSensor::class);
    test()->get('/orders');
}

beforeEach(function () {
    DenyRules::flush();
    Context::flush();
    RequestSensor::using(null);
    RequestSensor::extend(null);
    RequestSensor::message(null);
    $channel = ['driver' => ExportHandler::DRIVER, 'endpoint' => ExportStubServer::shared()->url(), 'compression' => 'none'];
    config([
        'logging.channels.lines' => $channel,
        'logging.channels.untapped' => $channel,
        'observability-log.channel' => 'lines',
        'observability-log.service.name' => 'shop',
    ]);
});

afterEach(function () {
    RequestSensor::extend(null);
    Context::flush();
});

afterAll(fn () => ExportStubServer::stopShared());

dataset('rules', [
    'denied name' => [['observability-log.fields.never.fields' => ['secret_code']]],
    'denied value' => [['observability-log.fields.never.values' => ['/forbidden-text/']]],
    'per-line deny' => [['observability-log.fields.never.lines' => [
        'orders.placed' => ['secret_code'],
        'http.request' => ['secret_code'],
    ]]],
    'unlisted' => [[
        'observability-log.fields.enforce' => true,
        'observability-log.fields.lines' => ['orders.placed' => ['kept'], 'http.request' => ['kept']],
    ]],
]);

it('sends no forbidden text', function (array $rules, Closure $write) {
    config($rules);

    expect(exportBodySentBy($write))
        ->toContain('kept-text')
        ->not->toContain('forbidden-text')
        ->not->toContain('secret_code');
})->with('rules')->with([
    'returned by a sensor hook' => [fn () => exportRequest(fn () => ['secret_code' => 'forbidden-text', 'kept' => 'kept-text'])],
    'added to Context by a sensor hook' => [fn () => exportRequest(function () {
        Context::add('secret_code', 'forbidden-text');

        return ['kept' => 'kept-text'];
    })],
    'through Context' => [function () {
        Context::add('secret_code', 'forbidden-text');
        Log::channel('lines')->info('orders.placed', ['kept' => 'kept-text']);
    }],
    'on a hand-written line' => [function () {
        Log::channel('lines')->info('orders.placed', ['kept' => 'kept-text', 'secret_code' => 'forbidden-text']);
    }],
    'on a channel nobody tapped' => [function () {
        Log::channel('untapped')->info('orders.placed', ['kept' => 'kept-text', 'secret_code' => 'forbidden-text']);
    }],
    'through a stack that ignores exceptions' => [function () {
        config(['logging.channels.stacked' => ['driver' => 'stack', 'channels' => ['untapped'], 'ignore_exceptions' => true]]);
        Log::channel('stacked')->info('orders.placed', ['kept' => 'kept-text', 'secret_code' => 'forbidden-text']);
    }],
    'from a processor added last' => [function () {
        $add = static fn (LogRecord $record) => $record->with(extra: $record->extra + ['secret_code' => 'forbidden-text']);
        Log::channel('lines')->getLogger()->pushProcessor($add)->getHandlers()[0]->pushProcessor($add);
        Log::channel('lines')->info('orders.placed', ['kept' => 'kept-text']);
    }],
]);

it('holds an exception to its shapes, as an object or as fields', function (array $fields, string $shape) {
    config(['observability-log.fields.shapes' => [$shape => '/\Aok\z/']]);

    expect(exportBodySentBy(fn () => Log::channel('lines')->error('orders.failed', $fields)))
        ->toContain('orders.failed')
        ->not->toContain('forbidden-text');
})->with([
    'object' => [['exception' => new RuntimeException('forbidden-text')]],
    'fields' => [['exception.message' => 'forbidden-text']],
])->with(['exception.message', 'message']);

it('sends no forbidden text from the configured resource attributes', function (array $rules) {
    config([
        'observability-log.export.resource_attributes' => ['cloud.region' => 'forbidden-text', 'team' => 'kept-text'],
        ...$rules,
    ]);

    expect(exportBodySentBy(fn () => Log::channel('untapped')->info('orders.placed')))
        ->toContain('kept-text')
        ->not->toContain('forbidden-text')
        ->not->toContain('cloud.region');
})->with([
    'denied name' => [['observability-log.fields.never.fields' => ['cloud.region']]],
    'denied value' => [['observability-log.fields.never.values' => ['/forbidden-text/']]],
    'per-line deny' => [['observability-log.fields.never.lines' => ['orders.placed' => ['cloud.region']]]],
    'failed shape' => [['observability-log.fields.shapes' => ['cloud.region' => '/\A\d+\z/']]],
]);

it('does not put a denied service version back on the resource', function () {
    config([
        'observability-log.service.version' => 'forbidden-text',
        'observability-log.fields.never.fields' => ['service.version'],
    ]);

    expect(exportBodySentBy(fn () => Log::channel('untapped')->info('orders.placed', ['service.version' => 'forbidden-text'])))
        ->toContain('orders.placed')
        ->not->toContain('forbidden-text');
});
