<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;

const EXCEPTION_PARTS = ['class' => 'x', 'message' => 'x', 'file' => 'x', 'line' => 'x', 'code' => 'x'];

const EXCEPTION_NAMES = [
    'class' => 'exception.type',
    'message' => 'exception.message',
    'file' => 'code.file.path',
    'line' => 'code.line.number',
    'code' => 'php.exception.code',
];

beforeEach(fn () => DenyRules::flush());

dataset('exception parts', array_map(fn (string $older, string $newer) => [$older, $newer], array_keys(EXCEPTION_NAMES), EXCEPTION_NAMES));

dataset('exception rules', [
    'deny' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'deny on some lines' => [fn (string $name) => ['observability-log.fields.never.lines' => ['*' => [$name]]]],
    'shape' => [fn (string $name) => ['observability-log.fields.shapes' => [$name => '/\Aok\z/']]],
]);

it('reaches the exception on every line that has one', function (string $older, string $newer, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($newer)]);

    $flat = Pipeline::process('error.exception', 'error.exception', EXCEPTION_PARTS);
    $left = $naming === 'otel' ? array_diff(EXCEPTION_NAMES, [$newer]) : array_diff(array_keys(EXCEPTION_NAMES), [$older]);
    expect(array_keys($flat))->toEqualCanonicalizing(array_values($left));

    foreach (['job.attempt', 'schedule.task', 'http.outgoing'] as $kind) {
        $line = Pipeline::process($kind, $kind, ['exception' => EXCEPTION_PARTS]);

        expect(array_keys($naming === 'otel' ? $line : $line['exception']))->toEqualCanonicalizing(array_values($left));
    }

    $object = FieldList::filter('orders.failed', ['exception' => EXCEPTION_PARTS]);
    expect($object['exception'])->toBe(array_diff_key(EXCEPTION_PARTS, [$older => true]));
})->with('exception parts')->with('exception rules')->with(['otel', 'legacy']);

it('reaches the exception by the older name of its line', function (string $older, string $newer, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($older)]);
    expect(Pipeline::process('error.exception', 'error.exception', EXCEPTION_PARTS))->not->toHaveKey($older)->not->toHaveKey($newer)->toHaveCount(4);

    config($rule('exception.'.$older));
    $line = Pipeline::process('job.attempt', 'job.attempt', ['exception' => EXCEPTION_PARTS]);
    expect($naming === 'otel' ? $line : $line['exception'])->not->toHaveKey($older)->not->toHaveKey($newer)->toHaveCount(4);
})->with('exception parts')->with('exception rules')->with(['otel', 'legacy']);

it('leaves another field of the older name alone', function (string $older, string $newer, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($newer)]);

    foreach (['job.queued', 'job.attempt', 'client.error', 'orders.placed'] as $name) {
        expect(FieldList::filter($name, [$older => 'x', 'item' => [$older => 'x'], 'list' => [[$older => 'x']], 'item.'.$older => 'x']))
            ->toBe([$older => 'x', 'item' => [$older => 'x'], 'list' => [[$older => 'x']], 'item.'.$older => 'x']);
    }
})->with([['class', 'exception.type'], ['file', 'code.file.path'], ['line', 'code.line.number'], ['code', 'php.exception.code']])->with('exception rules')->with(['otel', 'legacy']);

it('keeps the class of a job whose exception is denied its type', function (string $name, Closure $rule, string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($name)]);

    $line = Pipeline::process('job.attempt', 'job.attempt', ['class' => 'SendInvoice', 'exception' => ['class' => 'E', 'message' => 'm']]);

    expect($line)->toBe($naming === 'otel'
        ? ['class' => 'SendInvoice', 'exception.message' => 'm']
        : ['class' => 'SendInvoice', 'exception' => ['message' => 'm']]);
})->with(['exception.type', 'exception.class'])->with('exception rules')->with(['otel', 'legacy']);

it('reads a shape for class on a job line as the job class', function () {
    config(['observability-log.naming' => 'otel', 'observability-log.fields.shapes' => ['class' => '/\ASend/']]);

    expect(Pipeline::process('job.attempt', 'job.attempt', ['class' => 'SendInvoice', 'exception' => ['class' => 'E']]))
        ->toBe(['class' => 'SendInvoice', 'exception.type' => 'E'])
        ->and(Pipeline::process('job.queued', 'job.queued', ['class' => 'Other']))->toBe([]);
});

it('denies a part of an exception wherever the exception is', function (string $name) {
    config(['observability-log.fields.never.fields' => [$name]]);
    $e = new RuntimeException('secret', 0, new LogicException('secret'));

    $line = FieldList::filter('orders.failed', ['exception' => $e, 'reason' => $e, 'deep' => ['list' => [$e]], 'note' => 'kept']);

    expect(json_encode($line))->not->toContain('secret')
        ->and($line['note'])->toBe('kept')
        ->and($line['reason'])->toHaveKey('class')
        ->and($line['reason']['previous'][0])->toHaveKey('class')->not->toHaveKey('message')
        ->and(json_encode(Pipeline::process('error.exception', 'error.exception', ['message' => 'secret', 'previous' => [['class' => 'E', 'message' => 'secret']]])))
        ->toBe(json_encode(['previous' => [['class' => 'E']]]));
})->with(['exception.message']);

it('denies a part of an exception written with dots', function () {
    config(['observability-log.fields.never.fields' => ['exception.type']]);

    expect(FieldList::filter('orders.failed', ['exception.class' => 'E', 'exception.previous.class' => 'E', 'data.exception.class' => 'E', 'job.class' => 'kept']))
        ->toBe(['job.class' => 'kept']);
});

it('reaches the frames of a structured trace on error.exception', function () {
    config(['observability-log.fields.never.fields' => ['exception.type']]);

    expect(Pipeline::process('error.exception', 'error.exception', ['class' => 'E', 'trace' => [['class' => 'OrderController', 'function' => 'show']]]))
        ->toBe(['trace' => [['function' => 'show']]]);
});
