<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyList;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;

class DeniesUserId implements DenyList
{
    public function fields(): array
    {
        return ['user_id'];
    }

    public function values(): array
    {
        return [];
    }

    public function queryParameters(): array
    {
        return [];
    }

    public function lines(): array
    {
        return [];
    }
}

beforeEach(function () {
    Context::flush();
    DenyRules::flush();

    foreach ([RequestSensor::class, ExceptionSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
    }

    config([
        'database.default' => 'lookup',
        'database.connections.lookup' => ['driver' => 'sqlite', 'database' => ':memory:'],
        'auth.providers.users' => ['driver' => 'database', 'table' => 'users'],
        'logging.channels.lookup' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.default' => 'lookup',
        'observability-log.channel' => 'lookup',
    ]);

    Schema::create('users', function ($table) {
        $table->id();
        $table->string('name');
    });
    DB::table('users')->insert(['id' => 7, 'name' => 'Ann']);

    Route::middleware(RequestSensor::class)->get('/signed-in', function () {
        ExceptionSensor::report(new RuntimeException('boom'));

        return 'ok';
    });
    Route::middleware(RequestSensor::class)->get('/fails', fn () => throw new RuntimeException('boom'));
});

afterEach(function () {
    foreach ([RequestSensor::class, ExceptionSensor::class] as $sensor) {
        $sensor::extend(null);
        $sensor::message(null);
    }
});

function lookupLines(string $path = '/signed-in'): array
{
    DB::enableQueryLog();
    test()->withSession([Auth::guard()->getName() => 7])->get($path);

    $lines = [];

    foreach (Log::channel('lookup')->getLogger()->getHandlers()[0]->getRecords() as $record) {
        $lines[$record->message] = $record->context;
    }

    return $lines;
}

it('writes the id by default', function () {
    $lines = lookupLines();

    expect($lines['http.request']['user_id'])->toBe(7)
        ->and($lines['error.exception']['user_id'])->toBe(7)
        ->and(DB::getQueryLog())->toHaveCount(1);
});

it('writes both lines when the lookup throws', function () {
    Schema::drop('users');

    $lines = lookupLines('/fails');

    expect($lines)->toHaveKeys(['http.request', 'error.exception'])
        ->and($lines['http.request']['status'])->toBe(500)
        ->and($lines['http.request']['user_id'])->toBeNull()
        ->and($lines['error.exception']['message'])->toBe('boom')
        ->and($lines['error.exception']['user_id'])->toBeNull()
        ->and(implode(' ', array_keys($lines)))->not->toContain('Sensor]');
});

it('makes no query when the line cannot carry the id', function (array $config, string $naming) {
    config(['observability-log.naming' => $naming, ...$config]);

    $lines = lookupLines();

    expect(DB::getQueryLog())->toBe([])
        ->and($lines)->toHaveKeys(['http.request', 'error.exception'])
        ->and($lines['http.request'])->not->toHaveKeys(['user_id'])->not->toHaveKeys(['user.id'])
        ->and($lines['error.exception'])->not->toHaveKeys(['user_id'])->not->toHaveKeys(['user.id']);
})->with([
    'strict preset' => [['observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'strict']],
    'own lines without it' => [['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['http.request' => ['method'], 'error.exception' => ['class']]]],
    'denied everywhere' => [['observability-log.fields.never.fields' => ['user_id']]],
    'denied per line' => [['observability-log.fields.never.lines' => ['http.request' => ['user_id'], 'error.*' => ['user_id']]]],
    'denied by a class' => [['observability-log.fields.never.use' => [DeniesUserId::class]]],
])->with(['legacy', 'otel']);

it('denies the id on one line and writes it on the other', function () {
    config(['observability-log.fields.never.lines' => ['http.request' => ['user_id']]]);

    $lines = lookupLines();

    expect($lines['http.request'])->not->toHaveKey('user_id')
        ->and($lines['error.exception']['user_id'])->toBe(7);
});

it('writes the id when the enforced list keeps it', function (array $fields, string $naming, string $key) {
    config(['observability-log.naming' => $naming, 'observability-log.fields.enforce' => true]);

    foreach ($fields as $option => $value) {
        config(['observability-log.fields.'.$option => $value]);
    }

    $lines = lookupLines();

    expect($lines['http.request'][$key] ?? null)->toBe(7)
        ->and($lines['error.exception'][$key] ?? null)->toBe(7)
        ->and(DB::getQueryLog())->toHaveCount(1);
})->with([
    'standard preset' => [['preset' => 'standard']],
    'add' => [['preset' => 'strict', 'add' => ['http.request' => ['user_id'], 'error.exception' => ['user_id']]]],
    'lines' => [['lines' => ['http.request' => ['user_id'], 'error.exception' => ['user_id']]]],
    'always' => [['preset' => 'strict', 'always' => ['user_id', 'user.id']]],
    'package scope with no list' => [['preset' => null, 'scope' => 'package']],
])->with(['legacy' => ['legacy', 'user_id'], 'otel' => ['otel', 'user.id']]);

it('still hands the id to an extend callback', function () {
    config([
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'strict',
        'observability-log.fields.add' => ['http.request' => ['account']],
    ]);
    RequestSensor::extend(fn ($request, $response, array $entry) => $entry + ['account' => $entry['user_id']]);

    expect(lookupLines()['http.request']['account'])->toBe(7);
});

it('uses the list of the message a sensor was given', function (Closure|string $message) {
    config([
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => 'strict',
        'observability-log.fields.lines' => ['page.served' => ['user_id']],
    ]);
    RequestSensor::message($message);

    expect(lookupLines()['page.served']['user_id'])->toBe(7);
})->with(['a string' => 'page.served', 'a closure' => [fn () => fn () => 'page.served']]);

it('agrees with the filter on whether the id is kept', function (array $config, string $naming) {
    config(['observability-log.naming' => $naming, ...$config]);

    foreach (['user_id', 'user.id', 'user'] as $listed) {
        config(['observability-log.fields.lines' => ['http.request' => [$listed]], 'observability-log.fields.enforce' => true]);
        $key = $naming === 'otel' ? 'user.id' : 'user_id';

        expect(FieldList::couldKeep('http.request', 'user_id', 'http.request'))
            ->toBe(FieldList::filter('http.request', [$key => 7], 'http.request') !== []);
    }
})->with([
    'no deny rule' => [[]],
    'the id denied' => [['observability-log.fields.never.fields' => ['User-ID']]],
    'the parent denied' => [['observability-log.fields.never.fields' => ['user']]],
])->with(['legacy', 'otel']);
