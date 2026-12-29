<?php

use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\ThrowingJob;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

function namingRecords(): array
{
    return app('log')->channel('naming-test')->getLogger()->getHandlers()[0]->getRecords();
}

function namingEntry(string $message): ?array
{
    foreach (namingRecords() as $record) {
        if ($record->message === $message) {
            return $record->context;
        }
    }

    return null;
}

beforeEach(function () {
    Context::flush();
    RequestSensor::using(null);
    RequestSensor::extend(null);
    RequestSensor::message(null);

    config([
        'logging.channels.naming-test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.requests.channel' => 'naming-test',
        'observability-log.exceptions.channel' => 'naming-test',
        'observability-log.jobs.channel' => 'naming-test',
        'queue.default' => 'sync',
    ]);

    Route::middleware(RequestSensor::class)->get('/users/{id}/posts/{post}', fn () => 'ok')->name('posts.show');
    Route::middleware(RequestSensor::class)->get('/', fn () => 'home');
});

describe('legacy naming', function () {
    it('leaves every field and adds no route pattern by default', function () {
        $this->get('/users/42/posts/7?q=1', ['User-Agent' => 'test-agent'])->assertOk();

        $entry = namingEntry('http.request');

        expect($entry)->toHaveKeys(['method', 'status', 'url', 'path', 'route', 'user_agent', 'ip', 'query_string'])
            ->not->toHaveKey('route_pattern')
            ->not->toHaveKey('http.request.method')
            ->not->toHaveKey('service.name');
    });

    it('adds the route pattern when the field list is enforced', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'standard',
        ]);

        $this->get('/users/42/posts/7')->assertOk();

        expect(namingEntry('http.request')['route_pattern'])->toBe('/users/{id}/posts/{post}');
    });
});

describe('service identity', function () {
    it('stamps the service fields under legacy naming', function () {
        config(['observability-log.service' => ['name' => 'shop', 'version' => '1.2.3', 'environment' => 'production']]);

        $this->get('/')->assertOk();

        $entry = namingEntry('http.request');

        expect($entry['service.name'])->toBe('shop')
            ->and($entry['service.version'])->toBe('1.2.3')
            ->and($entry['deployment.environment.name'])->toBe('production')
            ->and($entry)->toHaveKey('method');
    });

    it('leaves off a null or empty value', function () {
        config(['observability-log.service' => ['name' => 'shop', 'version' => '', 'environment' => null]]);

        $entry = Naming::apply('', ['a' => 1]);

        expect($entry)->toBe(['a' => 1, 'service.name' => 'shop']);
    });

    it('stamps the service fields under otel naming too', function () {
        config([
            'observability-log.naming' => 'otel',
            'observability-log.service.name' => 'shop',
        ]);

        expect(Naming::apply('console.command', ['command' => 'list']))
            ->toBe(['command' => 'list', 'service.name' => 'shop']);
    });
});

describe('otel naming', function () {
    beforeEach(function () {
        config(['observability-log.naming' => 'otel']);
    });

    it('renames the request fields to their semantic convention names', function () {
        $this->get('/users/42/posts/7?q=1', ['User-Agent' => 'test-agent'])->assertOk();

        $entry = namingEntry('http.request');

        expect($entry['http.request.method'])->toBe('GET')
            ->and($entry['http.response.status_code'])->toBe(200)
            ->and($entry['url.full'])->toBe('http://localhost/users/42/posts/7?q=1')
            ->and($entry['url.scheme'])->toBe('http')
            ->and($entry['server.address'])->toBe('localhost')
            ->and($entry['url.path'])->toBe('/users/42/posts/7')
            ->and($entry['url.query'])->toBe('q=1')
            ->and($entry['user_agent.original'])->toBe('test-agent')
            ->and($entry['client.address'])->toBe('127.0.0.1')
            ->and($entry['http.response.body.size'])->toBe(2)
            ->and($entry['http.route'])->toBe('/users/{id}/posts/{post}')
            ->and($entry['laravel.route.name'])->toBe('posts.show')
            ->and($entry)->toHaveKeys(['user.id', 'duration_ms', 'route_params', 'referer'])
            ->not->toHaveKeys(['method', 'status', 'url', 'route', 'route_pattern', 'user_id']);
    });

    it('writes the root route as a single slash', function () {
        $this->get('/')->assertOk();

        expect(namingEntry('http.request')['http.route'])->toBe('/');
    });

    it('writes a null route for a fallback route', function () {
        Route::fallback(fn () => response('missing', 404))->middleware(RequestSensor::class);

        $this->get('/nowhere/at/all')->assertNotFound();

        $entry = namingEntry('http.request');

        expect($entry)->toHaveKey('http.route')
            ->and($entry['http.route'])->toBeNull();
    });

    it('renames the exception fields', function () {
        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        $entry = namingEntry('error.exception');

        expect($entry['exception.type'])->toBe(RuntimeException::class)
            ->and($entry['exception.message'])->toBe('boom')
            ->and($entry['exception.stacktrace'])->toBeString()
            ->and($entry['code.file.path'])->toBe(__FILE__)
            ->and($entry['code.line.number'])->toBeInt()
            ->and($entry)->toHaveKey('php.exception.code')
            ->not->toHaveKeys(['class', 'message', 'trace', 'file', 'line', 'code', 'exception.code']);
    });

    it('keeps the array form of the trace under its own key', function () {
        config(['observability-log.exceptions.trace_args' => true]);

        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        $entry = namingEntry('error.exception');

        expect($entry['trace'])->toBeArray()
            ->and($entry)->not->toHaveKey('exception.stacktrace');
    });

    it('flattens a job attempt\'s exception', function () {
        try {
            Queue::push(new ThrowingJob);
        } catch (Throwable) {
        }

        $entry = namingEntry('job.attempt');

        expect($entry['exception.type'])->toBe(RuntimeException::class)
            ->and($entry['exception.message'])->toBe('boom from job')
            ->and($entry['code.file.path'])->toBeString()
            ->and($entry['code.line.number'])->toBeInt()
            ->and($entry['php.exception.code'])->toBe(0)
            ->and($entry)->not->toHaveKey('exception')
            ->and($entry)->toHaveKeys(['class', 'queue', 'status', 'duration_ms']);
    });

    it('renames the outgoing request fields and flattens a connection failure', function () {
        $entry = Naming::apply('http.outgoing', [
            'method' => 'GET',
            'url' => 'https://api.example.com/v1',
            'host' => 'api.example.com',
            'path' => '/v1',
            'status' => 200,
            'response_size' => 10,
            'duration_ms' => 1.5,
            'exception' => ['class' => 'E', 'message' => 'm', 'file' => 'f', 'line' => 1, 'code' => 7],
        ]);

        expect($entry)->toBe([
            'http.request.method' => 'GET',
            'url.full' => 'https://api.example.com/v1',
            'server.address' => 'api.example.com',
            'url.path' => '/v1',
            'http.response.status_code' => 200,
            'http.response.body.size' => 10,
            'duration_ms' => 1.5,
            'exception.type' => 'E',
            'exception.message' => 'm',
            'code.file.path' => 'f',
            'code.line.number' => 1,
            'php.exception.code' => 7,
        ]);
    });

    it('leaves kinds without convention names and unknown keys alone', function () {
        $command = ['command' => 'list', 'exit_code' => 0, 'status' => 'success'];
        $own = ['method' => 'x', 'status' => 'y'];

        expect(Naming::apply('console.command', $command))->toBe($command)
            ->and(Naming::apply('', $own))->toBe($own)
            ->and(Naming::apply('http.request', ['custom' => 1, 'session_id' => 's', 'pseudonym_id' => 'p']))
            ->toBe(['custom' => 1, 'session_id' => 's', 'pseudonym_id' => 'p']);
    });
});

describe('translate', function () {
    it('maps legacy list entries to their otel names per kind', function () {
        expect(Naming::translate('http.request', 'status'))->toBe('http.response.status_code')
            ->and(Naming::translate('http.request', 'route'))->toBe('laravel.route.name')
            ->and(Naming::translate('error.exception', 'trace'))->toBe('exception.stacktrace')
            ->and(Naming::translate('error.exception', 'user_id'))->toBe('user.id')
            ->and(Naming::translate('job.attempt', 'exception.class'))->toBe('exception.type')
            ->and(Naming::translate('job.attempt', 'exception.code'))->toBe('php.exception.code')
            ->and(Naming::translate('job.queued', 'class'))->toBe('class')
            ->and(Naming::translate('client.error', 'url'))->toBe('url.full')
            ->and(Naming::translate('client.error', 'host'))->toBe('host');
    });
});
