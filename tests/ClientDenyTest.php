<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

const BROWSER_SECRET = 'acme-0123456789abcdefghij';

beforeEach(function () {
    Context::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);

    config([
        'logging.channels.browser' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.client.channel' => 'browser',
        'observability-log.client.collect' => ['error', 'action', 'pageview'],
        'observability-log.client.actions' => ['copy'],
        'observability-log.fields.never.values' => ['/acme-[0-9a-z]{20}/'],
    ]);
});

function browserLine(array $payload): array
{
    ClientSensor::record(Request::create('/_observability', 'POST'), $payload);

    return Log::channel('browser')->getLogger()->getHandlers()[0]->getRecords()[0]->context;
}

function straddling(int $limit): string
{
    return str_repeat('x', $limit - 13).' '.BROWSER_SECRET;
}

it('drops a browser field whose secret the byte limit would have cut in half', function (array $payload, string $field) {
    $line = browserLine($payload);

    expect($line)->not->toHaveKey($field)
        ->and(json_encode($line))->not->toContain('acme-');
})->with([
    'message' => fn () => [['kind' => 'error', 'message' => straddling(500)], 'error_message'],
    'type' => fn () => [['kind' => 'error', 'message' => 'm', 'type' => straddling(120)], 'error_type'],
    'source' => fn () => [['kind' => 'error', 'message' => 'm', 'source' => straddling(500)], 'source'],
    'stack' => fn () => [['kind' => 'error', 'message' => 'm', 'stack' => straddling(4096)], 'stack'],
    'referrer' => fn () => [['kind' => 'error', 'message' => 'm', 'referrer' => straddling(500)], 'referrer'],
    'page id' => fn () => [['kind' => 'error', 'message' => 'm', 'page_id' => straddling(64)], 'page_id'],
    'trace id' => fn () => [['kind' => 'error', 'message' => 'm', 'trace_id' => straddling(128)], 'trace_id'],
    'to' => fn () => [['kind' => 'pageview', 'to' => straddling(500)], 'to'],
    'app version' => fn () => [['kind' => 'error', 'message' => 'm', 'app_version' => straddling(32)], 'app_version'],
    'app build' => fn () => [['kind' => 'error', 'message' => 'm', 'app_build' => straddling(32)], 'app_build'],
    'update id' => fn () => [['kind' => 'error', 'message' => 'm', 'update_id' => straddling(64)], 'update_id'],
    'os version' => fn () => [['kind' => 'error', 'message' => 'm', 'os_version' => straddling(32)], 'os_version'],
    'device model' => fn () => [['kind' => 'error', 'message' => 'm', 'device_model' => straddling(64)], 'device_model'],
    'screen' => fn () => [['kind' => 'error', 'message' => 'm', 'screen' => straddling(120)], 'screen'],
    'entry id' => fn () => [['kind' => 'error', 'message' => 'm', 'entry_id' => BROWSER_SECRET], 'entry_id'],
]);

it('blanks a listed query parameter in the screen, before and after its byte limit', function (string $screen, string $expected) {
    config(['observability-log.fields.never.query_parameters' => ['token']]);

    expect(browserLine(['kind' => 'error', 'message' => 'm', 'screen' => $screen])['screen'])->toBe($expected);
})->with([
    'a route' => ['/reset?token=abc&step=2', '/reset?token=[redacted]&step=2'],
    'a deep link' => ['acme://reset?token=abc', 'acme://reset?token=[redacted]'],
    'a long value' => ['/reset?token='.str_repeat('a', 200), '/reset?token=[redacted]'],
    'a plain name' => ['Orders & returns', 'Orders & returns'],
]);

it('drops both the url and its path', function () {
    $line = browserLine(['kind' => 'error', 'message' => 'm', 'url' => 'https://x.test/'.str_repeat('x', 474).'/'.BROWSER_SECRET]);

    expect($line)->not->toHaveKeys(['url'])->not->toHaveKeys(['path'])
        ->and($line['host'])->toBe('x.test');
});

it('drops a prop by its value or its name', function () {
    $line = browserLine(['kind' => 'action', 'name' => 'copy', 'props' => [
        'typed' => straddling(200),
        straddling(60) => 'named',
        'ok' => str_repeat('o', 300),
    ]]);

    expect($line['props'])->toBe(['ok' => str_repeat('o', 200)]);
});

it('throws for such a field under throw', function () {
    config(['observability-log.fields.unlisted' => 'throw']);

    expect(fn () => browserLine(['kind' => 'error', 'message' => straddling(500)]))->toThrow(ForbiddenField::class, 'error_message');
});

it('still cuts a long value that holds no secret', function () {
    expect(browserLine(['kind' => 'error', 'message' => str_repeat('x', 900)])['error_message'])->toBe(str_repeat('x', 500));
});

it('reads no further than the largest body the endpoint accepts', function () {
    config(['observability-log.client.max_body_bytes' => 1000]);

    $line = browserLine(['kind' => 'error', 'message' => str_repeat('x', 2000).BROWSER_SECRET]);

    expect($line['error_message'])->toBe(str_repeat('x', 500));
});

it('blanks and still cuts a long browser url', function () {
    config(['observability-log.fields.never.use' => [CommonSecrets::class]]);

    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0In0.c2ln';
    $line = browserLine(['kind' => 'error', 'message' => 'm', 'url' => 'https://x.test/a?code='.$jwt.'&long='.str_repeat('a', 600)]);

    expect($line['url'])->toStartWith('https://x.test/a?code=[redacted]&long=aaa')
        ->and(strlen($line['url']))->toBe(500)
        ->and($line['path'])->toBe('/a');
});
