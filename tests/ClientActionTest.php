<?php

use DevtimeLtd\LaravelObservabilityLog\ClientScript;
use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyList;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

class OldLineDenyList implements DenyList
{
    public function fields(): array
    {
        return [];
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
        return ['client.event' => ['props']];
    }
}

beforeEach(function () {
    Context::flush();
    DenyRules::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);

    config([
        'logging.channels.actions' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.client.channel' => 'actions',
        'observability-log.client.actions' => ['copy'],
    ]);
});

function actionRecords(): array
{
    return Log::channel('actions')->getLogger()->getHandlers()[0]->getRecords();
}

function recordAction(string $kind = 'action'): void
{
    ClientSensor::record(Request::create('/_observability', 'POST'), ['kind' => $kind, 'name' => 'copy', 'props' => ['button' => 'share']]);
}

it('writes a payload posted by a page loaded before the rename as client.action', function () {
    app()->register(new ObservabilityLogServiceProvider(app()), true);

    $this->call('POST', '/_observability', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
        'entries' => [['kind' => 'event', 'name' => 'copy', 'props' => ['button' => 'share']]],
    ]))->assertNoContent();

    [$record] = actionRecords();

    expect($record->message)->toBe('client.action')
        ->and($record->context)->toMatchArray(['kind' => 'action', 'action' => 'copy', 'props' => ['button' => 'share']])
        ->and($record->context)->not->toHaveKey('event');
});

it('hands hooks the current kind for an old payload', function () {
    ClientSensor::using(fn ($request, $kind, $raw) => ['given' => $kind, 'raw' => $raw['kind']]);

    recordAction('event');

    expect(actionRecords()[0]->context)->toBe(['given' => 'action', 'raw' => 'action']);
});

it('reads a client section published before the rename', function (string $kind) {
    config(['observability-log.client' => [
        'channel' => 'actions',
        'messages' => ['error' => 'client.error', 'vital' => 'client.vital', 'event' => 'client.event', 'pageview' => 'client.pageview'],
        'collect' => ['error', 'vital', 'event'],
        'events' => ['copy'],
    ]]);

    recordAction($kind);

    expect(actionRecords()[0]->message)->toBe('client.action')
        ->and(actionRecords()[0]->context['action'])->toBe('copy')
        ->and(ClientSensor::collecting())->toBe(['error', 'vital', 'action'])
        ->and(ClientScript::render())->toContain('"collect":["error","vital","action"]');
})->with(['action', 'event']);

it('adds the older allowlist key to the current one', function () {
    config(['observability-log.client.actions' => [], 'observability-log.client.events' => ['copy']]);

    recordAction();

    expect(actionRecords())->toHaveCount(1);
});

it('resolves the line name from either message key', function (array $messages, string $expected) {
    config(['observability-log.client.messages' => $messages, 'observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'standard']);

    recordAction();

    expect(actionRecords()[0]->message)->toBe($expected)
        ->and(FieldList::kindFor($expected))->toBe('client.action')
        ->and(actionRecords()[0]->context['action'])->toBe('copy');
})->with([
    'neither' => [[], 'client.action'],
    'the older key as it was published' => [['event' => 'client.event'], 'client.action'],
    'the older key customised' => [['event' => 'browser.tap'], 'browser.tap'],
    'the older key customised beside the default' => [['action' => 'client.action', 'event' => 'browser.tap'], 'browser.tap'],
    'both customised' => [['action' => 'browser.action', 'event' => 'browser.tap'], 'browser.action'],
    'the older name asked for' => [['action' => 'client.event'], 'client.event'],
]);

it('applies a field list written for the older line and field names', function (array $fields) {
    config(['observability-log.fields.enforce' => true, 'observability-log.fields.unlisted' => 'drop', ...$fields]);

    recordAction();

    expect(array_filter(actionRecords()[0]->context))->toBe(['action' => 'copy', 'props' => ['button' => 'share']]);
})->with([
    'lines' => [['observability-log.fields.lines' => ['client.event' => ['event', 'props']]]],
    'add' => [['observability-log.fields.add' => ['client.event' => ['event', 'props']]]],
]);

it('prefers a list under the current line name', function () {
    config([
        'observability-log.fields.enforce' => true,
        'observability-log.fields.lines' => ['client.event' => ['props'], 'client.action' => ['action']],
    ]);

    recordAction();

    expect(array_filter(actionRecords()[0]->context))->toBe(['action' => 'copy']);
});

it('applies a deny rule written for the older names', function (array $never, string $dropped, string $kept) {
    foreach ($never as $key => $value) {
        config(['observability-log.fields.never.'.$key => $value]);
    }

    recordAction();

    expect(actionRecords()[0]->context)->not->toHaveKey($dropped)->toHaveKey($kept);
})->with([
    'a line key' => [['lines' => ['client.event' => ['props']]], 'props', 'action'],
    'a line pattern' => [['lines' => ['client.ev*' => ['props']]], 'props', 'action'],
    'a field on the line' => [['lines' => ['client.event' => ['event']]], 'action', 'props'],
    'a field on every line' => [['fields' => ['event']], 'action', 'props'],
    'a deny list class' => [['use' => [OldLineDenyList::class]], 'props', 'action'],
]);

it('leaves the action of a request alone when the older field name is denied', function () {
    config(['observability-log.fields.never.fields' => ['event']]);

    expect(FieldList::filter('http.request', ['action' => 'Controller@show'], 'http.request'))->toBe(['action' => 'Controller@show']);
});

it('applies a shape written for the older field name', function () {
    config(['observability-log.fields.shapes' => ['event' => '/\Apaste\z/']]);

    recordAction();

    expect(actionRecords()[0]->context)->not->toHaveKey('action')
        ->and(FieldList::filter('http.request', ['action' => 'Controller@show'], 'http.request'))->toBe(['action' => 'Controller@show']);
});
