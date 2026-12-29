<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyList;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\LogRecordEncoder;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use Monolog\Level;
use Monolog\LogRecord;

class CodeDenyList implements DenyList
{
    public static string $name = '';

    public static string $line = '';

    public function fields(): array
    {
        return self::$line === '' ? [self::$name] : [];
    }

    public function values(): array
    {
        return [];
    }

    public function queryParameters(): array
    {
        return [];
    }

    public function lines(): array
    {
        return self::$line === '' ? [] : [self::$line => [self::$name]];
    }
}

/** @return array<string, mixed> */
function lineWithCode(string $kind, string $code = 'E42'): array
{
    $exception = ['class' => 'E', 'code' => $code];

    return Pipeline::process($kind, $kind, $kind === 'error.exception' ? $exception : ['exception' => $exception]);
}

beforeEach(function () {
    config(['observability-log.naming' => null]);
    DenyRules::flush();
});

dataset('lines with an exception', ['error.exception', 'job.attempt', 'schedule.task', 'http.outgoing']);

dataset('spellings of the code', ['php.exception.code', 'laravel.exception.code']);

it('writes the code as php.exception.code', function (string $kind) {
    expect(lineWithCode($kind))->toBe(['exception.type' => 'E', 'php.exception.code' => 'E42']);
})->with('lines with an exception');

it('sends the code as php.exception.code', function (string $kind) {
    $record = LogRecordEncoder::record(new LogRecord(new DateTimeImmutable, 'test', Level::Error, $kind, lineWithCode($kind)));

    expect(array_column($record['attributes'], 'key'))->toBe(['exception.type', 'php.exception.code']);
})->with('lines with an exception');

it('writes the code as code under legacy', function (string $kind) {
    config(['observability-log.naming' => 'legacy']);

    $line = lineWithCode($kind);

    expect($line['exception'] ?? $line)->toBe(['class' => 'E', 'code' => 'E42']);
})->with('lines with an exception');

it('keeps the code for a list in either spelling', function (string $kind, string $name, Closure $list) {
    config([
        'observability-log.fields.enforce' => true,
        'observability-log.fields.unlisted' => 'throw',
        'observability-log.fields.always' => ['exception.type'],
        ...$list($kind, $name),
    ]);

    expect(lineWithCode($kind))->toBe(['exception.type' => 'E', 'php.exception.code' => 'E42']);
})->with('lines with an exception')->with('spellings of the code')->with([
    'lines' => [fn (string $kind, string $name) => ['observability-log.fields.lines' => [$kind => [$name]]]],
    'add' => [fn (string $kind, string $name) => ['observability-log.fields.add' => [$kind => [$name]]]],
    'always' => [fn (string $kind, string $name) => ['observability-log.fields.always' => ['exception.type', $name]]],
]);

it('removes the code for a rule in either spelling', function (string $kind, string $name, Closure $rule, ?string $naming) {
    config(['observability-log.naming' => $naming, ...$rule($kind, $name)]);

    $line = lineWithCode($kind);

    expect($line['exception'] ?? $line)->toBe([$naming === 'legacy' ? 'class' : 'exception.type' => 'E']);
})->with('lines with an exception')->with('spellings of the code')->with([
    'never.fields' => [fn (string $kind, string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'never.fields in capitals' => [fn (string $kind, string $name) => ['observability-log.fields.never.fields' => [strtoupper($name)]]],
    'never.lines' => [fn (string $kind, string $name) => ['observability-log.fields.never.lines' => [$kind => [$name]]]],
    'shapes' => [fn (string $kind, string $name) => ['observability-log.fields.shapes' => [$name => '/\A\d+\z/']]],
    'the fields of a class' => [function (string $kind, string $name) {
        [CodeDenyList::$name, CodeDenyList::$line] = [$name, ''];

        return ['observability-log.fields.never.use' => [CodeDenyList::class]];
    }],
    'the lines of a class' => [function (string $kind, string $name) {
        [CodeDenyList::$name, CodeDenyList::$line] = [$name, $kind];

        return ['observability-log.fields.never.use' => [CodeDenyList::class]];
    }],
])->with([null, 'legacy']);

it('excepts the code from the value patterns in either spelling', function (string $kind, string $name, ?string $naming) {
    config([
        'observability-log.naming' => $naming,
        'observability-log.fields.never.values' => ['/E42/'],
        'observability-log.fields.never.values_except' => [$name],
    ]);

    $line = lineWithCode($kind);

    expect(($line['exception'] ?? $line)[$naming === 'legacy' ? 'code' : 'php.exception.code'] ?? null)->toBe('E42');
})->with('lines with an exception')->with('spellings of the code')->with([null, 'legacy']);

it('reaches the code of an exception object on a line of the application', function (string $name, Closure $rule) {
    config($rule($name));

    expect(FieldList::filter('orders.failed', ['exception' => ['class' => 'E', 'code' => 'E42']]))->toBe(['exception' => ['class' => 'E']]);
})->with('spellings of the code')->with([
    'never.fields' => [fn (string $name) => ['observability-log.fields.never.fields' => [$name]]],
    'shapes' => [fn (string $name) => ['observability-log.fields.shapes' => [$name => '/\A\d+\z/']]],
]);

it('still applies to a field the application itself writes in the older spelling', function () {
    $line = ['laravel.exception.code' => 'E42', 'kept' => 1];

    config(['observability-log.fields.never.fields' => ['laravel.exception.code']]);
    expect(FieldList::filter('orders.failed', $line))->toBe(['kept' => 1]);

    config(['observability-log.fields.never.fields' => [], 'observability-log.fields.shapes' => ['laravel.exception.code' => '/\A\d+\z/']]);
    expect(FieldList::filter('orders.failed', $line))->toBe(['kept' => 1]);

    config(['observability-log.fields.shapes' => [], 'observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['orders.failed' => ['laravel.exception.code', 'kept']]]);
    expect(FieldList::filter('orders.failed', $line))->toBe($line);
});

it('holds the code to the current spelling when a shape is given for both', function (array $shapes, string $kind, ?string $naming) {
    config(['observability-log.naming' => $naming, 'observability-log.fields.shapes' => $shapes]);

    $line = lineWithCode($kind);

    expect($line['exception'] ?? $line)->toHaveCount(2);
})->with([
    'older first' => [['laravel.exception.code' => '/\A\d+\z/', 'php.exception.code' => '/\AE\d+\z/']],
    'older last' => [['php.exception.code' => '/\AE\d+\z/', 'laravel.exception.code' => '/\A\d+\z/']],
])->with('lines with an exception')->with([null, 'legacy']);
