<?php

use DevtimeLtd\LaravelObservabilityLog\ObfuscateIp;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

function maskedRequestEntry(array $config): array
{
    config(array_merge([
        'observability-log.channel' => 'masking',
        'logging.channels.masking' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ], $config));

    Route::get('/masking', fn () => 'ok')->middleware(RequestSensor::class);

    test()->call('GET', '/masking', [], [], [], ['REMOTE_ADDR' => '203.0.113.77']);

    $records = app('log')->channel('masking')->getLogger()->getHandlers()[0]->getRecords();

    return end($records)->context;
}

describe('ip masking', function () {
    it('logs the ip as it arrived when no obfuscator is configured', function () {
        expect(maskedRequestEntry([])['ip'])->toBe('203.0.113.77');
    });

    it('masks the ip under the legacy name', function () {
        $entry = maskedRequestEntry(['observability-log.obfuscate_ip' => [ObfuscateIp::class, 'levelTwo']]);

        expect($entry['ip'])->toBe('203.0.0.0');
    });

    it('keeps the mask when the field is renamed', function () {
        $entry = maskedRequestEntry([
            'observability-log.obfuscate_ip' => [ObfuscateIp::class, 'levelTwo'],
            'observability-log.naming' => 'otel',
        ]);

        expect($entry['client.address'])->toBe('203.0.0.0')
            ->and($entry)->not->toHaveKey('ip');
    });

    it('keeps the mask under the standard preset, in either naming', function (string $naming, string $key) {
        $entry = maskedRequestEntry([
            'observability-log.obfuscate_ip' => [ObfuscateIp::class, 'levelTwo'],
            'observability-log.naming' => $naming,
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'standard',
        ]);

        expect($entry[$key])->toBe('203.0.0.0');
    })->with([['legacy', 'ip'], ['otel', 'client.address']]);

    it('carries no ip at all under the strict preset', function () {
        $entry = maskedRequestEntry([
            'observability-log.naming' => 'otel',
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'strict',
        ]);

        expect($entry)->not->toHaveKey('ip')->not->toHaveKey('client.address');
    });
});
