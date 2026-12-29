<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Strict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Monolog\Handler\TestHandler;

function classifiedClientError(array $payload, array $config = []): array
{
    config(array_merge([
        'logging.channels.client-error-class' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.client.channel' => 'client-error-class',
    ], $config));

    ClientSensor::record(Request::create('/_observability', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']), $payload);

    $records = app('log')->channel('client-error-class')->getLogger()->getHandlers()[0]->getRecords();

    expect($records)->toHaveCount(1);

    return $records[0]->context;
}

function thirdPartyClientError(): array
{
    return [
        'kind' => 'error',
        'message' => "Cannot read properties of undefined (reading 'push')",
        'type' => 'TypeError',
        'source' => 'https://cdn.example.test/app-3f2a91c4.js',
        'stack' => "TypeError: x\n    at track (https://cdn.example.test/app-3f2a91c4.js:1:2)",
        'url' => 'https://example.test/pricing?plan=pro',
        'handled' => false,
    ];
}

beforeEach(function () {
    Context::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);
});

describe('client error class', function () {
    it('leaves client.error entries as they were with the default config', function () {
        $context = classifiedClientError(thirdPartyClientError());

        expect(array_keys($context))->toBe([
            'kind', 'page_id', 'trace_id', 'url', 'host', 'path', 'referrer', 'viewport', 'user_agent', 'ip',
            'error_message', 'error_type', 'source', 'line', 'col', 'stack', 'handled',
        ]);
    });

    it('adds the class and the fingerprint when asked', function () {
        $context = classifiedClientError(thirdPartyClientError(), ['observability-log.client.classify_errors' => true]);

        expect($context['error_class'])->toBe('third_party')
            ->and($context['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/');
    });

    it('judges the frame against the host of the page url', function () {
        $context = classifiedClientError(
            ['url' => 'https://cdn.example.test/pricing'] + thirdPartyClientError(),
            ['observability-log.client.classify_errors' => true]
        );

        expect($context['error_class'])->toBe('app');
    });

    it('reads first-party hosts from config', function (array|string $hosts) {
        $context = classifiedClientError(thirdPartyClientError(), [
            'observability-log.client.classify_errors' => true,
            'observability-log.client.first_party_hosts' => $hosts,
        ]);

        expect($context['error_class'])->toBe('app');
    })->with([
        'a list' => [['cdn.example.test']],
        'a wildcard' => [['*.example.test']],
        'a comma-separated string' => ['static.example.test, cdn.example.test'],
    ]);

    it('does not call the app\'s own frames third party on an entry with no page url', function () {
        $payload = thirdPartyClientError();
        unset($payload['url']);
        $payload['stack'] = "TypeError: x\n    at track (https://app.test/a.js:1:2)";
        $payload['source'] = 'https://app.test/a.js';

        $context = classifiedClientError($payload, [
            'observability-log.client.classify_errors' => true,
            'observability-log.client.first_party_hosts' => ['cdn.example.com'],
        ]);

        expect($context['error_class'])->toBe('app');
    });

    it('ignores first-party hosts until classification is on', function () {
        $context = classifiedClientError(thirdPartyClientError(), ['observability-log.client.first_party_hosts' => ['cdn.example.test']]);

        expect($context)->not->toHaveKey('error_class')
            ->and($context)->not->toHaveKey('fingerprint');
    });

    it('leaves other kinds alone when classification is on', function () {
        $context = classifiedClientError(['kind' => 'vital', 'name' => 'LCP', 'value' => 1200], ['observability-log.client.classify_errors' => true]);

        expect($context)->not->toHaveKey('error_class')
            ->and($context)->not->toHaveKey('fingerprint');
    });

    it('classifies the stack after it is capped', function () {
        $payload = [
            'source' => 'https://example.test/app.js',
            'stack' => str_repeat('x', 200)."\n    at track (https://cdn.example.test/app.js:1:2)",
        ] + thirdPartyClientError();

        $context = classifiedClientError($payload, [
            'observability-log.client.classify_errors' => true,
            'observability-log.client.stack_max_bytes' => 100,
        ]);

        expect($context['stack'])->toHaveLength(100)
            ->and($context['error_class'])->toBe('app');
    });

    it('lists both fields for client.error in the standard and strict presets', function () {
        expect(Standard::lists()['client.error'])->toContain('error_class', 'fingerprint')
            ->and(Standard::emitted()['client.error'])->toContain('error_class', 'fingerprint')
            ->and(Strict::lists()['client.error'])->toContain('error_class', 'fingerprint');
    });

    it('keeps both fields under an enforced preset that throws on stray fields', function (string $preset) {
        $context = classifiedClientError(thirdPartyClientError(), [
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => $preset,
            'observability-log.fields.unlisted' => 'throw',
        ]);

        expect($context['error_class'])->toBe('third_party')
            ->and($context['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/')
            ->and(array_key_exists('error_message', $context))->toBe($preset === 'standard');
    })->with(['standard', 'strict']);
});

describe('client error class beside the field and deny lists', function () {
    it('classifies before a preset drops the page address', function (string $preset) {
        $plain = classifiedClientError(thirdPartyClientError(), ['observability-log.client.classify_errors' => true]);

        app('log')->forgetChannel('client-error-class');

        $listed = classifiedClientError(thirdPartyClientError(), [
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => $preset,
        ]);

        expect($listed)->not->toHaveKey('url')
            ->and($listed)->not->toHaveKey('path')
            ->and($listed['error_class'])->toBe('third_party')
            ->and($listed['fingerprint'] === $plain['fingerprint'])->toBe($preset === 'standard');
    })->with(['standard', 'strict']);

    it('classifies when a deny rule removes every field the class was read from', function () {
        $context = classifiedClientError(thirdPartyClientError(), [
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.never.lines' => ['client.error' => ['url', 'host', 'path', 'source', 'stack', 'error_message', 'error_type']],
        ]);

        expect($context)->not->toHaveKeys(['url'])
            ->and($context)->not->toHaveKeys(['stack'])
            ->and($context['error_class'])->toBe('third_party');
    });

    it('keeps the class and fingerprint of a stack that has a query parameter blanked', function (string $rest) {
        $payload = array_merge(thirdPartyClientError(), [
            'stack' => "TypeError: x\n    at track (https://cdn.example.test/app-3f2a91c4.js?token=".str_repeat('a', 300).":1:2)\n    at load (https://example.test/app.js?token=abc:3:4)".$rest,
        ]);

        $plain = classifiedClientError($payload, ['observability-log.client.classify_errors' => true]);

        app('log')->forgetChannel('client-error-class');

        $context = classifiedClientError($payload, [
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.never.query_parameters' => ['token'],
        ]);

        expect($context['stack'])->toContain('token=[redacted]')->not->toContain('token=a')
            ->and($context['error_class'])->toBe('third_party')
            ->and($context['fingerprint'])->toBe($plain['fingerprint']);
    })->with([
        'within the byte limit' => [''],
        'past the byte limit' => [str_repeat("\n    at next (https://example.test/app.js:5:6)", 200)],
    ]);

    it('makes no fingerprint from a denied value', function (array $first, array $second) {
        $config = [
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.never.values' => ['/[a-z]+@example\.test/'],
            'observability-log.fields.never.query_parameters' => ['token'],
        ];

        $a = classifiedClientError(['kind' => 'error', 'message' => 'm', ...$first], $config);

        app('log')->forgetChannel('client-error-class');

        $b = classifiedClientError(['kind' => 'error', 'message' => 'm', ...$second], $config);

        expect($a['fingerprint'])->toBe($b['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/')
            ->and($a['error_class'])->toBe('app');
    })->with([
        'message' => [['message' => 'No member ann@example.test'], ['message' => 'No member bob@example.test']],
        'past the byte limit' => [['message' => str_repeat('x', 600).' ann@example.test'], ['message' => str_repeat('x', 600).' bob@example.test']],
        'query parameter in the message' => [['message' => 'Cannot open /reset?token=abcxyz'], ['message' => 'Cannot open /reset?token=qrstuv']],
        'type' => [['type' => 'ann@example.test'], ['type' => 'bob@example.test']],
        'file' => [['stack' => 'at load (https://x.test/ann@example.test/app.js:1:2)'], ['stack' => 'at load (https://x.test/bob@example.test/app.js:1:2)']],
    ]);

    it('writes the browser and the server fingerprint side by side', function (string $preset) {
        $lists = [
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => $preset,
            'observability-log.exceptions.fingerprint' => true,
            'observability-log.client.classify_errors' => true,
        ];

        $server = reportedExceptionLine(new RuntimeException('failed'), $lists);
        $browser = classifiedClientError(thirdPartyClientError(), $lists);

        expect($server['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/')
            ->and($browser['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/')
            ->and($server)->not->toHaveKey('error_class');
    })->with(['standard', 'strict']);

    it('can drop the browser fingerprint and keep the server one', function () {
        $deny = [
            'observability-log.exceptions.fingerprint' => true,
            'observability-log.client.classify_errors' => true,
            'observability-log.fields.never.lines' => ['client.error' => ['fingerprint']],
        ];

        expect(reportedExceptionLine(new RuntimeException('failed'), $deny))->toHaveKey('fingerprint')
            ->and(classifiedClientError(thirdPartyClientError(), $deny))->not->toHaveKey('fingerprint');
    });
});

describe('what the fingerprint may be made from', function () {
    $fingerprint = function (array $payload, array $config): string {
        app('log')->forgetChannel('client-error-class');

        return classifiedClientError($payload + ['kind' => 'error', 'type' => 'Error', 'url' => 'https://example.test/x'], [
            'observability-log.client.classify_errors' => true,
            'observability-log.client.channel' => 'client-error-class',
            ...$config,
        ])['fingerprint'];
    };

    $strict = ['observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'strict'];
    $standard = ['observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'standard'];
    $stack = "Error: x\n    at t (https://example.test/build/a.js:1:1)";

    it('leaves out a message the line does not keep', function (array $config, ?string $stack, string $naming) use ($fingerprint) {
        $config['observability-log.naming'] = $naming;

        expect($fingerprint(['message' => 'No appointment for Jane Smith', 'stack' => $stack], $config))
            ->toBe($fingerprint(['message' => 'No appointment for John Brown', 'stack' => $stack], $config));
    })->with([
        'strict' => [$strict],
        'strict that throws' => [$strict + ['observability-log.fields.unlisted' => 'throw']],
        'its older name denied' => [['observability-log.fields.never.fields' => ['error_message']]],
        'its newer name denied' => [['observability-log.fields.never.fields' => ['exception.message']]],
        'denied on the line' => [['observability-log.fields.never.lines' => ['client.error' => ['error_message']]]],
        'a list without it' => [['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['client.error' => ['fingerprint']]]],
        'a shape it does not have' => [['observability-log.fields.shapes' => ['error_message' => '/\Aok\z/']]],
    ])->with(['no stack' => [null], 'a minified function' => [$stack]])->with(['otel', 'legacy']);

    it('tells messages apart where the line keeps them', function (array $config, string $naming) use ($fingerprint, $stack) {
        $config['observability-log.naming'] = $naming;

        expect($fingerprint(['message' => 'No appointment for Jane Smith', 'stack' => $stack], $config))
            ->not->toBe($fingerprint(['message' => 'No appointment for John Brown', 'stack' => $stack], $config));
    })->with([
        'no list' => [[]],
        'standard' => [$standard],
        'strict with the message added' => [$strict + ['observability-log.fields.add' => ['client.error' => ['error_message']]]],
    ])->with(['otel', 'legacy']);

    it('follows the name the line is written under', function () use ($fingerprint, $strict) {
        $lists = ['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['client.error' => ['fingerprint', 'error_message']]];
        $same = fn (array $config) => $fingerprint(['message' => 'for Jane'], $config) === $fingerprint(['message' => 'for John'], $config);

        expect($same($lists))->toBeFalse();

        ClientSensor::message(fn () => 'client.error');

        expect($same($lists))->toBeTrue()->and($same($strict))->toBeTrue();
    });

    it('leaves out a type and a page address that the strict preset does not write', function (string $naming) use ($fingerprint, $strict, $standard) {
        $jane = ['message' => 'x', 'type' => 'No Jane Smith', 'stack' => "x\n    at https://example.test/members/jane:10:5"];
        $john = ['message' => 'x', 'type' => 'No John Brown', 'stack' => "x\n    at https://example.test/members/john:10:5"];
        $name = ['observability-log.naming' => $naming];

        expect($fingerprint($jane, $strict + $name))->toBe($fingerprint($john, $strict + $name))
            ->and($fingerprint($jane, $standard + $name))->not->toBe($fingerprint($john, $standard + $name));
    })->with(['otel', 'legacy']);
});
