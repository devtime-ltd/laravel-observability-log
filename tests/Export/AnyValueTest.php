<?php

use DevtimeLtd\LaravelObservabilityLog\Export\AnyValue;
use Monolog\Level;

enum AnyValueTestUnit
{
    case First;
}

function anyValueJson(mixed $value): string
{
    return json_encode(AnyValue::from($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function anyValueThrowing(): JsonSerializable
{
    return new class implements JsonSerializable
    {
        public function jsonSerialize(): mixed
        {
            throw new RuntimeException('no');
        }
    };
}

it('encodes each kind of value', function (mixed $value, string $json) {
    expect(anyValueJson($value))->toBe($json);
})->with([
    'string' => ['x', '{"stringValue":"x"}'],
    'empty string' => ['', '{"stringValue":""}'],
    'numeric string' => ['200', '{"stringValue":"200"}'],
    'multibyte string' => ['café', '{"stringValue":"café"}'],
    'invalid UTF-8' => ["a\xffb", "{\"stringValue\":\"a\u{FFFD}b\"}"],
    'int' => [200, '{"intValue":"200"}'],
    'negative int' => [-1, '{"intValue":"-1"}'],
    'largest int' => [PHP_INT_MAX, '{"intValue":"9223372036854775807"}'],
    'smallest int' => [PHP_INT_MIN, '{"intValue":"-9223372036854775808"}'],
    'float' => [4.47, '{"doubleValue":4.47}'],
    'NaN' => [NAN, '{"doubleValue":"NaN"}'],
    'infinity' => [INF, '{"doubleValue":"Infinity"}'],
    'negative infinity' => [-INF, '{"doubleValue":"-Infinity"}'],
    'true' => [true, '{"boolValue":true}'],
    'false' => [false, '{"boolValue":false}'],
    'list' => [['a', 1], '{"arrayValue":{"values":[{"stringValue":"a"},{"intValue":"1"}]}}'],
    'empty array' => [[], '{"arrayValue":{"values":[]}}'],
    'null in a list' => [['a', null, 'b'], '{"arrayValue":{"values":[{"stringValue":"a"},{},{"stringValue":"b"}]}}'],
    'keyed array' => [['a' => 1], '{"kvlistValue":{"values":[{"key":"a","value":{"intValue":"1"}}]}}'],
    'null in a keyed array' => [['a' => null], '{"kvlistValue":{"values":[{"key":"a","value":{}}]}}'],
    'empty key in a keyed array' => [['' => 1], '{"kvlistValue":{"values":[{"key":"","value":{"intValue":"1"}}]}}'],
    'integer keys' => [[3 => 'c'], '{"kvlistValue":{"values":[{"key":"3","value":{"stringValue":"c"}}]}}'],
    'list of maps' => [[['sql' => 'select 1']], '{"arrayValue":{"values":[{"kvlistValue":{"values":[{"key":"sql","value":{"stringValue":"select 1"}}]}}]}}'],
]);

it('encodes objects', function (Closure $value, string $json) {
    expect(anyValueJson($value()))->toBe($json);
})->with([
    'date' => [fn () => new DateTimeImmutable('2026-12-29T10:49:46+00:00'), '{"stringValue":"2026-12-29T10:49:46+00:00"}'],
    'JsonSerializable' => [fn () => collect(['a' => 1]), '{"kvlistValue":{"values":[{"key":"a","value":{"intValue":"1"}}]}}'],
    'Stringable' => [fn () => str('x'), '{"stringValue":"x"}'],
    'backed enum' => [fn () => Level::Info, '{"intValue":"200"}'],
    'plain enum' => [fn () => AnyValueTestUnit::First, '{"stringValue":"First"}'],
    'any other object' => [fn () => new ArrayObject, '{"stringValue":"ArrayObject"}'],
]);

it('survives an object that cannot be serialised', function () {
    expect(AnyValue::from(anyValueThrowing())['stringValue'])->toStartWith('JsonSerializable@anonymous');
});

it('encodes a resource handle as text', function () {
    expect(AnyValue::from(fopen('php://memory', 'r')))->toBe(['stringValue' => 'resource (stream)']);
});

it('stops at a value that contains itself', function () {
    $value = ['name' => 'x'];
    $value['self'] = &$value;

    expect(anyValueJson($value))->toContain('[nested too deeply]');
});

it('leaves out nulls and empty keys at the top level', function () {
    expect(AnyValue::attributes(['referer' => null, '' => 'x', 'status' => 200]))
        ->toBe([['key' => 'status', 'value' => ['intValue' => '200']]]);
});

it('writes attribute keys as valid, unique strings', function () {
    expect(AnyValue::attributes(["a\xff" => 1, "a\xfe" => 2, 7 => 3]))->toBe([
        ['key' => "a\u{FFFD}", 'value' => ['intValue' => '1']],
        ['key' => '7', 'value' => ['intValue' => '3']],
    ]);
});

it('gives a nested exception the three standard names', function () {
    $pairs = AnyValue::from(['cause' => new RuntimeException('boom')])['kvlistValue']['values'][0]['value']['kvlistValue']['values'];

    expect(array_column($pairs, 'key'))->toBe(['exception.type', 'exception.message', 'exception.stacktrace']);
});

it('cuts a long stack at the configured size', function () {
    config(['observability-log.exceptions.trace_string_max_bytes' => 200]);

    expect(AnyValue::exception(new RuntimeException('boom'))['exception.stacktrace'])
        ->toEndWith("\n... [truncated at 200 bytes]")
        ->and(strlen(AnyValue::exception(new RuntimeException('boom'))['exception.stacktrace']))->toBeLessThan(240);
});
