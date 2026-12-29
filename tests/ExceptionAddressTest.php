<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\Export\AnyValue;
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\ThrowableFields;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Http;
use Monolog\Handler\TestHandler;

const CALLED = 'https://jane:hunter2@api.example.com/v1?api_key=secret#frag';

beforeEach(function () {
    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);
    ExceptionSensor::message(null);
});

it('keeps only the address in the message of a failure of the HTTP client', function (Throwable $e) {
    expect(QueryMessage::for($e))->toContain('https://api.example.com/v1')
        ->not->toContain('secret')->not->toContain('frag')->not->toContain('jane')->not->toContain('hunter2');
})->with([
    'connection' => fn () => new ConnectionException('cURL error 7 for '.CALLED),
    'response' => fn () => new RequestException(new ClientResponse(new PsrResponse(500, [], 'No such page: '.CALLED))),
    'Guzzle connection' => fn () => new ConnectException('cURL error 7 for '.CALLED, new PsrRequest('GET', CALLED)),
    'Guzzle response' => fn () => GuzzleRequestException::create(new PsrRequest('GET', CALLED), new PsrResponse(404)),
    'copied by the exception around it' => fn () => new RuntimeException('Sync failed: cURL error 7 for '.CALLED, 0, new LogicException('x', 0, new ConnectionException('cURL error 7 for '.CALLED))),
]);

it('keeps the query string, and never the login, when the outgoing sensor captures it', function () {
    config(['observability-log.outgoing_http.capture_query_string' => true]);

    expect(QueryMessage::for(new ConnectionException('Failed for '.CALLED)))->toBe('Failed for https://api.example.com/v1?api_key=secret#frag');
});

it('cleans a long message', function (string $unit) {
    $message = 'https://'.str_repeat($unit, 100_000).'@x.test/?key=secret';

    expect(QueryMessage::for(new ConnectionException($message)))->not->toBe('')->not->toContain('secret');
})->with(['a', 'a@', 'https://', '?']);

it('cleans the message of an exception of any class', function (Throwable $e) {
    expect(QueryMessage::for($e))->toContain('api.example.com')->not->toContain('secret')->not->toContain('hunter2')->not->toContain('jane');
})->with([
    'one of the application' => fn () => new RuntimeException('Bad link '.CALLED),
    'a copy that keeps no previous' => fn () => new LogicException('Sync failed: cURL error 7 for '.CALLED),
    'a copy cut short' => fn () => new RuntimeException('Sync failed: '.substr(CALLED, 0, -7), 0, new ConnectionException(CALLED)),
    'a password with a slash' => fn () => new RuntimeException('Bad link https://jane:hunter2/x?y@api.example.com/v1?key=secret'),
]);

it('removes the login from an address of any scheme, and the query string where it is a web address', function (string $message, string $expected) {
    expect(QueryMessage::for(new RuntimeException($message)))->toBe($expected);
})->with([
    ['Connection refused [redis://jane:hunter2@h.test:6379/0?timeout=2]', 'Connection refused [redis://h.test:6379/0?timeout=2]'],
    ['tls://:hunter2@h.test:6380 timed out', 'tls://h.test:6380 timed out'],
    ['pgsql+ssl://jane:hunter/2@h.test/app', 'pgsql+ssl://h.test/app'],
    ['"MYSQL:\/\/jane:hunter2@h.test\/app"', '"MYSQL:\/\/h.test\/app"'],
    ['wss://jane:hunter2@h.test/socket?key=secret#top', 'wss://h.test/socket'],
    ['ws://h.test/socket?key=secret closed', 'ws://h.test/socket closed'],
    ['file:///srv/a@b?c', 'file:///srv/a@b?c'],
]);

it('keeps the query string of a web socket address when the outgoing sensor captures it', function () {
    config(['observability-log.outgoing_http.capture_query_string' => true]);

    expect(QueryMessage::for(new RuntimeException('wss://jane:hunter2@h.test/socket?key=1')))->toBe('wss://h.test/socket?key=1');
});

it('leaves text that is no address alone, and an address with nothing to hide', function (string $message) {
    expect(QueryMessage::for(new RuntimeException($message)))->toBe($message);
})->with(['Is it? Yes #4, says jane@example.com', 'See https://example.com:8443/a@b/c and http://[::1]:80/x@y', 'Class a::b@c']);

it('holds for an address the HTTP client could not read', function () {
    $e = null;

    try {
        Http::get('http://jane:hunter2@h.test:99999/a?api_key=secret');
    } catch (Throwable $e) {
    }

    $line = reportedExceptionLine($e);

    expect($e)->toBeInstanceOf(Throwable::class)
        ->and(json_encode([$line['message'], $line['previous'] ?? null]))->not->toContain('secret')->not->toContain('hunter2');
});

it('holds for error.exception and its previous chain', function (bool $mask) {
    $line = reportedExceptionLine(
        new RuntimeException('Sync failed', 0, new ConnectionException('Failed for '.CALLED, 0, new ConnectException('Failed for '.CALLED, new PsrRequest('GET', CALLED)))),
        ['observability-log.exceptions.mask_query_bindings' => $mask],
    );

    expect(array_column($line['previous'], 'message'))->toBe(['Failed for https://api.example.com/v1', 'Failed for https://api.example.com/v1']);

    $line = reportedExceptionLine(new ConnectionException('Failed for '.CALLED));

    expect($line['message'])->toBe('Failed for https://api.example.com/v1');
})->with(['bindings kept' => false, 'bindings masked' => true]);

it('holds for a request nobody caught', function () {
    try {
        Http::connectTimeout(1)->get('http://127.0.0.1:1/v1?api_key=secret');
    } catch (ConnectionException $e) {
    }

    $line = reportedExceptionLine($e);

    expect($line['message'])->toContain('http://127.0.0.1:1/v1')->and(json_encode([$line['message'], $line['previous'] ?? []]))->not->toContain('secret');
});

it('holds for a job and a scheduled task', function () {
    config([
        'observability-log.channel' => 'address-lines',
        'logging.channels.address-lines' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);
    $e = new ConnectionException('Failed for '.CALLED);
    $job = fakeJob();
    $task = new ScheduledEvent(new CacheEventMutex(app('cache')), 'php artisan sync');

    JobSensor::recordProcessing(new JobProcessing('redis', $job));
    JobSensor::recordExceptionOccurred(new JobExceptionOccurred('redis', $job, $e));
    ScheduledTaskSensor::recordStarting(new ScheduledTaskStarting($task));
    ScheduledTaskSensor::recordFailed(new ScheduledTaskFailed($task, $e));

    $records = app('log')->channel('address-lines')->getLogger()->getHandlers()[0]->getRecords();

    expect(array_map(fn ($record) => [$record->message, $record->context['exception']['message']], $records))->toBe([
        ['job.attempt', 'Failed for https://api.example.com/v1'],
        ['schedule.task', 'Failed for https://api.example.com/v1'],
    ]);
});

it('holds for an exception object on a hand-written line', function () {
    $e = new RuntimeException('Sync failed', 0, new ConnectionException('Failed for '.CALLED));

    expect(json_encode([ThrowableFields::for($e), AnyValue::exception($e->getPrevious())]))->not->toContain('secret')->not->toContain('jane');
});
