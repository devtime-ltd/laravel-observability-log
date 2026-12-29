<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Testing\ObservabilityLogFake;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\IntegrationTestJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;

beforeEach(function () {
    Context::flush();
});

function assertionFailure(Closure $assert): string
{
    try {
        $assert();
    } catch (AssertionFailedError $e) {
        return $e->getMessage();
    }

    throw new RuntimeException('The assertion passed.');
}

describe('capture', function () {
    it('needs no channel and never touches the log', function () {
        Log::spy();
        ObservabilityLog::fake();

        ObservabilityLog::emit('orders.export.finished', ['row_count' => 3]);

        expect(ObservabilityLog::logged('orders.export.finished'))->toBe([['row_count' => 3]]);
        Log::shouldNotHaveReceived('channel');
        Log::shouldNotHaveReceived('stack');
    });

    it('covers the sensors', function () {
        config(['queue.default' => 'sync']);
        $fake = ObservabilityLog::fake();
        Http::fake();
        Route::middleware(RequestSensor::class)->get('/work', function () {
            Http::get('https://api.example.com/a');
            Queue::push(new IntegrationTestJob);
            report(new RuntimeException('broken'));

            return 'ok';
        });

        $this->get('/work')->assertOk();
        Artisan::call('observability-log:heartbeat');

        $fake->assertLogged('http.request', fn (array $entry) => $entry['status'] === 200);
        $fake->assertLogged('http.outgoing');
        $fake->assertLogged('job.attempt');
        $fake->assertLogged('error.exception', fn (array $entry) => $entry['message'] === 'broken');
        $fake->assertLogged('scheduler.heartbeat');
    });

    it('leaves a sensor that is switched off alone', function () {
        config(['observability-log.exceptions.channel' => null]);
        ObservabilityLog::fake();

        ExceptionSensor::report(new RuntimeException('broken'));

        ObservabilityLog::assertNothingLogged();
    });

    it('takes over a sensor with a channel of its own', function () {
        config(['observability-log.exceptions.channel' => 'elsewhere']);
        ObservabilityLog::fake();

        ExceptionSensor::report(new RuntimeException('broken'));

        expect(config('observability-log.exceptions.channel'))->toBe(ObservabilityLogFake::CHANNEL);
        ObservabilityLog::assertLoggedTimes('error.exception', 1);
    });

    it('sees the entry after ids, names and lists are applied', function () {
        config([
            'observability-log.trace.mint' => true,
            'observability-log.identity.pseudonym_id' => '/\Apseudonym_[0-9a-z]{4}\z/',
            'observability-log.service.name' => 'shop',
            'observability-log.naming' => 'otel',
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.never.fields' => ['password'],
        ]);
        ObservabilityLog::fake();
        Route::middleware(RequestSensor::class)->get('/named', function () {
            ObservabilityLog::identify(pseudonymId: 'pseudonym_ab12');
            ObservabilityLog::emit('orders.sent', ['password' => 'x', 'stray' => 1]);

            return 'ok';
        });

        $this->get('/named')->assertOk();

        [$request] = ObservabilityLog::logged('http.request');
        [$line] = ObservabilityLog::logged('orders.sent');

        expect($request['http.response.status_code'])->toBe(200)
            ->and($request)->not->toHaveKeys(['status', 'ip', 'url'])
            ->and($request['pseudonym_id'])->toBe('pseudonym_ab12')
            ->and($request['service.name'])->toBe('shop')
            ->and($line['trace_id'])->toBe($request['trace_id'])
            ->and($line['span_id'])->toBe($request['span_id'])
            ->and($line)->not->toHaveKeys(['password', 'stray']);
    });

    it('returns every entry in order without a name', function () {
        $fake = ObservabilityLog::fake();
        ObservabilityLog::emit('a.one', ['n' => 1]);
        ObservabilityLog::emit('a.two', ['n' => 2]);

        expect($fake->logged())->toBe([['n' => 1], ['n' => 2]])
            ->and($fake->logged('a.two'))->toBe([['n' => 2]])
            ->and($fake->logged('a.three'))->toBe([]);
    });
});

describe('throw mode', function () {
    beforeEach(function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.lines' => ['orders.sent' => ['order_id']],
            'observability-log.fields.never.fields' => ['password'],
        ]);
        ObservabilityLog::fake();
    });

    it('throws for an unlisted field', function () {
        ObservabilityLog::emit('orders.sent', ['stray' => 1]);
    })->throws(UnlistedField::class, 'stray');

    it('throws for a denied field', function () {
        ObservabilityLog::emit('orders.sent', ['password' => 'x']);
    })->throws(ForbiddenField::class, 'password');

    it('throws for a stray field in Context, as the channel does', function () {
        Context::add('email', 'ann@example.com');

        ObservabilityLog::emit('orders.sent', ['order_id' => 1]);
    })->throws(UnlistedField::class, 'email');

    it('captures a request whose real channel cannot be guarded', function () {
        config([
            'logging.channels.unguarded' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class],
            'observability-log.channel' => 'unguarded',
            'observability-log.fields.preset' => 'standard',
        ]);
        ObservabilityLog::fake();
        Route::middleware(RequestSensor::class)->get('/guarded', fn () => 'ok');

        $this->get('/guarded')->assertOk();

        ObservabilityLog::assertLogged('http.request');
    });
});

describe('assertions', function () {
    beforeEach(function () {
        config(['observability-log.alerts.names' => ['payments.rejected' => ['provider']]]);
        $this->fake = ObservabilityLog::fake();
    });

    it('pass when they should', function () {
        $this->fake->assertNothingLogged();

        ObservabilityLog::emit('orders.sent', ['count' => 2]);
        ObservabilityLog::emit('orders.sent', ['count' => 3]);
        ObservabilityLog::alert('payments.rejected', ['provider' => 'stripe']);

        foreach ([$this->fake, ObservabilityLog::class] as $target) {
            [$target, 'assertLogged']('orders.sent', fn (array $entry) => $entry['count'] === 3);
            [$target, 'assertNotLogged']('orders.sent', fn (array $entry) => $entry['count'] === 4);
            [$target, 'assertNotLogged']('orders.lost');
            [$target, 'assertLoggedTimes']('orders.sent', 2);
            [$target, 'assertLoggedTimes']('orders.lost', 0);
            [$target, 'assertAlerted']('payments.rejected', fn (array $entry) => $entry['provider'] === 'stripe');
            [$target, 'assertNotAlerted']('orders.sent');
        }
    });

    it('fail naming the line and what was captured', function (Closure $assert, string $name) {
        ObservabilityLog::emit('orders.sent', ['count' => 2]);
        ObservabilityLog::alert('payments.rejected', ['provider' => 'stripe']);

        expect(assertionFailure(fn () => $assert($this->fake)))
            ->toContain($name)
            ->toContain('- orders.sent {"count":2}')
            ->toContain('- payments.rejected {"provider":"stripe","alert":true}');
    })->with([
        'assertLogged' => [fn ($fake) => $fake->assertLogged('orders.lost'), '"orders.lost" was not logged.'],
        'assertLogged where' => [fn ($fake) => $fake->assertLogged('orders.sent', fn () => false), '"orders.sent" was not logged with fields the callback accepts.'],
        'assertNotLogged' => [fn ($fake) => $fake->assertNotLogged('orders.sent'), '"orders.sent" was logged.'],
        'assertNothingLogged' => [fn ($fake) => $fake->assertNothingLogged(), 'none were expected'],
        'assertLoggedTimes' => [fn ($fake) => $fake->assertLoggedTimes('orders.sent', 2), '"orders.sent" was logged 1 times, not the expected 2.'],
        'assertAlerted' => [fn ($fake) => $fake->assertAlerted('orders.sent'), '"orders.sent" was not raised.'],
        'assertAlerted where' => [fn ($fake) => $fake->assertAlerted('payments.rejected', fn () => false), '"payments.rejected" was not raised with fields the callback accepts.'],
        'assertNotAlerted' => [fn ($fake) => $fake->assertNotAlerted('payments.rejected'), '"payments.rejected" was raised.'],
    ]);

    it('say so when nothing was captured', function () {
        expect(assertionFailure(fn () => $this->fake->assertLogged('orders.sent')))->toContain('Nothing was captured.');
    });
});

describe('state', function () {
    it('goes with the application', function () {
        ObservabilityLog::fake();
        ObservabilityLog::emit('orders.sent');

        $this->refreshApplication();

        expect(app()->bound(ObservabilityLogFake::class))->toBeFalse()
            ->and(config('observability-log.channel'))->toBeNull()
            ->and(config('logging.channels.'.ObservabilityLogFake::CHANNEL))->toBeNull();
    });

    it('starts empty when faked again', function () {
        ObservabilityLog::fake();
        ObservabilityLog::emit('orders.sent');
        ObservabilityLog::fake();

        ObservabilityLog::assertNothingLogged();
    });

    it('explains an assertion made without a fake', function () {
        ObservabilityLog::assertNothingLogged();
    })->throws(LogicException::class, 'ObservabilityLog::fake()');
});
