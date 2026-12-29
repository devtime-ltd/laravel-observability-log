<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/** @return list<array<string, mixed>> */
function captureSourceEntries(callable $send): array
{
    config([
        'observability-log.client.channel' => 'test-channel',
        'observability-log.client.collect' => ['error', 'vital', 'action', 'pageview'],
        'observability-log.client.actions' => ['opened'],
    ]);

    $captured = [];

    $channel = Mockery::mock();
    $channel->shouldReceive('log')->andReturnUsing(function ($level, $message, $context) use (&$captured) {
        $captured[] = $context;
    });

    Log::shouldReceive('channel')->with('test-channel')->andReturn($channel);

    $send();

    return $captured;
}

/** @return array<string, mixed>|null */
function recordSourceEntry(array $payload, mixed $sentAt = null): ?array
{
    $request = Request::create('/_observability', 'POST', [], [], [], ['HTTP_USER_AGENT' => 'App/1.0', 'REMOTE_ADDR' => '203.0.113.9']);

    return captureSourceEntries(fn () => ClientSensor::record($request, $payload, $sentAt))[0] ?? null;
}

function phoneFields(): array
{
    return [
        'platform' => 'ios',
        'app_version' => '2.4.1',
        'app_build' => '418',
        'update_id' => 'b7c1e2d4-0000-4000-8000-000000000001',
        'os_version' => '18.2',
        'device_model' => 'iPhone16,2',
        'screen' => 'clubs/{club}',
        'entry_id' => 'evt_01JFX8Q2W3E4R5T6Y7U8I9O0P',
    ];
}

function postSourceBatch(array $body): array
{
    config(['observability-log.client.channel' => 'test-channel']);
    app()->register(new ObservabilityLogServiceProvider(app()), true);

    return captureSourceEntries(function () use ($body) {

        test()->call('POST', '/_observability', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body))
            ->assertNoContent();
    });
}

beforeEach(function () {
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);
    $this->travelTo(Carbon::parse('2026-12-23T12:00:10.000Z'));
});

describe('client source fields', function () {
    it('leaves a browser entry exactly as before when none are sent', function () {
        $entry = recordSourceEntry(['kind' => 'vital', 'name' => 'LCP', 'value' => 1200, 'url' => 'https://example.test/a']);

        expect(array_keys($entry))->toBe([
            'kind', 'page_id', 'trace_id', 'url', 'host', 'path', 'referrer', 'viewport', 'user_agent', 'ip',
            'vital', 'value', 'rating',
        ]);
    });

    it('keeps the error source of a browser error', function () {
        $entry = recordSourceEntry(['kind' => 'error', 'message' => 'boom', 'source' => 'https://example.test/app.js']);

        expect($entry['source'])->toBe('https://example.test/app.js')
            ->and($entry)->not->toHaveKey('platform');
    });

    it('keeps the platform apart from the error source', function () {
        $entry = recordSourceEntry(['kind' => 'error', 'message' => 'boom', 'source' => 'app:///main.jsbundle', 'platform' => 'ios']);

        expect($entry['source'])->toBe('app:///main.jsbundle')
            ->and($entry['platform'])->toBe('ios');
    });

    it('does not read a platform from the source field', function () {
        $entry = recordSourceEntry(['kind' => 'vital', 'name' => 'LCP', 'value' => 1200, 'source' => 'ios']);

        expect($entry)->not->toHaveKey('platform')
            ->and($entry)->not->toHaveKey('source');
    });

    it('logs each field a phone sends on every kind', function (array $payload) {
        $entry = recordSourceEntry($payload + phoneFields() + ['occurred_at' => '2026-12-23T12:00:00.250Z']);

        expect($entry)->toMatchArray(phoneFields() + ['occurred_at' => '2026-12-23T12:00:00.250Z']);
    })->with([
        'error' => [['kind' => 'error', 'message' => 'boom']],
        'vital' => [['kind' => 'vital', 'name' => 'LCP', 'value' => 1200]],
        'action' => [['kind' => 'action', 'name' => 'opened']],
        'pageview' => [['kind' => 'pageview', 'to' => 'clubs/{club}']],
    ]);

    it('accepts each platform it knows and drops any other', function (mixed $platform, ?string $expected) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'platform' => $platform]);

        expect($entry['platform'] ?? null)->toBe($expected);
    })->with([
        ['web', 'web'],
        ['ios', 'ios'],
        ['android', 'android'],
        ['IOS', null],
        ['windows', null],
        [['ios'], null],
        [1, null],
    ]);

    it('caps each text field at its length', function (string $field, int $max) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', $field => str_repeat('a', $max + 50)]);

        expect($entry[$field])->toBe(str_repeat('a', $max));
    })->with([
        ['app_version', 32],
        ['app_build', 32],
        ['update_id', 64],
        ['os_version', 32],
        ['device_model', 64],
        ['screen', 120],
    ]);

    it('strips control characters from text fields', function () {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'screen' => "clubs/\u{0}{club}\r\n\u{1B}[31m\u{85}", 'app_build' => 418]);

        expect($entry['screen'])->toBe('clubs/{club}[31m')
            ->and($entry['app_build'])->toBe('418');
    });

    it('strips unicode format and separator characters from text fields', function () {
        $entry = recordSourceEntry([
            'kind' => 'action',
            'name' => 'opened',
            'app_version' => "1.0\u{2028}ev\u{2029}il\u{202E}x\u{200B}\u{FEFF}\u{2066}y\u{AD}",
        ]);

        expect($entry['app_version'])->toBe('1.0evilxy');
    });

    it('drops a text field that is empty, not text or not valid utf-8', function (mixed $value) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'os_version' => $value]);

        expect($entry)->not->toHaveKey('os_version');
    })->with([
        'empty' => '',
        'only controls' => "\u{0}\t\n",
        'only format characters' => "\u{202E}\u{2028}\u{200B}",
        'array' => [['18.2']],
        'bool' => true,
        'float' => 18.2,
        'invalid utf-8' => "18\xC3\x28",
    ]);

    it('drops an entry id outside its alphabet or length', function (mixed $value) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'entry_id' => $value]);

        expect($entry)->not->toHaveKey('entry_id');
    })->with([
        'too long' => str_repeat('a', 65),
        'space' => 'evt 1',
        'dot' => 'evt.1',
        'unicode' => 'évt',
        'empty' => '',
        'number' => 12345,
    ]);

    it('keeps an entry id at the length cap', function () {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'entry_id' => str_repeat('A-_9', 16)]);

        expect($entry['entry_id'])->toBe(str_repeat('A-_9', 16));
    });
});

describe('client occurred_at', function () {
    it('normalises the time as sent when there is no sent_at', function (string $sent, string $logged) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'occurred_at' => $sent]);

        expect($entry['occurred_at'])->toBe($logged);
    })->with([
        'utc' => ['2026-12-23T11:59:00Z', '2026-12-23T11:59:00.000Z'],
        'offset' => ['2026-12-23T12:59:00.5+01:00', '2026-12-23T11:59:00.500Z'],
        'negative offset' => ['2026-12-23T06:59:00-05:00', '2026-12-23T11:59:00.000Z'],
        'lower case separators' => ['2026-12-23t11:59:00.123456789z', '2026-12-23T11:59:00.123Z'],
    ]);

    it('corrects for the device clock with the batch sent_at', function () {
        $entry = recordSourceEntry(
            ['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-23T11:00:00.250Z'],
            '2026-12-23T11:00:05Z'
        );

        expect($entry['occurred_at'])->toBe('2026-12-23T12:00:05.250Z');
    });

    it('keeps a time from a device whose clock is far out once corrected', function () {
        $entry = recordSourceEntry(
            ['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2025-06-01T08:00:00Z'],
            '2025-06-01T08:00:30Z'
        );

        expect($entry['occurred_at'])->toBe('2026-12-23T11:59:40.000Z');
    });

    it('logs the time as parsed when sent_at is unusable', function (mixed $sentAt) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-23T11:59:00Z'], $sentAt);

        expect($entry['occurred_at'])->toBe('2026-12-23T11:59:00.000Z');
    })->with([
        'missing' => null,
        'garbage' => 'yesterday',
        'number' => 1766491150,
        'array' => [['2026-12-23T11:59:00Z']],
    ]);

    it('drops a time more than seven days from the server either way', function (string $occurred, ?string $sentAt) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'occurred_at' => $occurred], $sentAt);

        expect($entry)->not->toHaveKey('occurred_at');
    })->with([
        'past' => ['2026-12-16T12:00:09Z', null],
        'future' => ['2026-12-30T12:00:11Z', null],
        'past once corrected' => ['2026-12-01T00:00:00Z', '2026-12-09T00:00:01Z'],
        'future once corrected' => ['2026-12-23T12:00:00Z', '2026-12-10T12:00:00Z'],
    ]);

    it('keeps a time just inside seven days', function () {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-16T12:00:10Z']);

        expect($entry['occurred_at'])->toBe('2026-12-16T12:00:10.000Z');
    });

    it('drops a value that is not an rfc 3339 time', function (mixed $value) {
        $entry = recordSourceEntry(['kind' => 'action', 'name' => 'opened', 'occurred_at' => $value]);

        expect($entry)->not->toHaveKey('occurred_at');
    })->with([
        'no zone' => '2026-12-23T11:59:00',
        'space separator' => '2026-12-23 11:59:00Z',
        'date only' => '2026-12-23',
        'impossible date' => '2026-02-30T11:59:00Z',
        'hour 24' => '2026-12-23T24:00:00Z',
        'leap second' => '2026-12-23T11:59:60Z',
        'bad offset' => '2026-12-23T11:59:00+25:00',
        'epoch number' => 1766491140,
        'words' => 'just now',
        'padded' => ' 2026-12-23T11:59:00Z',
        'long fraction' => '2026-12-23T11:59:00.'.str_repeat('1', 40).'Z',
    ]);
});

describe('client source fields through the ingest endpoint', function () {
    it('applies the top-level sent_at to each entry in the batch', function () {
        $entries = postSourceBatch([
            'sent_at' => '2026-12-23T11:00:05Z',
            'entries' => [
                ['kind' => 'error', 'message' => 'boom', 'occurred_at' => '2026-12-23T11:00:00Z', 'platform' => 'android'] + phoneFields(),
                ['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-23T11:00:04.5Z', 'platform' => 'android'],
            ],
        ]);

        expect($entries[0]['occurred_at'])->toBe('2026-12-23T12:00:05.000Z')
            ->and($entries[0]['platform'])->toBe('android')
            ->and($entries[0]['device_model'])->toBe('iPhone16,2')
            ->and($entries[1]['occurred_at'])->toBe('2026-12-23T12:00:09.500Z');
    });

    it('ignores a sent_at inside an entry', function () {
        $entries = postSourceBatch(['entries' => [
            ['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-23T11:00:00Z', 'sent_at' => '2026-12-23T11:00:05Z'],
        ]]);

        expect($entries[0]['occurred_at'])->toBe('2026-12-23T11:00:00.000Z')
            ->and($entries[0])->not->toHaveKey('sent_at');
    });

    it('has no sent_at to apply to a bare list', function () {
        $entries = postSourceBatch([
            ['kind' => 'action', 'name' => 'opened', 'occurred_at' => '2026-12-23T11:00:00Z'],
        ]);

        expect($entries[0]['occurred_at'])->toBe('2026-12-23T11:00:00.000Z');
    });
});

describe('client source fields in the presets', function () {
    it('lets the standard preset keep every one of them', function (string $kind) {
        config(['observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'standard']);

        $fields = phoneFields() + ['occurred_at' => '2026-12-23T12:00:00.000Z'];

        expect(FieldList::filter($kind, $fields))->toBe($fields);
    })->with(['client.error', 'client.vital', 'client.action', 'client.pageview']);

    it('lets the strict preset keep all but the device model and screen, without throwing', function (string $kind) {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.unlisted' => 'throw',
        ]);

        $fields = phoneFields() + ['occurred_at' => '2026-12-23T12:00:00.000Z'];
        $expected = $fields;
        unset($expected['device_model'], $expected['screen']);

        expect(FieldList::filter($kind, $fields))->toBe($expected);
    })->with(['client.error', 'client.vital', 'client.action', 'client.pageview']);

    it('lists every field as one the package emits', function () {
        foreach (['client.error', 'client.vital', 'client.action', 'client.pageview'] as $kind) {
            expect(Standard::emitted()[$kind])->toContain(
                'platform', 'app_version', 'app_build', 'update_id', 'os_version', 'device_model', 'screen', 'entry_id', 'occurred_at'
            );
        }
    });
});
