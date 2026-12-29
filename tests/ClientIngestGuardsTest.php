<?php

use DevtimeLtd\LaravelObservabilityLog\ClientScript;
use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\TestHandler;

const GUARDED_ORIGIN = 'https://app.example.com';

const GUARDED_NAMES = [
    'otel' => ['error_message' => 'exception.message', 'error_type' => 'exception.type', 'stack' => 'exception.stacktrace', 'ip' => 'client.address', 'user_agent' => 'user_agent.original', 'url' => 'url.full', 'path' => 'url.path'],
    'legacy' => ['error_message' => 'error_message', 'error_type' => 'error_type', 'stack' => 'stack', 'ip' => 'ip', 'user_agent' => 'user_agent', 'url' => 'url', 'path' => 'path'],
];

beforeEach(function () {
    Context::flush();
    DenyRules::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);
});

function bootGuardedIngest(array $config = []): void
{
    config([
        'logging.channels.guarded' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.client.channel' => 'guarded',
        'observability-log.client.allowed_origins' => [GUARDED_ORIGIN],
        ...$config,
    ]);

    app()->register(new ObservabilityLogServiceProvider(app()), true);
}

function guardedPost(string $caller, mixed $payload, array $server = []): TestResponse
{
    return test()->call('POST', '/_observability', [], [], [], [
        ...($caller === 'another origin'
            ? ['HTTP_ORIGIN' => GUARDED_ORIGIN, 'HTTP_SEC_FETCH_SITE' => 'cross-site', 'CONTENT_TYPE' => 'text/plain;charset=UTF-8']
            : ['HTTP_USER_AGENT' => 'App/1.0', 'CONTENT_TYPE' => 'application/json']),
        ...$server,
    ], is_string($payload) ? $payload : json_encode($payload));
}

/** @return list<array<string, mixed>> */
function guardedLines(): array
{
    return array_map(
        fn ($record) => $record->context,
        Log::channel('guarded')->getLogger()->getHandlers()[0]->getRecords()
    );
}

function guardedError(array $fields = []): array
{
    return $fields + [
        'kind' => 'error',
        'message' => 'No member ann@example.test',
        'type' => 'TypeError',
        'source' => 'https://app.example.com/build/app.js?token=abc',
        'line' => 1,
        'col' => 2,
        'stack' => "TypeError: No member ann@example.test\n    at load (https://app.example.com/build/app.js?token=abc:1:2)",
        'url' => 'https://app.example.com/members/ann?token=abc',
        'referrer' => 'https://app.example.com/search?q=ann',
        'platform' => 'ios',
        'app_version' => '2.4.1',
        'device_model' => 'iPhone16,2',
        'screen' => 'members/ann?token=abc',
    ];
}

dataset('ingest callers', ['another origin', 'a device']);

it('throttles', function (string $caller) {
    $this->freezeTime();
    bootGuardedIngest(['observability-log.client.middleware' => ['throttle:2,1']]);

    guardedPost($caller, [guardedError()])->assertNoContent();
    guardedPost($caller, [guardedError()])->assertNoContent();
    guardedPost($caller, [guardedError()])->assertStatus(429);

    expect(guardedLines())->toHaveCount(2);
})->with('ingest callers');

it('drops a body over the byte cap before it is decoded', function (string $caller, array $server) {
    bootGuardedIngest(['observability-log.client.max_body_bytes' => 300]);

    guardedPost($caller, [['kind' => 'error', 'message' => str_repeat('a', 400)]], $server)->assertNoContent();
    guardedPost($caller, [['kind' => 'error', 'message' => 'small']])->assertNoContent();

    expect(guardedLines())->toHaveCount(1);
})->with('ingest callers')->with([
    'with its length declared' => [['CONTENT_LENGTH' => '500']],
    'with a false length declared' => [['CONTENT_LENGTH' => '10']],
    'with no length' => [[]],
]);

it('cuts a batch at the entry cap', function (string $caller) {
    bootGuardedIngest(['observability-log.client.max_entries' => 3]);

    guardedPost($caller, ['entries' => array_fill(0, 8, ['kind' => 'error', 'message' => 'm'])])->assertNoContent();

    expect(guardedLines())->toHaveCount(3);
})->with('ingest callers');

it('caps each field', function (string $caller, string $naming) {
    bootGuardedIngest([
        'observability-log.naming' => $naming,
        'observability-log.client.max_body_bytes' => 65536,
        'observability-log.client.stack_max_bytes' => 100,
        'observability-log.client.max_props' => 2,
        'observability-log.client.prop_max_length' => 5,
        'observability-log.client.actions' => ['copy'],
    ]);
    $long = str_repeat('a', 2000);

    guardedPost($caller, [
        ['kind' => 'error', 'message' => $long, 'type' => $long, 'stack' => $long, 'source' => $long, 'app_version' => $long, 'screen' => $long],
        ['kind' => 'action', 'name' => 'copy', 'props' => ['a' => $long, 'b' => 1, 'c' => 2]],
    ])->assertNoContent();

    [$error, $action] = guardedLines();
    $names = GUARDED_NAMES[$naming];

    expect(array_map('strlen', [$error[$names['error_message']], $error[$names['error_type']], $error[$names['stack']], $error['source'], $error['app_version'], $error['screen']]))
        ->toBe([500, 120, 100, 500, 32, 120])
        ->and($action['props'])->toBe(['a' => 'aaaaa', 'b' => 1]);
})->with('ingest callers')->with(['otel', 'legacy']);

it('records only the kinds in the collect list', function (string $caller) {
    bootGuardedIngest(['observability-log.client.collect' => ['error']]);

    guardedPost($caller, [
        ['kind' => 'vital', 'name' => 'LCP', 'value' => 1200],
        ['kind' => 'pageview', 'to' => '/a'],
        ['kind' => 'alert', 'message' => 'm'],
        ['kind' => 'error', 'message' => 'm'],
    ])->assertNoContent();

    expect(array_column(guardedLines(), 'kind'))->toBe(['error']);
})->with('ingest callers');

it('records only the actions on the allow-list', function (string $caller) {
    bootGuardedIngest(['observability-log.client.actions' => ['copy']]);

    guardedPost($caller, [['kind' => 'action', 'name' => 'anything'], ['kind' => 'action', 'name' => 'copy']])->assertNoContent();

    expect(array_column(guardedLines(), 'action'))->toBe(['copy']);
})->with('ingest callers');

it('applies the standard field list', function (string $caller, string $naming) {
    bootGuardedIngest([
        'observability-log.naming' => $naming,
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'standard',
        'observability-log.client.classify_errors' => true,
    ]);

    guardedPost($caller, [guardedError()])->assertNoContent();

    $names = GUARDED_NAMES[$naming];
    $kept = array_keys(guardedLines()[0]);

    expect($kept)->toContain($names['error_message'], $names['stack'], 'platform', 'app_version', 'device_model', 'screen', 'error_class', 'fingerprint')
        ->not->toContain($names['url'])->not->toContain($names['path']);
})->with('ingest callers')->with(['otel', 'legacy']);

it('writes no message, address or free text under the strict preset', function (string $caller, string $naming) {
    bootGuardedIngest([
        'observability-log.naming' => $naming,
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'strict',
        'observability-log.client.classify_errors' => true,
    ]);

    guardedPost($caller, [guardedError([
        'app_build' => 'ann smith',
        'os_version' => 'ann',
        'update_id' => 'members/ann',
    ])])->assertNoContent();

    $names = GUARDED_NAMES[$naming];
    $line = guardedLines()[0];
    unset($line['trace_id']);

    expect($line)->toMatchArray(['kind' => 'error', 'host' => 'app.example.com', $names['error_type'] => 'TypeError', $names['stack'] => '    at load (app.js:1:2)', 'platform' => 'ios', 'app_version' => '2.4.1', 'error_class' => 'app'])
        ->and(array_keys($line))->toEqualCanonicalizing(['kind', 'page_id', 'host', 'viewport', $names['error_type'], 'line', 'col', $names['stack'], 'handled', 'platform', 'app_version', 'error_class', 'fingerprint'])
        ->and(json_encode($line))->not->toContain('ann')->not->toContain('token');
})->with('ingest callers')->with(['otel', 'legacy']);

it('drops a field a hook has made free text under the strict preset', function (string $field, string $naming) {
    bootGuardedIngest([
        'observability-log.naming' => $naming,
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'strict',
        'observability-log.client.classify_errors' => true,
    ]);
    ClientSensor::extend(fn ($request, $kind, $entry) => [$field => 'Ann Smith'] + $entry);

    guardedPost('a device', [guardedError()])->assertNoContent();

    expect(guardedLines()[0])->not->toHaveKey($field);
})->with(['platform', 'app_version', 'app_build', 'update_id', 'os_version', 'entry_id', 'occurred_at', 'error_class', 'fingerprint'])->with(['otel', 'legacy']);

it('applies the deny rules to the device and class fields under either naming', function (string $caller, string $field, string $naming) {
    foreach ([
        ['observability-log.fields.never.fields' => [$field]],
        ['observability-log.fields.never.lines' => ['client.error' => [$field]]],
        ['observability-log.fields.shapes' => [$field => '/\Anothing\z/']],
    ] as $rule) {
        config(['observability-log.fields.never' => [], 'observability-log.fields.shapes' => []]);
        DenyRules::flush();
        Log::forgetChannel('guarded');
        bootGuardedIngest(['observability-log.naming' => $naming, 'observability-log.client.classify_errors' => true, ...$rule]);

        guardedPost($caller, [guardedError()])->assertNoContent();

        expect(guardedLines()[0])->not->toHaveKey($field)->toHaveKey('kind');
    }
})->with('ingest callers')->with(['platform', 'app_version', 'device_model', 'screen', 'error_class', 'fingerprint'])->with(['otel', 'legacy']);

it('applies the deny rules to values and query parameters', function (string $caller, string $naming) {
    bootGuardedIngest([
        'observability-log.naming' => $naming,
        'observability-log.client.classify_errors' => true,
        'observability-log.fields.never.values' => ['/[a-z]+@example\.test/'],
        'observability-log.fields.never.query_parameters' => ['token'],
    ]);

    guardedPost($caller, [guardedError(), guardedError(['message' => 'No member bob@example.test'])])->assertNoContent();

    [$first, $second] = guardedLines();
    $names = GUARDED_NAMES[$naming];

    expect($first)->not->toHaveKey($names['error_message'])->not->toHaveKey($names['stack'])
        ->and($first['source'])->toBe('https://app.example.com/build/app.js?token=[redacted]')
        ->and($first['screen'])->toBe('members/ann?token=[redacted]')
        ->and($first['fingerprint'])->toBe($second['fingerprint']);
})->with('ingest callers')->with(['otel', 'legacy']);

it('records nothing while the sensor is off', function (string $caller) {
    bootGuardedIngest();
    config(['observability-log.client.channel' => null]);

    guardedPost($caller, [guardedError()])->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');

    expect(guardedLines())->toBe([]);
})->with('ingest callers');

it('gives the agent its error limit', function (mixed $value, int $expected) {
    config(['observability-log.client.channel' => 'guarded', 'observability-log.client.max_errors' => $value]);

    foreach ([[], ['external' => true]] as $options) {
        expect(html_entity_decode(ClientScript::render($options)))->toContain('"max_errors":'.$expected.',');
    }
})->with([[3, 3], [0, 10], [-1, 10], ['5', 10], [null, 10]]);
