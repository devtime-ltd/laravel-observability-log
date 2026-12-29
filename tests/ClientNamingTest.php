<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\LogRecordEncoder;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;

const PAGE_FIELDS = [
    'url' => 'https://app.test/plans/7?a=1',
    'path' => '/plans/7',
    'user_agent' => 'Mozilla/5.0',
    'ip' => '203.0.113.9',
];

const PAGE_NAMES = [
    'url' => 'url.full',
    'path' => 'url.path',
    'user_agent' => 'user_agent.original',
    'ip' => 'client.address',
];

const ERROR_FIELDS = ['error_message' => 'boom', 'error_type' => 'TypeError', 'stack' => 'at f (https://app.test/a.js:3:4)'];

const ERROR_NAMES = ['error_message' => 'exception.message', 'error_type' => 'exception.type', 'stack' => 'exception.stacktrace'];

beforeEach(function () {
    Context::flush();
    DenyRules::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);

    config([
        'logging.channels.browser' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.client.channel' => 'browser',
        'observability-log.client.collect' => ['error', 'vital', 'action', 'pageview'],
        'observability-log.client.actions' => ['copy'],
    ]);
});

function pageRecord(string $kind): LogRecord
{
    $request = Request::create('/_observability', 'POST', [], [], [], ['HTTP_USER_AGENT' => PAGE_FIELDS['user_agent'], 'REMOTE_ADDR' => PAGE_FIELDS['ip']]);

    ClientSensor::record($request, ['kind' => $kind, 'url' => PAGE_FIELDS['url'], 'referrer' => 'https://example.test/', 'page_id' => 'p1', 'viewport' => ['w' => 390, 'h' => 844]] + match ($kind) {
        'error' => ['message' => 'boom', 'type' => 'TypeError', 'source' => 'https://app.test/a.js', 'line' => 3, 'col' => 4, 'stack' => 'at f (https://app.test/a.js:3:4)'],
        'vital' => ['name' => 'LCP', 'value' => 1200, 'rating' => 'good'],
        'action' => ['name' => 'copy', 'props' => ['url' => 'x', 'ip' => 'y']],
        'pageview' => ['from' => '/a', 'to' => '/plans/7', 'nav_type' => 'spa'],
    });

    return Log::channel('browser')->getLogger()->getHandlers()[0]->getRecords()[0];
}

/** @return array<string, string> the error fields under the names of a naming */
function errorFields(string $naming): array
{
    return $naming === 'otel' ? array_combine(ERROR_NAMES, ERROR_FIELDS) : ERROR_FIELDS;
}

/** @return array<string, string> the page fields under the names of a naming */
function pageFields(string $naming): array
{
    return $naming === 'otel' ? array_combine(PAGE_NAMES, PAGE_FIELDS) : PAGE_FIELDS;
}

dataset('browser lines', ['error', 'vital', 'action', 'pageview']);

dataset('page field rules', [
    'deny' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'deny on browser lines' => [fn (string $name) => ['observability-log.fields.never.lines' => ['client.*' => [$name]]]],
    'shape' => [fn (string $name) => ['observability-log.fields.shapes' => [$name => '/\Aok\z/']]],
]);

it('writes the page and the visitor under the names of a request line', function (string $kind, string $naming) {
    config(['observability-log.naming' => $naming]);
    $own = [
        'error' => [...array_keys(errorFields($naming)), 'source', 'line', 'col', 'handled'],
        'vital' => ['vital', 'value', 'rating'],
        'action' => ['action', 'props'],
        'pageview' => ['from', 'to', 'nav_type'],
    ][$kind];

    $line = pageRecord($kind)->context;

    expect(array_intersect_key($line, pageFields($naming)))->toEqual(pageFields($naming))
        ->and(array_keys($line))->toEqualCanonicalizing([...array_keys(pageFields($naming)), 'kind', 'page_id', 'trace_id', 'host', 'referrer', 'viewport', ...$own])
        ->and($line['host'])->toBe('app.test')
        ->and($line['props'] ?? null)->toBe($kind === 'action' ? ['url' => 'x', 'ip' => 'y'] : null);
})->with('browser lines')->with(['otel', 'legacy']);

it('writes a path as a request line does, with its leading slash', function () {
    config(['observability-log.naming' => 'otel']);

    expect(Pipeline::process('client.vital', 'client.vital', ['path' => 'plans/7']))->toBe(['url.path' => '/plans/7'])
        ->and(Pipeline::process('client.vital', 'client.vital', ['path' => null]))->toBe(['url.path' => null]);
});

it('gives hooks the older names', function (string $kind, string $naming) {
    config(['observability-log.naming' => $naming]);
    $seen = [];
    ClientSensor::extend(function (Request $request, string $kind, array $entry) use (&$seen) {
        $seen = $entry;

        return ['ip' => '203.0.113.0'] + $entry;
    });

    $line = pageRecord($kind)->context;

    expect(array_intersect_key($seen, PAGE_FIELDS))->toEqual(PAGE_FIELDS)
        ->and($line[$naming === 'otel' ? 'client.address' : 'ip'])->toBe('203.0.113.0');
})->with('browser lines')->with(['otel', 'legacy']);

it('removes the field a rule names in either naming', function (string $kind, string $older, string $newer, Closure $rule, string $naming) {
    foreach ([$older, $newer] as $name) {
        config(['observability-log.naming' => $naming, ...$rule($name)]);
        Log::forgetChannel('browser');

        $line = pageRecord($kind)->context;

        expect($line)->not->toHaveKey($older)->not->toHaveKey($newer)
            ->and(array_intersect_key($line, pageFields($naming)))->toHaveCount(3);
    }
})->with('browser lines')->with([
    ['ip', 'client.address'], ['path', 'url.path'], ['url', 'url.full'], ['user_agent', 'user_agent.original'],
])->with('page field rules')->with(['otel', 'legacy']);

it('denies a field on browser and request lines alike', function (string $name, string $older, string $naming) {
    config(['observability-log.naming' => $naming, 'observability-log.fields.never.fields' => [$name]]);

    foreach (['http.request', 'client.error', 'client.vital', 'client.action', 'client.pageview'] as $kind) {
        expect(Pipeline::process($kind, $kind, [$older => 'x', 'kept' => 1]))->toBe(['kept' => 1]);
    }
})->with([['client.address', 'ip'], ['url.path', 'path']])->with(['otel', 'legacy']);

it('keeps and drops the same fields under a preset in either naming', function (string $preset, string $kind, string $naming) {
    config([
        'observability-log.naming' => $naming,
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => $preset,
        'observability-log.fields.unlisted' => 'throw',
    ]);

    $kept = array_keys(array_intersect_key(PAGE_FIELDS, $preset === 'standard' ? ['user_agent' => 1, 'ip' => 1] : []));

    expect(array_intersect(array_keys(pageRecord($kind)->context), [...PAGE_NAMES, ...array_keys(PAGE_NAMES)]))
        ->toEqualCanonicalizing($naming === 'otel' ? array_map(fn (string $field) => PAGE_NAMES[$field], $kept) : $kept);
})->with(['standard', 'strict'])->with('browser lines')->with(['otel', 'legacy']);

it('sends the names through the export', function (string $kind, string $naming) {
    config(['observability-log.naming' => $naming]);

    $attributes = array_column(LogRecordEncoder::record(pageRecord($kind))['attributes'], 'value', 'key');

    expect(array_intersect_key($attributes, PAGE_FIELDS + array_flip(PAGE_NAMES)))
        ->toEqual(array_map(fn (string $value) => ['stringValue' => $value], pageFields($naming)));
})->with('browser lines')->with(['otel', 'legacy']);

it('names every field of the package that shares an older name and is not renamed', function () {
    $older = array_diff([...array_keys(Naming::REQUEST), ...Naming::OLDER_EXCEPTION_NAMES, ...array_keys(ERROR_NAMES)], ['trace']);

    foreach (Standard::emitted() as $kind => $fields) {
        $left = array_values(array_diff(array_intersect(array_unique($fields), $older), array_keys(Naming::map($kind))));

        if ($left !== []) {
            $found[$kind] = $left;
        }
    }

    expect($found)->toBe([
        'job.queued' => ['class'],
        'job.attempt' => ['class', 'status'],
        'console.command' => ['status'],
        'schedule.task' => ['status'],
        'client.error' => ['host', 'line'],
        'client.vital' => ['host'],
        'client.action' => ['host'],
        'client.pageview' => ['host'],
    ]);
});

describe('a browser error', function () {
    it('is written under the names of a server exception', function (string $naming) {
        config(['observability-log.naming' => $naming]);

        $line = pageRecord('error')->context;

        expect(array_intersect_key($line, ERROR_FIELDS + array_flip(ERROR_NAMES)))->toEqual(errorFields($naming))
            ->and([$line['source'], $line['line'], $line['col'], $line['handled']])->toBe(['https://app.test/a.js', 3, 4, false]);
    })->with(['otel', 'legacy']);

    it('keeps error_type for the name of the handler, which is no class', function (string $naming) {
        config(['observability-log.naming' => $naming]);

        expect(Pipeline::process('client.error', 'client.error', ['error_type' => 'UnhandledRejection']))->toBe(['error_type' => 'UnhandledRejection'])
            ->and(Pipeline::process('client.error', 'client.error', ['error_type' => null]))->toBe([$naming === 'otel' ? 'exception.type' : 'error_type' => null]);
    })->with(['otel', 'legacy']);

    it('loses the field a rule names in either naming, as a server exception does', function (string $older, string $newer, Closure $rule, string $naming) {
        foreach ([$older, $newer] as $name) {
            config(['observability-log.naming' => $naming, ...$rule($name)]);
            Log::forgetChannel('browser');

            expect(array_intersect_key(pageRecord('error')->context, ERROR_FIELDS + array_flip(ERROR_NAMES)))
                ->toEqual(array_diff_key(errorFields($naming), [$older => 1, $newer => 1]));
        }

        expect(Pipeline::process('client.error', 'client.error', ['error_type' => 'UnhandledRejection']))
            ->toBe($older === 'error_type' ? [] : ['error_type' => 'UnhandledRejection']);
    })->with(array_map(fn (string $older, string $newer) => [$older, $newer], array_keys(ERROR_NAMES), ERROR_NAMES))->with('page field rules')->with(['otel', 'legacy']);

    it('loses the message to the rule that takes it off a server exception', function (array $rule, string $naming) {
        config(['observability-log.naming' => $naming, ...$rule]);

        expect(Pipeline::process('error.exception', 'error.exception', ['message' => 'x', 'kept' => 1]))->toBe(['kept' => 1])
            ->and(Pipeline::process('client.error', 'client.error', ['error_message' => 'x', 'kept' => 1]))->toBe(['kept' => 1]);
    })->with([
        'deny' => [['observability-log.fields.never.fields' => ['exception.message']]],
        'shape' => [['observability-log.fields.shapes' => ['exception.message' => '/\Aok\z/']]],
    ])->with(['otel', 'legacy']);

    it('is the only line where these names cover each other', function (string $older, string $newer, Closure $rule, string $naming) {
        config(['observability-log.naming' => $naming, ...$rule($newer)]);

        foreach (['client.vital', 'job.attempt', 'error.exception', 'orders.placed'] as $kind) {
            expect(Pipeline::process($kind === 'orders.placed' ? '' : $kind, $kind, [$older => 'x']))->toBe([$older => 'x']);
        }
    })->with(array_map(fn (string $older, string $newer) => [$older, $newer], array_keys(ERROR_NAMES), ERROR_NAMES))->with([
        'deny' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
        'shape' => [fn (string $name) => ['observability-log.fields.shapes' => [$name => '/\Aok\z/']]],
    ])->with(['otel', 'legacy']);

    it('keeps a field listed in either naming while it is written', function (string $older, string $newer, Closure $list, string $naming) {
        foreach ($naming === 'otel' ? [$older, $newer] : [$older] as $name) {
            config(['observability-log.naming' => $naming, 'observability-log.fields.enforce' => true, ...$list($name)]);

            expect(Pipeline::process('client.error', 'client.error', ERROR_FIELDS))
                ->toBe(array_intersect_key(errorFields($naming), [$older => 1, $newer => 1]));
        }
    })->with(array_map(fn (string $older, string $newer) => [$older, $newer], array_keys(ERROR_NAMES), ERROR_NAMES))->with([
        'lines' => [fn (string $name) => ['observability-log.fields.lines' => ['client.error' => [$name]]]],
        'add' => [fn (string $name) => ['observability-log.fields.lines' => ['client.error' => []], 'observability-log.fields.add' => ['client.error' => [$name]]]],
        'always' => [fn (string $name) => ['observability-log.fields.lines' => ['client.error' => []], 'observability-log.fields.always' => [$name]]],
    ])->with(['otel', 'legacy']);

    it('keeps under a preset what it kept', function (string $preset, array $kept, string $naming) {
        config([
            'observability-log.naming' => $naming,
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => $preset,
            'observability-log.fields.unlisted' => 'throw',
        ]);
        $names = $naming === 'otel' ? array_map(fn (string $field) => ERROR_NAMES[$field], array_keys($kept)) : array_keys($kept);

        expect(array_intersect_key(pageRecord('error')->context, ERROR_FIELDS + array_flip(ERROR_NAMES)))->toEqual(array_combine($names, $kept))
            ->and(Pipeline::process('client.error', 'client.error', ['error_type' => 'UnhandledRejection']))->toBe(['error_type' => 'UnhandledRejection']);
    })->with([
        'standard' => ['standard', ERROR_FIELDS],
        'strict' => ['strict', ['error_type' => 'TypeError', 'stack' => '    at f (a.js:3:4)']],
    ])->with(['otel', 'legacy']);

    it('gives hooks the older names', function (string $naming) {
        config(['observability-log.naming' => $naming]);
        $seen = [];
        ClientSensor::extend(function (Request $request, string $kind, array $entry) use (&$seen) {
            $seen = $entry;

            return ['error_message' => 'changed'] + $entry;
        });

        $line = pageRecord('error')->context;

        expect(array_intersect_key($seen, ERROR_FIELDS))->toEqual(ERROR_FIELDS)
            ->and($line[$naming === 'otel' ? 'exception.message' : 'error_message'])->toBe('changed');
    })->with(['otel', 'legacy']);

    it('has the listed query parameters blanked in its message and stack', function (string $naming) {
        config(['observability-log.naming' => $naming, 'observability-log.fields.never.query_parameters' => ['token']]);

        expect(array_values(Pipeline::process('client.error', 'client.error', [
            'error_message' => 'no https://app.test/?token=abc&b=1',
            'stack' => 'at f (https://app.test/a.js?token=abc&b=1)',
        ])))->toBe(['no https://app.test/?token=[redacted]&b=1', 'at f (https://app.test/a.js?token=[redacted]&b=1)']);
    })->with(['otel', 'legacy']);

    it('is sent through the export as attributes of its own', function (string $naming) {
        config(['observability-log.naming' => $naming]);

        $attributes = array_column(LogRecordEncoder::record(pageRecord('error'))['attributes'], 'value', 'key');

        expect(array_intersect_key($attributes, ERROR_FIELDS + array_flip(ERROR_NAMES)))
            ->toEqual(array_map(fn (string $value) => ['stringValue' => $value], errorFields($naming)))
            ->and($attributes)->not->toHaveKey('exception');
    })->with(['otel', 'legacy']);
});

it('carries the application\'s own trace id for the page under the strict preset, and not that of the request that posted it', function (string $naming) {
    config([
        'observability-log.naming' => $naming,
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'strict',
    ]);
    $page = Str::uuid()->toString();
    Context::add('trace_id', $posting = Str::uuid()->toString());

    ClientSensor::record(Request::create('/_observability', 'POST'), ['kind' => 'vital', 'name' => 'LCP', 'value' => 1200, 'trace_id' => $page]);
    $record = Log::channel('browser')->getLogger()->getHandlers()[0]->getRecords()[0];
    $sent = LogRecordEncoder::record($record);

    expect(json_decode((new JsonFormatter)->format($record), true)['context']['trace_id'])->toBe($page)
        ->and(array_column($sent['attributes'], 'value', 'key')['trace_id'])->toBe(['stringValue' => $page])
        ->and(json_encode($sent))->not->toContain($posting);
})->with(['otel', 'legacy']);
