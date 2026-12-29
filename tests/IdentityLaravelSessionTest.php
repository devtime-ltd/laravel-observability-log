<?php

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\Identity;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Context::flush();
    config([
        'session.driver' => 'array',
        'observability-log.identity.session_id' => '/\A[0-9A-Za-z]{40}\z/',
    ]);
    ObservabilityLog::fake();
});

afterEach(function () {
    RequestSensor::extend(null);
});

function lineFrom(Closure $action): array
{
    Route::middleware([RequestSensor::class, StartSession::class])->get('/visit', function (Request $request) use ($action) {
        $action($request);

        return 'ok';
    });

    test()->get('/visit')->assertOk();

    return ObservabilityLog::logged('http.request')[0];
}

it('refuses the Laravel session id through identify', function () {
    $stored = null;
    $line = lineFrom(function (Request $request) use (&$stored) {
        ObservabilityLog::identify(sessionId: $request->session()->getId());
        $stored = Context::has('session_id');
    });

    expect($stored)->toBeFalse()
        ->and($line)->not->toHaveKey('session_id');
});

it('keeps an earlier value when the Laravel session id is refused', function () {
    $own = str_repeat('a', 40);
    $line = lineFrom(function (Request $request) use ($own) {
        ObservabilityLog::identify(sessionId: $own);
        ObservabilityLog::identify(sessionId: $request->session()->getId());
    });

    expect($line['session_id'])->toBe($own);
});

it('removes the Laravel session id from a line a hook put it on', function () {
    $seen = null;
    RequestSensor::extend(function (Request $request, $response, array $entry) use (&$seen) {
        $seen = $request->session()->getId();

        return $entry + ['session_id' => $seen];
    });

    expect(lineFrom(fn () => null))->not->toHaveKey('session_id')
        ->and($seen)->toMatch('/\A[0-9A-Za-z]{40}\z/');
});

it('removes the Laravel session id written straight to Context', function () {
    expect(lineFrom(fn (Request $request) => Context::add('session_id', $request->session()->getId())))
        ->not->toHaveKey('session_id');
});

it('keeps an ordinary value while a session is running', function () {
    $own = str_repeat('b', 40);

    expect(lineFrom(fn () => ObservabilityLog::identify(sessionId: $own))['session_id'])->toBe($own);
});

it('starts no session to check', function () {
    Identity::set(str_repeat('c', 40));

    expect(app()->resolved('session'))->toBeFalse()
        ->and(app()->resolved('session.store'))->toBeFalse()
        ->and(Context::get('session_id'))->toBe(str_repeat('c', 40));
});
