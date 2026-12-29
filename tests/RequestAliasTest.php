<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;

beforeEach(fn () => DenyRules::flush());

dataset('request names', array_map(fn (string $older, string $newer) => [$older, $newer], array_keys(Naming::REQUEST), Naming::REQUEST));

dataset('ordinary request names', [
    ['method', 'http.request.method'], ['status', 'http.response.status_code'], ['scheme', 'url.scheme'], ['host', 'server.address'], ['route', 'laravel.route.name'],
]);

dataset('request rules', [
    'deny' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'deny on some lines' => [fn (string $name) => ['observability-log.fields.never.lines' => ['*' => [$name]]]],
    'shape' => [fn (string $name) => ['observability-log.fields.shapes' => [$name => '/\Aok\z/']]],
]);

dataset('request lists', [
    'lines' => [fn (string $name, string $line) => ['observability-log.fields.lines' => [$line => [$name]]]],
    'add' => [fn (string $name, string $line) => ['observability-log.fields.lines' => [$line => []], 'observability-log.fields.add' => [$line => [$name]]]],
    'always' => [fn (string $name, string $line) => ['observability-log.fields.lines' => [$line => []], 'observability-log.fields.always' => [$name]]],
]);

it('reaches a request field on each line that renames it, by either name', function (string $older, string $newer, Closure $rule, string $naming) {
    foreach (['http.request', 'http.outgoing', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'] as $kind) {
        if (! isset(Naming::map($kind)[$older])) {
            continue;
        }

        foreach ([$older, $newer] as $name) {
            config(['observability-log.naming' => $naming, ...$rule($name)]);

            expect(Pipeline::process($kind, $kind, [$older => 'x', 'kept' => 1]))->toBe(['kept' => 1])
                ->and(Pipeline::process($kind, 'renamed.line', [$older => 'x', 'kept' => 1]))->toBe(['kept' => 1]);
        }
    }
})->with('request names')->with('request rules')->with(['otel', 'legacy']);

it('leaves a field that shares the older name alone on any other line', function (string $older, string $newer, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($newer)]);

    foreach (['job.queued', 'job.attempt', 'schedule.task', 'console.command', 'client.error', 'client.vital', 'client.action', 'client.pageview', 'orders.placed'] as $kind) {
        $line = [$older => 'x', 'item' => [$older => 'x']];

        expect(Pipeline::process($kind === 'orders.placed' ? '' : $kind, $kind, $line))->toBe($line);
    }
})->with('ordinary request names')->with('request rules')->with(['otel', 'legacy']);

it('reads the older name as itself on any other line', function (string $older, string $newer, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($older)]);

    foreach (['job.attempt', 'schedule.task', 'orders.placed'] as $name) {
        expect(FieldList::filter($name, [$older => 'x', $newer => 'x', 'kept' => 1]))->toBe([$newer => 'x', 'kept' => 1]);
    }
})->with([['status', 'http.response.status_code'], ['host', 'server.address']])->with('request rules')->with(['otel', 'legacy']);

it('denies a field at any depth on a request line, and checks its shape by its path', function (string $naming) {
    $line = ['status' => 500, 'order' => ['status' => 'paid', 'id' => 1], 'order.status' => 'paid'];
    config(['observability-log.naming' => $naming, 'observability-log.fields.never.fields' => ['http.response.status_code']]);

    expect(Pipeline::process('http.request', 'http.request', $line))->toBe(['order' => ['id' => 1]]);

    config(['observability-log.fields.never.fields' => [], 'observability-log.fields.shapes' => ['http.response.status_code' => '/\Aok\z/']]);

    expect(Pipeline::process('http.request', 'http.request', $line))->toBe(['order' => ['status' => 'paid', 'id' => 1], 'order.status' => 'paid']);
})->with(['otel', 'legacy']);

it('leaves a field alone on an outgoing line, which does not rename it', function (Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule('url.scheme')]);

    expect(Pipeline::process('http.outgoing', 'http.outgoing', ['scheme' => 'x']))->toBe(['scheme' => 'x']);
})->with('request rules')->with(['otel', 'legacy']);

it('lists a request field by its older name on the lines that rename it, and by its newer one while it is written', function (string $older, string $newer, Closure $list, string $naming) {
    foreach (['http.request', 'http.outgoing', 'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview'] as $kind) {
        if (! isset(Naming::map($kind)[$older])) {
            continue;
        }

        foreach ($naming === 'otel' ? [$older, $newer] : [$older] as $name) {
            config(['observability-log.naming' => $naming, 'observability-log.fields.enforce' => true, ...$list($name, $kind)]);

            expect(Pipeline::process($kind, $kind, [$older => '/x', 'stray' => 1]))->toBe([$naming === 'otel' ? $newer : $older => '/x']);
        }
    }
})->with('request names')->with('request lists')->with(['otel', 'legacy']);

it('lists only the field of that name on any other line', function (string $line, string $older, string $newer, Closure $list, string $naming) {
    $fields = [$older => 'x', $newer => 'y'];

    foreach ([$older, $newer] as $name) {
        config(['observability-log.naming' => $naming, 'observability-log.fields.enforce' => true, ...$list($name, $line)]);

        expect(FieldList::filter($line, $fields))->toBe([$name => $fields[$name]]);
    }
})->with([
    ['job.attempt', 'status', 'http.response.status_code'],
    ['schedule.task', 'status', 'http.response.status_code'],
    ['client.vital', 'host', 'server.address'],
    ['orders.placed', 'status', 'http.response.status_code'],
    ['orders.placed', 'url', 'url.full'],
    ['job.attempt', 'user_id', 'user.id'],
])->with('request lists')->with(['otel', 'legacy']);
