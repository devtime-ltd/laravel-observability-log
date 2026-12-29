<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Deny\InvalidDenyList;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

function valuesExcept(array $except, array $never = []): void
{
    DenyRules::flush();
    config(['observability-log.fields.never' => ['values' => ['/@/'], 'values_except' => $except, ...$never]]);
}

it('keeps a field the patterns do not apply to, in either naming and at any depth', function (string $name) {
    valuesExcept([$name]);

    expect(FieldList::filter('m', [
        'message' => 'a@b',
        'exception.message' => 'a@b',
        'previous' => [['message' => 'a@b', 'class' => 'a@b']],
        'other' => 'a@b',
    ]))->toBe(['message' => 'a@b', 'exception.message' => 'a@b', 'previous' => [['message' => 'a@b']]]);
})->with(['message', 'exception.message', 'Exception.Message']);

it('changes nothing while it is empty', function () {
    valuesExcept([]);

    expect(FieldList::filter('m', ['message' => 'a@b', 'ok' => 1]))->toBe(['ok' => 1]);
});

it('covers what is beneath the field', function () {
    valuesExcept(['member']);

    expect(FieldList::filter('m', ['member' => ['notes' => ['a@b']], 'member.note' => 'a@b', 'members' => 'a@b']))
        ->toBe(['member' => ['notes' => ['a@b']], 'member.note' => 'a@b']);
});

it('holds an ordinary word to the lines that rename it', function () {
    valuesExcept(['exception.type']);

    expect(FieldList::filter('error.exception', ['class' => 'a@b']))->toBe(['class' => 'a@b'])
        ->and(FieldList::filter('job.queued', ['class' => 'a@b']))->toBe([]);
});

it('leaves the other rules in place', function () {
    valuesExcept(['message', 'note', 'url'], [
        'fields' => ['note'],
        'lines' => ['quiet' => ['message']],
        'query_parameters' => ['token'],
    ]);
    config(['observability-log.fields.shapes' => ['code_message' => '/\Ax\z/', 'exception.message' => '/\Aa/']]);

    expect(FieldList::filter('m', ['message' => 'a@b', 'note' => 'a@b', 'url' => 'https://h.test/@x?token=1']))
        ->toBe(['message' => 'a@b', 'url' => 'https://h.test/@x?token=[redacted]'])
        ->and(FieldList::filter('quiet', ['message' => 'a@b']))->toBe([])
        ->and(FieldList::filter('m', ['message' => 'b@b']))->toBe([]);
});

it('applies to an exception object on a hand-written line', function () {
    valuesExcept(['message']);

    expect(FieldList::filter('m', ['exception' => new RuntimeException('a@b')])['exception']['message'])->toBe('a@b');
});

it('applies to the resource', function () {
    valuesExcept(['service.name']);

    expect(FieldList::filterResource('m', ['service.name' => 'a@b', 'service.version' => 'a@b']))->toBe(['service.name' => 'a@b']);
});

it('still cuts a long value the patterns no longer remove', function () {
    config(['observability-log.header_value_max_length' => 5, 'observability-log.capture_headers' => true]);
    $request = Request::create('/', server: ['HTTP_X_NOTE' => 'abcdefgh@i']);

    valuesExcept([]);
    expect(RequestContext::headers($request)['x-note'])->toBe('abcdefgh@i');

    valuesExcept(['x-note']);
    expect(RequestContext::headers($request)['x-note'])->toBe('abcde')
        ->and(FieldList::deniesValue('a@b', 'error_message', 'client.error'))->toBeTrue();

    valuesExcept(['message']);
    config(['observability-log.naming' => 'otel']);
    expect(FieldList::deniesValue('a@b', 'error_message', 'client.error'))->toBeFalse();
});

it('has to be a list of names', function () {
    valuesExcept(['']);

    DenyRules::assertValid();
})->throws(InvalidDenyList::class, 'values_except');

it('holds for what is sent through the export', function () {
    valuesExcept(['exception.message']);
    $server = ExportStubServer::shared();
    $server->forget();
    config([
        'logging.channels.lines' => ['driver' => ExportHandler::DRIVER, 'endpoint' => $server->url(), 'compression' => 'none'],
        'observability-log.channel' => 'lines',
    ]);

    FieldList::guardChannels();
    Log::channel('lines')->error('orders.failed', ['exception' => new RuntimeException('kept@text'), 'note' => 'lost@text']);
    ExportHandler::flushAll();

    expect($server->received()['body'])->toContain('kept@text')->not->toContain('lost@text');
});

afterAll(fn () => ExportStubServer::stopShared());
