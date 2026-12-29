<?php

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    Context::flush();

    config([
        'observability-log.channel' => 'test-observability',
        'logging.channels.test-observability' => [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ],
    ]);
});

function emittedRecords(): array
{
    return app('log')->channel('test-observability')->getLogger()->getHandlers()[0]->getRecords();
}

describe('emit', function () {
    it('writes one entry named by the line at the top-level level', function () {
        ObservabilityLog::emit('flow.send.sent', ['flow' => 'welcome', 'count' => 3]);

        $records = emittedRecords();

        expect($records)->toHaveCount(1)
            ->and($records[0]->message)->toBe('flow.send.sent')
            ->and($records[0]->level->toPsrLogLevel())->toBe('info')
            ->and($records[0]->context)->toBe(['flow' => 'welcome', 'count' => 3]);
    });

    it('follows the configured top-level level', function () {
        config(['observability-log.level' => 'debug']);

        ObservabilityLog::emit('flow.tick');

        expect(emittedRecords()[0]->level->toPsrLogLevel())->toBe('debug');
    });

    it('writes at the level it is given', function () {
        ObservabilityLog::emit('flow.send.failed', [], 'warning');

        expect(emittedRecords()[0]->level->toPsrLogLevel())->toBe('warning');
    });

    it('does nothing when no channel is configured', function () {
        config(['observability-log.channel' => null]);

        Log::shouldReceive('channel')->never();
        Log::shouldReceive('stack')->never();

        ObservabilityLog::emit('flow.tick');
    });

    it('ignores a sensor channel and writes to the top-level one only', function () {
        config([
            'observability-log.channel' => null,
            'observability-log.requests.channel' => 'test-observability',
        ]);

        Log::shouldReceive('channel')->never();

        ObservabilityLog::emit('flow.tick');
    });

    it('writes to a stack when several channels are configured', function () {
        config(['observability-log.channel' => 'a,b']);

        $stack = Mockery::mock();
        $stack->shouldReceive('log')->once()->with('info', 'flow.tick', ['step' => 2]);

        Log::shouldReceive('stack')->with(['a', 'b'])->andReturn($stack);

        ObservabilityLog::emit('flow.tick', ['step' => 2]);
    });

    it('swallows logger errors and reports them', function () {
        config(['observability-log.channel' => 'broken']);

        Log::shouldReceive('channel')->with('broken')->andThrow(new RuntimeException('log broken'));
        Log::shouldReceive('error')->once()->with('[ObservabilityLog] log broken');

        ObservabilityLog::emit('flow.tick');
    });

    it('lets the field list exceptions through so a test fails', function (string $class) {
        config(['observability-log.channel' => 'strict']);

        $channel = Mockery::mock();
        $channel->shouldReceive('log')->andThrow(new $class('flow.tick', ['email']));

        Log::shouldReceive('channel')->with('strict')->andReturn($channel);

        ObservabilityLog::emit('flow.tick', ['email' => 'x']);
    })->with([UnlistedField::class, ForbiddenField::class])->throws(RuntimeException::class, 'email');
});

describe('the alert mark', function () {
    it('is not carried by emit', function () {
        ObservabilityLog::emit('flow.tick', ['alert' => true, 'count' => 1]);

        expect(emittedRecords()[0]->context)->toBe(['count' => 1]);
    });
});

describe('alert', function () {
    beforeEach(function () {
        config(['observability-log.alerts.names' => [
            'payments.webhook.rejected' => ['provider', 'count'],
        ]]);
    });

    it('writes a registered alert with its fields, marked, at the alert level', function () {
        ObservabilityLog::alert('payments.webhook.rejected', ['provider' => 'stripe', 'count' => 2]);

        $record = emittedRecords()[0];

        expect($record->message)->toBe('payments.webhook.rejected')
            ->and($record->level->toPsrLogLevel())->toBe('error')
            ->and($record->context)->toBe(['provider' => 'stripe', 'count' => 2, 'alert' => true]);
    });

    it('follows the configured alert level', function () {
        config(['observability-log.alerts.level' => 'critical']);

        ObservabilityLog::alert('payments.webhook.rejected');

        expect(emittedRecords()[0]->level->toPsrLogLevel())->toBe('critical');
    });

    it('drops fields the alert does not list, whether or not the field list is enforced', function (bool $enforce) {
        config(['observability-log.fields.enforce' => $enforce]);

        ObservabilityLog::alert('payments.webhook.rejected', ['provider' => 'stripe', 'email' => 'a@example.com']);

        expect(emittedRecords()[0]->context)->toBe(['provider' => 'stripe', 'alert' => true]);
    })->with([false, true]);

    it('throws on an unlisted field under unlisted=throw and writes nothing', function () {
        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => ObservabilityLog::alert('payments.webhook.rejected', ['provider' => 'stripe', 'email' => 'x']))
            ->toThrow(UnlistedField::class, 'email');

        expect(emittedRecords())->toBe([]);
    });

    it('still writes an unregistered alert, with no fields but the mark', function () {
        ObservabilityLog::alert('payments.unknown', ['provider' => 'stripe']);

        $record = emittedRecords()[0];

        expect($record->message)->toBe('payments.unknown')
            ->and($record->level->toPsrLogLevel())->toBe('error')
            ->and($record->context)->toBe(['alert' => true]);
    });

    it('throws on an unregistered alert under unlisted=throw', function () {
        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => ObservabilityLog::alert('payments.unknown'))
            ->toThrow(UnlistedField::class, 'payments.unknown');

        expect(emittedRecords())->toBe([]);
    });

    it('keeps the mark when a field tries to override it', function () {
        config(['observability-log.alerts.names' => ['flow.stuck' => ['alert', 'flow']]]);

        ObservabilityLog::alert('flow.stuck', ['alert' => false, 'flow' => 'welcome']);

        expect(emittedRecords()[0]->context)->toBe(['alert' => true, 'flow' => 'welcome']);
    });

    it('always registers the test alert and the heartbeat lines', function () {
        config(['observability-log.fields.unlisted' => 'throw']);

        ObservabilityLog::alert('alert.test');
        ObservabilityLog::alert('scheduler.heartbeat', ['wait_ms' => 1]);
        ObservabilityLog::alert('queue.heartbeat', ['wait_ms' => 5]);

        expect(array_map(fn ($record) => [$record->message, $record->context], emittedRecords()))->toBe([
            ['alert.test', ['alert' => true]],
            ['scheduler.heartbeat', ['wait_ms' => 1, 'alert' => true]],
            ['queue.heartbeat', ['wait_ms' => 5, 'alert' => true]],
        ]);
    });

    it('registers renamed heartbeat lines under their configured names', function () {
        config([
            'observability-log.heartbeat.message' => 'shop.scheduler.alive',
            'observability-log.heartbeat.queue_message' => 'shop.queue.alive',
        ]);

        expect(ObservabilityLog::alertNames())->toMatchArray([
            'alert.test' => [],
            'shop.scheduler.alive' => ['wait_ms'],
            'shop.queue.alive' => ['wait_ms'],
            'payments.webhook.rejected' => ['provider', 'count'],
        ]);
    });

    it('does nothing when no channel is configured', function () {
        config(['observability-log.channel' => null]);

        Log::shouldReceive('channel')->never();

        ObservabilityLog::alert('payments.webhook.rejected');
    });
});

describe('identity and trace', function () {
    it('sets and forgets the identity slots through Identity', function () {
        config([
            'observability-log.identity.session_id' => '/^[a-z0-9-]+$/',
            'observability-log.identity.pseudonym_id' => '/^[a-z0-9-]+$/',
        ]);

        ObservabilityLog::identify('sess-1', 'pseud-1');

        expect(Context::get('session_id'))->toBe('sess-1')
            ->and(Context::get('pseudonym_id'))->toBe('pseud-1');

        ObservabilityLog::forgetIdentity();

        expect(Context::has('session_id'))->toBeFalse()
            ->and(Context::has('pseudonym_id'))->toBeFalse();
    });

    it('returns the current trace id from TraceContext', function () {
        expect(ObservabilityLog::traceId())->toBe(TraceContext::traceId());
    });
});
