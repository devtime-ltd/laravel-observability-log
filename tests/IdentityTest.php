<?php

use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\Identity;
use DevtimeLtd\LaravelObservabilityLog\Tests\Fixtures\IntegrationTestJob;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

const IDENTITY_SESSION = 'session_abcdefghijklmnopqrstuvwxyz';
const IDENTITY_PSEUDONYM = 'pseudonym_abcdefghijklmnopqrstuvwxyz';

beforeEach(function () {
    Context::flush();
    config([
        'observability-log.identity.session_id' => '/\Asession_[0-9a-z]{26}\z/',
        'observability-log.identity.pseudonym_id' => '/\Apseudonym_[0-9a-z]{26}\z/',
    ]);
});

describe('set', function () {
    it('stores valid values in visible Context', function () {
        Identity::set(IDENTITY_SESSION, IDENTITY_PSEUDONYM);

        expect(Context::get('session_id'))->toBe(IDENTITY_SESSION)
            ->and(Context::get('pseudonym_id'))->toBe(IDENTITY_PSEUDONYM);
    });

    it('does not store a value that fails its shape', function () {
        Identity::set('ann@example.com', 'pseudonym_short');

        expect(Context::has('session_id'))->toBeFalse()
            ->and(Context::has('pseudonym_id'))->toBeFalse();
    });

    it('does not store a value for a slot that is off', function () {
        config(['observability-log.identity.session_id' => null]);

        Identity::set(IDENTITY_SESSION);

        expect(Context::has('session_id'))->toBeFalse();
    });

    it('leaves a slot as it is for a null argument', function () {
        Identity::set(IDENTITY_SESSION, IDENTITY_PSEUDONYM);
        Identity::set(null, 'pseudonym_zyxwvutsrqponmlkjihgfedcba');

        expect(Context::get('session_id'))->toBe(IDENTITY_SESSION)
            ->and(Context::get('pseudonym_id'))->toBe('pseudonym_zyxwvutsrqponmlkjihgfedcba');
    });

    it('clears both slots on forget', function () {
        Identity::set(IDENTITY_SESSION, IDENTITY_PSEUDONYM);
        Context::add('other', 'kept');

        Identity::forget();

        expect(Context::has('session_id'))->toBeFalse()
            ->and(Context::has('pseudonym_id'))->toBeFalse()
            ->and(Context::get('other'))->toBe('kept');
    });
});

describe('stamp', function () {
    it('copies valid values onto the entry', function () {
        Identity::set(IDENTITY_SESSION, IDENTITY_PSEUDONYM);

        expect(Identity::stamp(['a' => 1]))->toBe(['a' => 1, 'session_id' => IDENTITY_SESSION, 'pseudonym_id' => IDENTITY_PSEUDONYM]);
    });

    it('removes an invalid value written straight to Context', function () {
        Context::add('session_id', 'ann@example.com');

        expect(Identity::stamp(['a' => 1, 'session_id' => 'ann@example.com']))->toBe(['a' => 1]);
    });

    it('does nothing while both slots are off', function () {
        config(['observability-log.identity' => ['session_id' => null, 'pseudonym_id' => null]]);
        Context::add('session_id', IDENTITY_SESSION);

        expect(Identity::stamp(['a' => 1]))->toBe(['a' => 1]);
    });

    it('does not match an invalid pattern', function () {
        config(['observability-log.identity.session_id' => '/broken(']);
        Context::add('session_id', IDENTITY_SESSION);

        expect(Identity::stamp(['a' => 1]))->toBe(['a' => 1]);
    });
});

describe('on entries', function () {
    beforeEach(function () {
        config([
            'logging.channels.identity-test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'observability-log.requests.channel' => 'identity-test',
            'observability-log.jobs.channel' => 'identity-test',
            'queue.default' => 'sync',
        ]);
    });

    it('stamps a request line and a job that inherits Context', function () {
        Route::middleware(RequestSensor::class)->get('/identified', function () {
            Identity::set(IDENTITY_SESSION, IDENTITY_PSEUDONYM);
            Queue::push(new IntegrationTestJob);

            return 'ok';
        });

        $this->get('/identified')->assertOk();

        $records = app('log')->channel('identity-test')->getLogger()->getHandlers()[0]->getRecords();
        $byMessage = collect($records)->keyBy(fn ($record) => $record->message);

        expect($byMessage['http.request']->context['session_id'])->toBe(IDENTITY_SESSION)
            ->and($byMessage['http.request']->context['pseudonym_id'])->toBe(IDENTITY_PSEUDONYM)
            ->and($byMessage['job.attempt']->context['session_id'])->toBe(IDENTITY_SESSION);
    });
});
