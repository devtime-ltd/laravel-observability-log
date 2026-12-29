<?php

use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;

it('checks a number or a boolean against a shape as its text', function (mixed $value, string $matching, string $other) {
    foreach ([['total' => $value], ['order' => ['total' => $value]]] as $line) {
        $path = isset($line['order']) ? 'order.total' : 'total';

        config(['observability-log.fields.shapes' => [$path => $matching]]);
        expect(FieldList::filter('orders.placed', $line))->toBe($line);

        config(['observability-log.fields.shapes' => [$path => $other]]);
        expect(FieldList::filter('orders.placed', $line))->toBe(isset($line['order']) ? ['order' => []] : []);
    }
})->with([
    'integer' => [3, '/3/', '/4/'],
    'negative integer' => [-3, '/\A-3\z/', '/\A\d+\z/'],
    'decimal' => [1.5, '/\A1\.5\z/', '/\A\d+\z/'],
    'true' => [true, '/\A1\z/', '/\A0\z/'],
    'false' => [false, '/\A\z/', '/\A1\z/'],
]);

it('drops a null or an array that has a shape', function (mixed $value) {
    config(['observability-log.fields.shapes' => ['total' => '/.*/', 'order.total' => '/.*/']]);

    expect(FieldList::filter('orders.placed', ['total' => $value, 'order' => ['total' => $value]]))->toBe(['order' => []]);
})->with([
    'null' => [null],
    'array' => [[3]],
]);

it('checks an object against a shape as its class name', function () {
    config(['observability-log.fields.shapes' => ['total' => '/\AstdClass\z/', 'other' => '/3/']]);

    expect(FieldList::filter('orders.placed', ['total' => (object) ['a' => 3], 'other' => (object) ['a' => 3]]))->toBe(['total' => 'stdClass']);
});

it('checks an integer exception code against a shape', function (string $kind, string $name, ?string $naming) {
    $line = function (string $pattern) use ($kind, $name, $naming) {
        config(['observability-log.naming' => $naming, 'observability-log.fields.shapes' => [$name => $pattern]]);
        $exception = ['class' => 'E', 'code' => 3];
        $line = Pipeline::process($kind, $kind, $kind === 'error.exception' ? $exception : ['exception' => $exception]);

        return $line['exception'] ?? $line;
    };
    [$class, $code] = $naming === 'legacy' ? ['class', 'code'] : ['exception.type', 'php.exception.code'];

    expect($line('/3/'))->toBe([$class => 'E', $code => 3])
        ->and($line('/4/'))->toBe([$class => 'E']);
})->with(['error.exception', 'job.attempt', 'schedule.task', 'http.outgoing'])
    ->with(['php.exception.code', 'laravel.exception.code'])
    ->with([null, 'legacy']);
