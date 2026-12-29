<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

const OLDER_NAMES = ['method', 'status', 'url', 'scheme', 'host', 'path', 'query_string', 'user_agent', 'ip', 'response_size', 'user_id', 'route_pattern', 'route', 'class', 'message', 'file', 'line', 'code'];

const NEWER_NAMES = ['http.request.method', 'http.response.status_code', 'url.full', 'url.scheme', 'server.address', 'url.path', 'url.query', 'user_agent.original', 'client.address', 'http.response.body.size', 'user.id', 'http.route', 'laravel.route.name', 'exception.type', 'exception.message', 'code.file.path', 'code.line.number', 'php.exception.code'];

const LINE_KINDS = ['http.request', 'http.outgoing', 'error.exception', 'job.queued', 'job.attempt', 'schedule.task', 'console.command', 'client.error', 'client.vital', 'client.action', 'client.pageview', ''];

/** Every place a name can be, each holding its own path as its value. */
function plantedLine(string $kind): array
{
    $at = static fn (string $path, array $keys) => array_combine($keys, array_map(static fn (string $key) => '<'.$path.$key.'>', $keys));

    return $at('', OLDER_NAMES) + [
        'headers' => $at('headers.', ['user-agent', 'host', 'accept']),
        'exception_context' => $at('exception_context.', [...OLDER_NAMES, ...NEWER_NAMES]),
        'route_params' => $at('route_params.', ['user_id', 'ip', 'path']),
        'trace' => [$at('trace.', ['class', 'file', 'line']) + ['args' => $at('trace.args.', ['user_id', 'ip', 'message'])]],
        'exception' => $at('exception.', ['class', 'message', 'file', 'line', 'code']),
    ];
}

/** @return list<string> the paths whose values are still on the line, Context included */
function plantedPathsLeft(string $kind, string $naming, array $rules): array
{
    DenyRules::flush();
    config(['observability-log.naming' => $naming, 'observability-log.fields.never.fields' => [], 'observability-log.fields.never.lines' => [], ...$rules]);
    $message = $kind === '' ? 'orders.placed' : $kind;
    $context = array_combine([...OLDER_NAMES, ...NEWER_NAMES], array_map(static fn (string $name) => "<context.{$name}>", [...OLDER_NAMES, ...NEWER_NAMES]));

    $written = [
        FieldList::apply($message, Pipeline::process($kind, $message, plantedLine($kind)), kind: $kind ?: null),
        FieldList::apply($message, $context, kind: $kind ?: null),
    ];

    preg_match_all('/<([^>]+)>/', json_encode($written, JSON_UNESCAPED_SLASHES), $match);

    return $match[1];
}

/** What 0.8.0 removed for a rule in either name, on every kind of line and under both namings. */
const REMOVED_BY_080 = [
    'user_id' => 'context.user.id context.user_id exception_context.user_id route_params.user_id trace.args.user_id user_id',
    'ip' => 'context.client.address context.ip exception_context.ip ip route_params.ip trace.args.ip',
    'user_agent' => 'context.user_agent context.user_agent.original exception_context.user_agent exception_context.user_agent.original headers.user-agent user_agent',
    'url' => 'context.url context.url.full exception_context.url exception_context.url.full exception_context.url.path exception_context.url.query exception_context.url.scheme url',
    'path' => 'context.code.file.path context.path context.url.path exception_context.code.file.path exception_context.path exception_context.url.path path route_params.path',
    'query_string' => 'context.query_string context.url.query exception_context.query_string query_string',
    'message' => 'context.exception.message context.message exception.message exception_context.exception.message exception_context.message message trace.args.message',
    'response_size' => 'context.http.response.body.size context.response_size exception_context.response_size response_size',
    'route_pattern' => 'context.http.route context.route_pattern exception_context.route_pattern route_pattern',
];

/**
 * What 0.8.0 kept for a list that names one field: on most lines, then on the lines that rename the field, under otel.
 * It read "always" without the second part, which now follows "lines" and "add".
 */
const KEPT_BY_080 = [
    'user_id' => ['context.user_id user_id', 'context.user.id context.user_id user_id'],
    'user.id' => ['context.user.id', 'context.user.id user_id'],
    'ip' => ['context.ip ip', 'context.client.address context.ip ip'],
    'client.address' => ['context.client.address', 'context.client.address ip'],
    'user_agent' => ['context.user_agent user_agent', 'context.user_agent context.user_agent.original user_agent'],
    'user_agent.original' => ['context.user_agent.original', 'context.user_agent.original user_agent'],
    'url' => ['context.url url', 'context.url context.url.full url'],
    'url.full' => ['context.url.full', 'context.url.full url'],
    'path' => ['context.path path', 'context.path context.url.path path'],
    'url.path' => ['context.url.path', 'context.url.path path'],
    'query_string' => ['context.query_string query_string', 'context.query_string context.url.query query_string'],
    'url.query' => ['context.url.query', 'context.url.query query_string'],
    'message' => ['context.message message', 'context.exception.message context.message exception.message message'],
    'exception.message' => ['context.exception.message exception.message', 'context.exception.message exception.message message'],
    'response_size' => ['context.response_size response_size', 'context.http.response.body.size context.response_size response_size'],
    'http.response.body.size' => ['context.http.response.body.size', 'context.http.response.body.size response_size'],
    'route_pattern' => ['context.route_pattern route_pattern', 'context.http.route context.route_pattern route_pattern'],
    'http.route' => ['context.http.route', 'context.http.route route_pattern'],
];

/** The lines that rename each field. The browser lines have joined since 0.8.0. */
const RENAMED_ON = [
    'user_id' => ['http.request', 'error.exception'],
    'ip' => ['http.request', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'],
    'user_agent' => ['http.request', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'],
    'url' => ['http.request', 'http.outgoing', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'],
    'path' => ['http.request', 'http.outgoing', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'],
    'query_string' => ['http.request', 'http.outgoing', 'error.exception'],
    'message' => ['error.exception'],
    'response_size' => ['http.request', 'http.outgoing', 'error.exception'],
    'route_pattern' => ['http.request', 'error.exception'],
];

class PersonalContextException extends RuntimeException
{
    public function context(): array
    {
        return ['user_id' => 'secret', 'ip' => 'secret', 'url' => 'secret', 'kept' => 1];
    }
}

beforeEach(function () {
    DenyRules::flush();
    Context::flush();
    config([
        'logging.channels.aliases' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.channel' => 'aliases',
    ]);
});

function aliasRecords(): array
{
    return Log::channel('aliases')->getLogger()->getHandlers()[0]->getRecords();
}

dataset('deny rules', [
    'every line' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'per line' => [fn (string $name) => ['observability-log.fields.never.lines' => ['*' => [$name]]]],
]);

dataset('line kinds', LINE_KINDS);

describe('names of a person, an address or a text', function () {
    it('removes them wherever 0.8.0 did, by either name', function (string $kind, Closure $rule, string $naming) {
        $planted = plantedPathsLeft($kind, $naming, []);

        foreach (REMOVED_BY_080 as $older => $removed) {
            $removed = explode(' ', $removed);

            if ($older === 'path' && $naming === 'otel' && Naming::translate($kind, 'file') === 'code.file.path') {
                $removed[] = 'file';
            }

            expect(array_diff($removed, $planted))->toBe([]);

            foreach ([$older, Naming::SHARED[$older]] as $name) {
                expect(array_values(array_intersect($removed, plantedPathsLeft($kind, $naming, $rule($name)))))->toBe([]);
            }
        }
    })->with('line kinds')->with('deny rules')->with(['otel', 'legacy']);

    it('removes them under both names at any depth, and nothing unrelated', function (string $kind, Closure $rule, string $naming) {
        $planted = plantedPathsLeft($kind, $naming, []);

        foreach (Naming::SHARED as $older => $newer) {
            foreach ([$older, $newer] as $name) {
                $gone = array_diff($planted, plantedPathsLeft($kind, $naming, $rule($name)));
                $expected = array_filter($planted, fn (string $path) => str_ends_with('.'.str_replace('-', '_', $path), '.'.$older) || str_ends_with('.'.$path, '.'.$newer));

                expect(array_diff($expected, $gone))->toBe([])
                    ->and(array_diff($gone, $expected, ['exception.file', 'file', ...preg_grep('/\.url\./', $planted)]))->toBe([]);
            }
        }
    })->with('line kinds')->with('deny rules')->with(['otel', 'legacy']);

    it('checks them against a shape under both names on every line', function (string $kind, string $naming) {
        foreach (Naming::SHARED as $older => $newer) {
            foreach ([$older, $newer] as $name) {
                config(['observability-log.naming' => $naming, 'observability-log.fields.shapes' => [$name => '/\Aok\z/']]);

                expect(FieldList::filter($kind ?: 'orders.placed', [$older => 'x', $newer => 'x', 'kept' => 1], $kind ?: null))->toBe(['kept' => 1]);
            }
        }
    })->with('line kinds')->with(['otel', 'legacy']);

    it('keeps no more of them than 0.8.0 did for a list that names one', function (string $setting, string $kind, string $naming) {
        $line = $kind ?: 'orders.placed';

        foreach (Naming::SHARED as $older => $newer) {
            foreach ([$older, $newer] as $name) {
                $kept = plantedPathsLeft($kind, $naming, [
                    'observability-log.fields.enforce' => true,
                    'observability-log.fields.lines' => [$line => $setting === 'lines' ? [$name] : []],
                    'observability-log.fields.add' => [$line => $setting === 'add' ? [$name] : []],
                    'observability-log.fields.always' => $setting === 'always' ? [$name] : [],
                ]);

                expect($kept)->toEqualCanonicalizing(explode(' ', KEPT_BY_080[$name][$naming === 'otel' && in_array($kind, RENAMED_ON[$older], true) ? 1 : 0]));
            }
        }
    })->with(['lines', 'add', 'always'])->with('line kinds')->with(['otel', 'legacy']);

    it('keeps the message of an exception only for a list that names it', function (array $lists, array $keptOn, string $naming) {
        config(['observability-log.naming' => $naming, 'observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'strict', ...$lists]);
        $lines = [
            'job.attempt' => ['exception' => ['class' => 'E', 'message' => 'secret']],
            'schedule.task' => ['exception' => ['class' => 'E', 'message' => 'secret']],
            'http.outgoing' => ['exception' => ['class' => 'E', 'message' => 'secret']],
            'client.error' => ['error_type' => 'E', 'error_message' => 'secret'],
            'error.exception' => ['class' => 'E', 'message' => 'secret'],
        ];

        $kept = array_filter($lines, fn (array $line, string $kind) => str_contains(json_encode(Pipeline::process($kind, $kind, $line)), 'secret'), ARRAY_FILTER_USE_BOTH);

        expect(array_keys($kept))->toBe($keptOn);
    })->with([
        'message added to a job' => [['observability-log.fields.add' => ['job.attempt' => ['message']]], []],
        'message always' => [['observability-log.fields.always' => ['message']], ['error.exception']],
        'exception.message added to a job' => [['observability-log.fields.add' => ['job.attempt' => ['exception.message']]], ['job.attempt']],
    ])->with(['otel', 'legacy']);

    it('adds none of them to what a preset lists', function () {
        config(['observability-log.naming' => 'otel', 'observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'standard']);

        expect(FieldList::filter('job.attempt', ['message' => 'free text', 'exception.message' => 'boom']))->toBe(['exception.message' => 'boom']);
    });
});

describe('a denied name with dots', function () {
    it('is removed at any depth, as one key or as a tree', function (string $name, Closure $rule, string $naming) {
        config(['observability-log.naming' => $naming, ...$rule($name)]);
        [$first, $rest] = explode('.', $name, 2);
        $tree = array_reduce(array_reverse(explode('.', $rest)), fn (mixed $inner, string $key) => [$key => $inner], 'secret');

        $line = FieldList::filter('orders.placed', [
            $name => 'secret',
            $first => $tree + ['kept' => 1],
            'bag' => [$name => 'secret', $first => $tree + ['kept' => 1], 'list' => [[$name => 'secret'], [$first => $tree]]],
            'bag.'.$name => 'secret',
            'deep' => ['bag.'.$name.'.more' => 'secret'],
            'kept' => 1,
        ]);

        expect(json_encode($line))->not->toContain('secret')
            ->and([$line['kept'], $line[$first]['kept'], $line['bag'][$first]['kept']])->toBe([1, 1, 1]);
    })->with(['patient.name', 'patient.name.first', 'http.request.method', 'user.id', 'exception.type'])->with('deny rules')->with(['otel', 'legacy']);

    it('leaves a field that only looks like it alone', function () {
        config(['observability-log.fields.never.fields' => ['patient.name']]);
        $line = ['name' => 1, 'patient' => ['id' => 1], 'inpatient.name' => 1, 'bag' => ['name' => 1, 'patient.names' => 1, 'patient' => ['id' => 1, 'contact' => ['name' => 1]]]];

        expect(FieldList::filter('orders.placed', $line))->toBe($line);
    });
});

describe('ordinary words', function () {
    it('removes them on the lines that rename them, at any depth, and keeps them everywhere else', function (string $kind, Closure $rule, string $naming) {
        $planted = plantedPathsLeft($kind, $naming, []);
        $words = [
            'status' => 'http.response.status_code', 'method' => 'http.request.method', 'scheme' => 'url.scheme',
            'host' => 'server.address', 'route' => 'laravel.route.name', 'class' => 'exception.type',
            'line' => 'code.line.number', 'file' => 'code.file.path', 'code' => 'php.exception.code',
        ];
        $renamed = [
            'http.request' => ['status', 'method', 'scheme', 'host', 'route'],
            'http.outgoing' => ['status', 'method', 'host'],
            'error.exception' => array_keys($words),
        ][$kind] ?? [];

        foreach ($words as $older => $newer) {
            $left = plantedPathsLeft($kind, $naming, $rule($newer));
            $alike = array_filter($planted, fn (string $path) => str_ends_with('.'.$path, '.'.$older) && ! str_ends_with('.'.$path, '.'.$newer));

            if (in_array($older, $renamed, true)) {
                expect(array_intersect($alike, $left))->toBe([]);
            } else {
                $ofTheException = in_array($older, ['class', 'line', 'file', 'code'], true) ? ['exception.'.$older] : [];

                expect(array_values(array_diff($alike, $left)))->toBe($ofTheException);
            }
        }
    })->with('line kinds')->with('deny rules')->with(['otel', 'legacy']);

    it('leaves the class and status of a job and the host and line of a browser error', function (Closure $rule, string $naming) {
        $rules = fn (string ...$names) => array_merge_recursive(...array_map($rule, $names));

        config(['observability-log.naming' => $naming, ...$rules('exception.type', 'http.response.status_code', 'server.address', 'code.line.number')]);

        expect(Pipeline::process('job.attempt', 'job.attempt', ['class' => 'SendInvoice', 'status' => 'failed', 'exception' => ['class' => 'E', 'line' => 3]]))
            ->toBe($naming === 'otel' ? ['class' => 'SendInvoice', 'status' => 'failed'] : ['class' => 'SendInvoice', 'status' => 'failed', 'exception' => []])
            ->and(Pipeline::process('client.error', 'client.error', ['host' => 'app.test', 'line' => 3, 'error_type' => 'TypeError']))->toBe(['host' => 'app.test', 'line' => 3])
            ->and(Pipeline::process('http.request', 'http.request', ['host' => 'app.test', 'status' => 200, 'kept' => 1]))->toBe(['kept' => 1])
            ->and(Pipeline::process('error.exception', 'error.exception', ['class' => 'E', 'line' => 3, 'kept' => 1]))->toBe(['kept' => 1]);
    })->with('deny rules')->with(['otel', 'legacy']);
});

describe('a rule in an OpenTelemetry name', function () {
    it('reaches the headers and route parameters of a request', function (string $naming) {
        config([
            'observability-log.naming' => $naming,
            'observability-log.capture_headers' => true,
            'observability-log.fields.never.fields' => ['user_agent.original', 'user.id', 'client.address'],
        ]);
        Route::get('/users/{user_id}/{ip}/{plan}', fn () => 'ok')->middleware(RequestSensor::class);

        $this->get('/users/secret/secret/basic', ['User-Agent' => 'secret', 'X-Kept' => 'yes']);
        $line = aliasRecords()[0]->context;

        expect($line['headers'])->not->toHaveKey('user-agent')->toHaveKey('x-kept', 'yes')
            ->and($line['route_params'])->toBe(['plan' => 'basic']);
    })->with(['otel', 'legacy']);

    it('reaches the context of an exception', function (string $naming) {
        config(['observability-log.naming' => $naming, 'observability-log.fields.never.fields' => ['user.id', 'client.address', 'url.full']]);

        app(ExceptionHandler::class)->report(new PersonalContextException('x'));

        expect(aliasRecords()[0]->context['exception_context'])->toBe(['kept' => 1]);
    })->with(['otel', 'legacy']);

    it('reaches a named argument in a trace', function () {
        ini_set('zend.exception_ignore_args', '0');
        config([
            'observability-log.exceptions.trace_args' => true,
            'observability-log.exceptions.trace_arg_names' => true,
            'observability-log.fields.never.fields' => ['user.id'],
        ]);
        $loader = new class
        {
            public function load(string $user_id, string $plan): never
            {
                throw new RuntimeException('x');
            }
        };

        try {
            $loader->load('secret-user', 'basic-plan');
        } catch (RuntimeException $e) {
            app(ExceptionHandler::class)->report($e);
        }

        expect(json_encode(aliasRecords()[0]->context['trace']))->toContain('basic-plan')->not->toContain('secret-user');
    });

    it('reaches Context on a line of any kind, in both directions', function (string $denied, string $added) {
        config(['observability-log.fields.never.fields' => [$denied]]);
        Context::add($added, 'secret');
        Context::add('kept', 'yes');

        event(new JobQueued('redis', 'default', 'id1', 'App\\Job', '{}', null));

        expect(aliasRecords()[0]->extra)->toBe(['kept' => 'yes']);
    })->with([['user.id', 'user_id'], ['user_id', 'user.id']]);
});
