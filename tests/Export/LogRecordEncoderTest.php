<?php

use DevtimeLtd\LaravelObservabilityLog\Export\LogRecordEncoder;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use Monolog\Level;
use Monolog\LogRecord;

const EXPORT_TRACE_ID = '4bf92f3577b34da6a3ce929d0e0e4736';
const EXPORT_SPAN_ID = '05c8d74ddc85697b';

function exportFixture(string $name): string
{
    return file_get_contents(__DIR__.'/../Fixtures/export/'.$name.'.json');
}

function exportLine(string $message = 'orders.placed', array $context = [], array $extra = [], Level $level = Level::Info): LogRecord
{
    return new LogRecord(new DateTimeImmutable('2026-12-29T10:49:46.185269+00:00'), 'test', $level, $message, $context, $extra);
}

/** @return array<string, mixed> */
function exportAttributes(array $entry): array
{
    return array_column($entry['attributes'], 'value', 'key');
}

function exportExceptionFrom(string $secret): RuntimeException
{
    return new RuntimeException('boom');
}

it('encodes the worked example exactly', function () {
    $line = json_decode(exportFixture('http-request.line'), true, flags: JSON_THROW_ON_ERROR);
    $record = new LogRecord(
        new DateTimeImmutable($line['_time']),
        $line['channel'],
        Level::fromName($line['level']),
        $line['message'],
        $line['context'],
        $line['extra'],
    );
    $resource = array_intersect_key($line['context'], array_flip(LogRecordEncoder::RESOURCE_FIELDS));

    $expected = json_decode(exportFixture('http-request.request'), flags: JSON_THROW_ON_ERROR);
    $expected->resourceLogs[0]->scopeLogs[0]->scope->version = LogRecordEncoder::scopeVersion();

    $request = ['resourceLogs' => [LogRecordEncoder::resourceLogs($resource, [LogRecordEncoder::record($record)])]];

    expect(json_encode($request))->toBe(json_encode($expected));
});

it('maps every level', function (Level $level, int $number, string $text) {
    $entry = LogRecordEncoder::record(exportLine(level: $level));

    expect($entry['severityNumber'])->toBe($number)
        ->and($entry['severityText'])->toBe($text);
})->with([
    [Level::Debug, 5, 'DEBUG'],
    [Level::Info, 9, 'INFO'],
    [Level::Notice, 10, 'NOTICE'],
    [Level::Warning, 13, 'WARNING'],
    [Level::Error, 17, 'ERROR'],
    [Level::Critical, 18, 'CRITICAL'],
    [Level::Alert, 19, 'ALERT'],
    [Level::Emergency, 21, 'EMERGENCY'],
]);

it('lifts valid ids from the context or extra', function (array $context, array $extra) {
    $entry = LogRecordEncoder::record(exportLine(context: $context, extra: $extra));

    expect($entry['traceId'])->toBe(EXPORT_TRACE_ID)
        ->and($entry['spanId'])->toBe(EXPORT_SPAN_ID)
        ->and($entry['flags'])->toBe(1)
        ->and($entry['attributes'])->toBe([]);
})->with([
    'context' => [['trace_id' => EXPORT_TRACE_ID, 'span_id' => EXPORT_SPAN_ID], []],
    'extra' => [[], ['trace_id' => EXPORT_TRACE_ID, 'span_id' => EXPORT_SPAN_ID]],
    'both' => [['trace_id' => EXPORT_TRACE_ID, 'span_id' => EXPORT_SPAN_ID], ['trace_id' => EXPORT_TRACE_ID]],
    'null in the context' => [['trace_id' => null, 'span_id' => EXPORT_SPAN_ID], ['trace_id' => EXPORT_TRACE_ID]],
]);

it('keeps an invalid trace id, and its span id, as attributes', function (mixed $traceId) {
    $entry = LogRecordEncoder::record(exportLine(context: ['trace_id' => $traceId, 'span_id' => EXPORT_SPAN_ID]));

    expect($entry)->not->toHaveKeys(['traceId'])
        ->and($entry)->not->toHaveKeys(['spanId'])
        ->and($entry)->not->toHaveKeys(['flags'])
        ->and(array_keys(exportAttributes($entry)))->toBe(['trace_id', 'span_id']);
})->with([
    'hyphenated UUID' => ['4bf92f35-77b3-4da6-a3ce-929d0e0e4736'],
    'short' => ['4bf92f35'],
    'all zeros' => [str_repeat('0', 32)],
    'uppercase' => [strtoupper(EXPORT_TRACE_ID)],
    'trailing newline' => [EXPORT_TRACE_ID."\n"],
    'integer' => [42],
]);

it('keeps an invalid span id as an attribute beside a valid trace id', function (string $spanId) {
    $entry = LogRecordEncoder::record(exportLine(context: ['trace_id' => EXPORT_TRACE_ID, 'span_id' => $spanId]));

    expect($entry['traceId'])->toBe(EXPORT_TRACE_ID)
        ->and($entry)->not->toHaveKeys(['spanId'])
        ->and(exportAttributes($entry))->toBe(['span_id' => ['stringValue' => $spanId]]);
})->with(['short' => ['05c8'], 'all zeros' => [str_repeat('0', 16)], 'uppercase' => [strtoupper(EXPORT_SPAN_ID)]]);

it('keeps a span id without a trace id as an attribute', function () {
    $entry = LogRecordEncoder::record(exportLine(context: ['span_id' => EXPORT_SPAN_ID]));

    expect($entry)->not->toHaveKeys(['spanId'])
        ->and(exportAttributes($entry))->toBe(['span_id' => ['stringValue' => EXPORT_SPAN_ID]]);
});

it('names the line in eventName and body', function (string $name) {
    $entry = LogRecordEncoder::record(exportLine($name));

    expect($entry['eventName'])->toBe($name)
        ->and($entry['body'])->toBe(['stringValue' => $name]);
})->with([
    'http.request', 'http.outgoing', 'job.queued', 'job.attempt', 'console.command', 'schedule.task',
    'error.exception', 'client.error', 'client.vital', 'client.action', 'client.pageview',
    'scheduler.heartbeat', 'queue.heartbeat', ObservabilityLog::TEST_ALERT, 'orders.export.finished',
    'longest' => ['a.'.str_repeat('b', 254)],
]);

it('writes other messages to the body alone', function (string $message) {
    $entry = LogRecordEncoder::record(exportLine($message));

    expect($entry)->not->toHaveKeys(['eventName'])
        ->and($entry['body'])->toBe(['stringValue' => $message]);
})->with([
    'free text' => ['Payment 123 failed'],
    'sentence' => ['failed.'],
    'single word' => ['request'],
    'upper case' => ['Http.request'],
    'leading digit' => ['1.request'],
    'empty segment' => ['http..request'],
    'trailing newline' => ["http.request\n"],
    'empty' => [''],
    'too long' => ['a.'.str_repeat('b', 255)],
]);

it('replaces invalid UTF-8 in the body', function () {
    expect(LogRecordEncoder::record(exportLine("bad \xff"))['body'])->toBe(['stringValue' => "bad \u{FFFD}"]);
});

it('prefers the context when both hold a key', function () {
    $entry = LogRecordEncoder::record(exportLine(context: ['tenant' => 'a'], extra: ['tenant' => 'b', 'region' => 'eu']));

    expect(exportAttributes($entry))->toBe(['tenant' => ['stringValue' => 'a'], 'region' => ['stringValue' => 'eu']]);
});

it('gives a hand-written exception the standard names and no arguments', function () {
    $entry = LogRecordEncoder::record(exportLine('Payment failed', ['exception' => exportExceptionFrom('hunter2')]));
    $attributes = exportAttributes($entry);

    expect(array_keys($attributes))->toBe(['exception.type', 'exception.message', 'exception.stacktrace'])
        ->and($attributes['exception.type'])->toBe(['stringValue' => 'RuntimeException'])
        ->and($attributes['exception.message'])->toBe(['stringValue' => 'boom'])
        ->and($attributes['exception.stacktrace']['stringValue'])->toContain('exportExceptionFrom()')
        ->and(json_encode($entry))->not->toContain('hunter2');
});

it('leaves an exception written as an array alone', function () {
    $entry = LogRecordEncoder::record(exportLine(context: ['exception' => ['class' => 'X']]));

    expect(array_keys(exportAttributes($entry)))->toBe(['exception']);
});

it('gives the array the deny rules make of an exception the same names, and nothing else', function (array $denied, array $names) {
    config(['observability-log.fields.never.fields' => $denied]);
    $exception = new RuntimeException('boom', 7, new LogicException('underneath'));
    $fields = FieldList::filter('Payment failed', ['exception' => $exception]);

    $entry = LogRecordEncoder::record(exportLine('Payment failed', $fields));

    expect($fields['exception'])->toBeArray()
        ->and(array_keys(exportAttributes($entry)))->toBe($names)
        ->and(json_encode($entry))->not->toContain('underneath');
})->with([
    'something else denied' => [['password'], ['exception.type', 'exception.message', 'exception.stacktrace']],
    'message denied' => [['exception.message'], ['exception.type', 'exception.stacktrace']],
    'stack denied' => [['exception.stacktrace'], ['exception.type', 'exception.message']],
]);

it('keeps the exception a sensor writes under legacy naming', function () {
    $exception = ['class' => 'X', 'message' => 'boom', 'file' => '/a.php', 'line' => 3, 'code' => 0];
    $entry = null;

    FieldList::writing('job.attempt', 'job.attempt', function () use (&$entry, $exception) {
        $entry = LogRecordEncoder::record(exportLine('job.attempt', ['exception' => $exception]));
    });

    expect(array_keys(exportAttributes($entry)))->toBe(['exception']);
});

it('leaves the schema address out under legacy naming', function () {
    $entry = LogRecordEncoder::resourceLogs(['service.name' => 'shop-api'], [], legacyNaming: true);

    expect($entry)->not->toHaveKeys(['schemaUrl'])
        ->and($entry['scopeLogs'][0])->not->toHaveKeys(['schemaUrl']);
});

it('names the package and its version in the scope', function () {
    expect(LogRecordEncoder::resourceLogs([], [])['scopeLogs'][0]['scope'])->toBe([
        'name' => 'devtime-ltd/laravel-observability-log',
        'version' => LogRecordEncoder::scopeVersion(),
    ])->and(LogRecordEncoder::scopeVersion())->not->toBe('');
});
