<?php

use DevtimeLtd\LaravelObservabilityLog\Jobs\Heartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    config([
        'observability-log.channel' => 'test-observability',
        'logging.channels.test-observability' => [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ],
        'queue.default' => 'sync',
    ]);
});

function heartbeatRecords(): array
{
    return app('log')->channel('test-observability')->getLogger()->getHandlers()[0]->getRecords();
}

function heartbeatLines(string $message): array
{
    return array_values(array_filter(heartbeatRecords(), fn ($record) => $record->message === $message));
}

it('registers both commands', function () {
    expect(Artisan::all())->toHaveKeys(['observability-log:heartbeat', 'observability-log:test-alert']);
});

describe('observability-log:heartbeat', function () {
    it('writes the scheduler heartbeat', function () {
        $this->artisan('observability-log:heartbeat')->assertSuccessful();

        $lines = heartbeatLines('scheduler.heartbeat');

        expect($lines)->toHaveCount(1)
            ->and($lines[0]->level->toPsrLogLevel())->toBe('info')
            ->and($lines[0]->context)->toBe([])
            ->and(heartbeatLines('queue.heartbeat'))->toBe([]);
    });

    it('uses the configured message', function () {
        config(['observability-log.heartbeat.message' => 'shop.scheduler.alive']);

        $this->artisan('observability-log:heartbeat')->assertSuccessful();

        expect(heartbeatLines('shop.scheduler.alive'))->toHaveCount(1);
    });

    it('also writes the queue heartbeat with the wait when given --queue', function () {
        config(['observability-log.heartbeat.queue_message' => 'shop.queue.alive']);

        $this->artisan('observability-log:heartbeat', ['--queue' => true])->assertSuccessful();

        $lines = heartbeatLines('shop.queue.alive');

        expect(heartbeatLines('scheduler.heartbeat'))->toHaveCount(1)
            ->and($lines)->toHaveCount(1)
            ->and(array_keys($lines[0]->context))->toBe(['wait_ms'])
            ->and($lines[0]->context['wait_ms'])->toBeInt()->toBeGreaterThanOrEqual(0);
    });

    it('dispatches the heartbeat job with its dispatch time', function () {
        Queue::fake();

        $before = microtime(true);
        $this->artisan('observability-log:heartbeat', ['--queue' => true])->assertSuccessful();

        Queue::assertPushed(Heartbeat::class, fn (Heartbeat $job) => $job->dispatchedAt >= $before && $job->dispatchedAt <= microtime(true));
    });

    it('dispatches nothing and writes nothing when no channel is configured', function () {
        config(['observability-log.channel' => null]);
        Queue::fake();

        $this->artisan('observability-log:heartbeat', ['--queue' => true])->assertSuccessful();

        Queue::assertNothingPushed();
    });

    it('also writes a console.command entry when the command sensor shares the channel', function () {
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->rerouteSymfonyCommandEvents();

        $this->artisan('observability-log:heartbeat')->assertSuccessful();

        $commands = array_values(array_filter(
            heartbeatLines('console.command'),
            fn ($record) => $record->context['command'] === 'observability-log:heartbeat',
        ));

        expect($commands)->toHaveCount(1);
    });
});

describe('heartbeat job', function () {
    it('writes the milliseconds it waited', function () {
        (new Heartbeat(microtime(true) - 1.5))->handle();

        $wait = heartbeatLines('queue.heartbeat')[0]->context['wait_ms'];

        expect($wait)->toBeInt()->toBeGreaterThanOrEqual(1500)->toBeLessThan(60000);
    });

    it('never writes a negative wait when the dispatcher clock runs ahead', function () {
        (new Heartbeat(microtime(true) + 30))->handle();

        expect(heartbeatLines('queue.heartbeat')[0]->context['wait_ms'])->toBe(0);
    });

    it('is not retried', function () {
        expect((new Heartbeat(microtime(true)))->tries)->toBe(1);
    });
});

describe('observability-log:test-alert', function () {
    it('writes alert.test and names the channel', function () {
        $this->artisan('observability-log:test-alert')
            ->expectsOutput('Wrote alert.test to the channel test-observability.')
            ->assertSuccessful();

        $lines = heartbeatLines('alert.test');

        expect($lines)->toHaveCount(1)
            ->and($lines[0]->level->toPsrLogLevel())->toBe('error')
            ->and($lines[0]->context)->toBe(['alert' => true]);
    });

    it('names every channel of a stack', function () {
        config(['logging.channels.other' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        config(['observability-log.channel' => 'test-observability,other']);

        $this->artisan('observability-log:test-alert')
            ->expectsOutput('Wrote alert.test to the channels test-observability, other.')
            ->assertSuccessful();
    });

    it('fails when no channel is configured', function () {
        config(['observability-log.channel' => null]);

        $this->artisan('observability-log:test-alert')
            ->expectsOutput('No observability log channel is configured, so no alert was written.')
            ->assertFailed();
    });
});
