<?php

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

function scopeRecords(): array
{
    return app('log')->channel('scope-test')->getLogger()->getHandlers()[0]->getRecords();
}

function scopeRecord(string $message): ?\Monolog\LogRecord
{
    foreach (scopeRecords() as $record) {
        if ($record->message === $message) {
            return $record;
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
        'logging.channels.scope-test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.channel' => 'scope-test',
        'observability-log.requests.channel' => 'scope-test',
        'observability-log.fields.enforce' => true,
    ]);
});

describe('add', function () {
    it('merges onto a preset list', function () {
        config([
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.add' => ['http.request' => ['tenant_id']],
        ]);

        expect(FieldList::filter('http.request', ['method' => 'GET', 'tenant_id' => 't1', 'ip' => '203.0.113.9']))
            ->toBe(['method' => 'GET', 'tenant_id' => 't1']);
    });

    it('merges onto a lines list', function () {
        config([
            'observability-log.fields.lines' => ['flow.send' => ['flow']],
            'observability-log.fields.add' => ['flow.send' => ['step']],
        ]);

        expect(FieldList::filter('flow.send', ['flow' => 'f', 'step' => 's', 'email' => 'x']))
            ->toBe(['flow' => 'f', 'step' => 's']);
    });

    it('merges onto an alert', function () {
        config([
            'observability-log.alerts.names' => ['payments.rejected' => ['provider']],
            'observability-log.fields.add' => ['payments.rejected' => ['count']],
        ]);

        expect(FieldList::filter('payments.rejected', ['provider' => 'stripe', 'count' => 2, 'email' => 'x']))
            ->toBe(['provider' => 'stripe', 'count' => 2]);
    });

    it('gives a message with no other list a list of its own', function () {
        config(['observability-log.fields.add' => ['flow.send' => ['flow']]]);

        expect(FieldList::filter('flow.send', ['flow' => 'f', 'email' => 'x']))->toBe(['flow' => 'f']);
    });

    it('aliases added names under otel naming', function () {
        config([
            'observability-log.naming' => 'otel',
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.add' => ['http.request' => ['user_id', 'tenant_id']],
        ]);

        expect(FieldList::filter('http.request', ['http.request.method' => 'GET', 'user.id' => 7, 'tenant_id' => 't1', 'client.address' => 'x']))
            ->toBe(['http.request.method' => 'GET', 'user.id' => 7, 'tenant_id' => 't1']);
    });

    it('adds to a real request line', function () {
        config([
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.add' => ['http.request' => ['tenant_id']],
        ]);
        RequestSensor::extend(fn ($request, $response, array $entry) => $entry + ['tenant_id' => 't1', 'email' => 'a@example.com']);
        Route::middleware(RequestSensor::class)->get('/scoped', fn () => 'ok');

        $this->get('/scoped')->assertOk();

        $entry = scopeRecord('http.request')->context;

        expect($entry['tenant_id'])->toBe('t1')
            ->and($entry)->not->toHaveKeys(['email', 'ip', 'url']);
    });
});

describe('message patterns', function () {
    it('matches a lines key with a wildcard', function () {
        config(['observability-log.fields.lines' => ['Failed to fetch class availability: *' => ['studio_id']]]);

        expect(FieldList::filter('Failed to fetch class availability: timeout', ['studio_id' => 5, 'body' => 'x']))
            ->toBe(['studio_id' => 5]);
    });

    it('lets an exact key beat a pattern', function () {
        config(['observability-log.fields.lines' => [
            'sync.*' => ['pattern'],
            'sync.done' => ['exact'],
        ]]);

        expect(FieldList::filter('sync.done', ['pattern' => 1, 'exact' => 2]))->toBe(['exact' => 2]);
    });

    it('lets the longest matching pattern win', function () {
        config(['observability-log.fields.lines' => [
            'sync.*' => ['short'],
            'sync.users.*' => ['long'],
        ]]);

        expect(FieldList::filter('sync.users.done', ['short' => 1, 'long' => 2]))->toBe(['long' => 2])
            ->and(FieldList::filter('sync.posts.done', ['short' => 1, 'long' => 2]))->toBe(['short' => 1]);
    });

    it('matches add keys with a wildcard too', function () {
        config([
            'observability-log.fields.lines' => ['sync.*' => ['count']],
            'observability-log.fields.add' => ['sync.users.*' => ['team']],
        ]);

        expect(FieldList::filter('sync.users.done', ['count' => 1, 'team' => 'a', 'email' => 'x']))
            ->toBe(['count' => 1, 'team' => 'a']);
    });

    it('keeps only the always-allowed set when no pattern matches', function () {
        config(['observability-log.fields.lines' => ['sync.*' => ['count']]]);

        expect(FieldList::filter('import.done', ['count' => 1, 'trace_id' => 't']))->toBe(['trace_id' => 't']);
    });

    it('does not let a pattern replace a package kind\'s own list', function () {
        config([
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.lines' => ['http.*' => ['anything']],
        ]);

        expect(FieldList::filter('http.request', ['method' => 'GET', 'anything' => 1]))->toBe(['method' => 'GET']);
    });
});

describe('scope', function () {
    it('holds every record on a guarded channel to the list by default', function () {
        Context::add('email', 'a@example.com');
        $logger = Log::channel('scope-test');
        FieldList::guard($logger, 'scope-test');

        $logger->info('Failed to fetch class availability: timeout', ['studio_id' => 5]);

        $record = scopeRecords()[0];
        expect($record->context)->toBe([])
            ->and($record->extra)->toBe([]);
    });

    it('leaves a hand-written line with no list and its Context alone under package scope', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.preset' => 'strict',
        ]);
        Context::add('email', 'a@example.com');
        Route::middleware(RequestSensor::class)->get('/scoped', function () {
            Log::channel('scope-test')->info('Failed to fetch class availability: timeout', ['studio_id' => 5, 'body' => 'raw']);

            return 'ok';
        });

        $this->get('/scoped')->assertOk();

        $hand = scopeRecord('Failed to fetch class availability: timeout');
        $request = scopeRecord('http.request');

        expect($hand->context)->toBe(['studio_id' => 5, 'body' => 'raw'])
            ->and($hand->extra)->toBe(['email' => 'a@example.com'])
            ->and($request->context)->not->toHaveKeys(['email', 'ip', 'url'])
            ->and($request->context)->toHaveKey('method')
            ->and($request->extra)->toBe([]);
    });

    it('filters a hand-written line that has a list under package scope', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.lines' => ['Failed to fetch class availability: *' => ['studio_id']],
        ]);
        Context::add('email', 'a@example.com');
        $logger = Log::channel('scope-test');
        FieldList::guard($logger, 'scope-test');

        $logger->info('Failed to fetch class availability: timeout', ['studio_id' => 5, 'body' => 'raw']);

        $record = scopeRecords()[0];
        expect($record->context)->toBe(['studio_id' => 5])
            ->and($record->extra)->toBe([]);
    });

    it('still applies never and shapes to an untouched line', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.never' => ['fields' => ['due_month'], 'values' => ['/\A\d{4}-\d{2}\z/']],
            'observability-log.fields.shapes' => ['club_id' => '/\Aclub_[a-z]{4}\z/'],
        ]);
        Context::add('due_month', '2027-05');
        $logger = Log::channel('scope-test');
        FieldList::guard($logger, 'scope-test');

        $logger->info('hand.written', ['label' => '2027-05', 'club_id' => '2027-may', 'body' => 'raw']);

        $record = scopeRecords()[0];
        expect($record->context)->toBe(['body' => 'raw'])
            ->and($record->extra)->toBe([]);
    });

    it('does not throw for an untouched line under throw', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.unlisted' => 'throw',
        ]);
        Context::add('email', 'a@example.com');
        $logger = Log::channel('scope-test');
        FieldList::guard($logger, 'scope-test');

        $logger->info('hand.written', ['body' => 'raw', 'exception' => new RuntimeException('boom')]);

        $record = scopeRecords()[0];
        expect($record->context['body'])->toBe('raw')
            ->and($record->context['exception'])->toBeInstanceOf(RuntimeException::class)
            ->and($record->extra)->toBe(['email' => 'a@example.com']);
    });

    it('still throws on a never hit in an untouched line under throw', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never.fields' => ['due_month'],
        ]);
        $logger = Log::channel('scope-test');
        FieldList::guard($logger, 'scope-test');

        expect(fn () => $logger->info('hand.written', ['due_month' => '2027-05']))->toThrow(ForbiddenField::class);
    });

    it('still filters and throws for alerts and built-in lines under package scope', function () {
        config([
            'observability-log.fields.scope' => 'package',
            'observability-log.fields.unlisted' => 'throw',
        ]);

        expect(fn () => ObservabilityLog::emit('scheduler.heartbeat', ['wait_ms' => 3, 'email' => 'x']))
            ->toThrow(UnlistedField::class);
    });

    it('leaves a package kind with no preset alone under package scope', function () {
        config(['observability-log.fields.scope' => 'package']);

        expect(FieldList::filter('http.request', ['method' => 'GET', 'email' => 'x']))
            ->toBe(['method' => 'GET', 'email' => 'x']);

        config(['observability-log.fields.scope' => 'channel']);

        expect(FieldList::filter('http.request', ['method' => 'GET', 'email' => 'x']))->toBe([]);
    });
});
