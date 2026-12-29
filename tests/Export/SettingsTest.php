<?php

use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Settings;

function exportSettingsFromEnv(array $variables, array $channel = []): Settings
{
    foreach ($variables as $name => $value) {
        $_SERVER[$name] = $value;
    }

    try {
        $config = require __DIR__.'/../../config/observability-log.php';
    } finally {
        foreach (array_keys($variables) as $name) {
            unset($_SERVER[$name]);
        }
    }

    config(['observability-log' => $config]);

    return Settings::resolve($channel);
}

const EXPORT_VARIABLE = 'OBSERVABILITY_LOG_EXPORT_';

it('has defaults and no endpoint when nothing is set', function () {
    $settings = exportSettingsFromEnv([]);

    expect($settings->endpoint)->toBeNull()
        ->and($settings->headers)->toBe([])
        ->and($settings->compression)->toBe('gzip')
        ->and($settings->timeout)->toBe(10000)
        ->and($settings->inlineTimeout)->toBe(2000)
        ->and($settings->transport)->toBe('http')
        ->and($settings->spoolPath)->toBe(storage_path('logs/observability-spool'))
        ->and($settings->spoolMaxBytes)->toBe(64 * 1024 * 1024)
        ->and($settings->maxRecords)->toBe(1000)
        ->and($settings->maxRequestBytes)->toBe(4 * 1024 * 1024)
        ->and($settings->resourceAttributes)->toBe([]);
});

it('has the same defaults when a published config has no export section', function () {
    $expected = exportSettingsFromEnv([]);
    config(['observability-log.export' => null]);

    expect(Settings::resolve())->toEqual($expected);
});

it('reads the package variables', function () {
    $settings = exportSettingsFromEnv([
        EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs',
        EXPORT_VARIABLE.'HEADERS' => 'authorization=Bearer%20abc,x-dataset=lines',
        EXPORT_VARIABLE.'COMPRESSION' => 'none',
        EXPORT_VARIABLE.'TIMEOUT' => '7000',
        EXPORT_VARIABLE.'INLINE_TIMEOUT' => '500',
        EXPORT_VARIABLE.'TRANSPORT' => 'spool',
        EXPORT_VARIABLE.'SPOOL_PATH' => '/var/spool/lines',
        EXPORT_VARIABLE.'SPOOL_MAX_BYTES' => '1048576',
    ]);

    expect($settings->endpoint)->toBe('https://logs.example.com/v1/logs')
        ->and($settings->headers)->toBe(['authorization' => 'Bearer abc', 'x-dataset' => 'lines'])
        ->and($settings->compression)->toBe('none')
        ->and($settings->timeout)->toBe(7000)
        ->and($settings->inlineTimeout)->toBe(500)
        ->and($settings->transport)->toBe('spool')
        ->and($settings->spoolPath)->toBe('/var/spool/lines')
        ->and($settings->spoolMaxBytes)->toBe(1048576);
});

it('works from cached config, with the variables gone', function () {
    $before = exportSettingsFromEnv([
        EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs',
        EXPORT_VARIABLE.'HEADERS' => 'authorization=abc',
    ]);
    $cached = eval('return '.var_export(config('observability-log'), true).';');
    config(['observability-log' => $cached]);

    expect(Settings::resolve())->toEqual($before)
        ->and($before->endpoint)->toBe('https://logs.example.com/v1/logs');
});

describe('precedence', function () {
    it('goes channel, package, default', function (string $key, array $values, mixed $default) {
        $variables = [EXPORT_VARIABLE.strtoupper($key) => $values[1]];

        expect(exportSettingsFromEnv($variables, [$key => $values[0]])->{$key})->toBe($values[0])
            ->and(exportSettingsFromEnv($variables)->{$key})->toEqual($values[1])
            ->and(exportSettingsFromEnv([])->{$key})->toBe($default);
    })->with([
        'endpoint' => ['endpoint', ['https://a.example.com/x', 'https://b.example.com/x'], null],
        'timeout' => ['timeout', [1, '2'], 10000],
        'compression' => ['compression', ['gzip', 'none'], 'gzip'],
    ]);

    it('lets a channel override every other setting', function () {
        $settings = exportSettingsFromEnv([EXPORT_VARIABLE.'TRANSPORT' => 'http', EXPORT_VARIABLE.'SPOOL_PATH' => '/a'], [
            'driver' => ExportHandler::DRIVER,
            'transport' => 'spool',
            'spool_path' => '/b',
            'spool_max_bytes' => 10,
            'inline_timeout' => 20,
            'max_records' => 30,
            'max_request_bytes' => 40,
            'resource_attributes' => ['cloud.region' => 'eu-central-1'],
        ]);

        expect($settings->transport)->toBe('spool')
            ->and($settings->spoolPath)->toBe('/b')
            ->and($settings->spoolMaxBytes)->toBe(10)
            ->and($settings->inlineTimeout)->toBe(20)
            ->and($settings->maxRecords)->toBe(30)
            ->and($settings->maxRequestBytes)->toBe(40)
            ->and($settings->resourceAttributes)->toBe(['cloud.region' => 'eu-central-1']);
    });

    it('takes the resource attributes of the channel in place of the package\'s', function () {
        config(['observability-log.export.resource_attributes' => ['cloud.region' => 'eu-central-1']]);

        expect(Settings::resolve()->resourceAttributes)->toBe(['cloud.region' => 'eu-central-1'])
            ->and(Settings::resolve(['resource_attributes' => ['team' => 'web']])->resourceAttributes)->toBe(['team' => 'web']);
    });
});

describe('headers', function () {
    it('never sends the package headers to an endpoint set on the channel', function () {
        $headers = [EXPORT_VARIABLE.'HEADERS' => 'authorization=package'];
        $package = [EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs'];
        $channel = ['endpoint' => 'https://third.example.com/v1/logs'];

        expect(exportSettingsFromEnv($headers + $package)->headers)->toBe(['authorization' => 'package'])
            ->and(exportSettingsFromEnv($headers + $package, ['endpoint' => ''])->headers)->toBe(['authorization' => 'package'])
            ->and(exportSettingsFromEnv($headers + $package, $channel)->headers)->toBe([])
            ->and(exportSettingsFromEnv($headers + $package, $channel + ['headers' => 'x-own=1'])->headers)->toBe(['x-own' => '1']);
    });

    it('refuses a channel with headers of its own and no endpoint of its own', function (array $endpoint, string|array $headers) {
        $channel = ['driver' => ExportHandler::DRIVER, ...$endpoint, 'headers' => $headers];
        config(['logging.channels.private' => $channel]);

        exportSettingsFromEnv([EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs'], $channel);
    })->with([
        'null endpoint' => [['endpoint' => null]],
        'empty endpoint' => [['endpoint' => ' ']],
        'no endpoint key' => [[]],
    ])->with([
        'text' => ['authorization=secret'],
        'array' => [['authorization' => 'secret']],
    ])->throws(InvalidArgumentException::class, 'The log channel [private] has headers of its own, but its endpoint is not set.');

    it('refuses one that is not in the logging config without a name', function () {
        Settings::resolve(['headers' => 'k=v']);
    })->throws(InvalidArgumentException::class, 'A log channel with the "'.ExportHandler::DRIVER.'" driver has headers of its own, but its endpoint is not set.');

    it('decodes percent-encoding, keeps "+" and "=" and skips malformed pairs', function () {
        $settings = exportSettingsFromEnv([EXPORT_VARIABLE.'HEADERS' => ' authorization = Basic%20YTpi+Yw== , x-list=a%2Cb,broken,=x,x-bad=a%0D%0Ab,bad%20name=x']);

        expect($settings->headers)->toBe(['authorization' => 'Basic YTpi+Yw==', 'x-list' => 'a,b']);
    });

    it('takes an array as written, and an empty one as no headers', function () {
        $variables = [EXPORT_VARIABLE.'HEADERS' => 'authorization=abc'];

        expect(exportSettingsFromEnv($variables, ['endpoint' => 'https://logs.example.com', 'headers' => ['x-raw' => 'a%20b']])->headers)->toBe(['x-raw' => 'a%20b'])
            ->and(exportSettingsFromEnv($variables, ['headers' => []])->headers)->toBe([]);
    });
});

it('counts an empty variable as unset', function () {
    $defaults = exportSettingsFromEnv([]);
    $names = ['ENDPOINT', 'HEADERS', 'COMPRESSION', 'TIMEOUT', 'INLINE_TIMEOUT', 'TRANSPORT', 'SPOOL_PATH', 'SPOOL_MAX_BYTES'];

    expect(exportSettingsFromEnv(array_fill_keys(array_map(fn (string $name) => EXPORT_VARIABLE.$name, $names), '')))->toEqual($defaults);
});

it('counts an empty channel key as unset', function () {
    $variables = [
        EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs',
        EXPORT_VARIABLE.'HEADERS' => 'k=v',
        EXPORT_VARIABLE.'COMPRESSION' => 'none',
        EXPORT_VARIABLE.'TIMEOUT' => '3000',
        EXPORT_VARIABLE.'TRANSPORT' => 'spool',
        EXPORT_VARIABLE.'SPOOL_PATH' => '/var/spool/lines',
    ];
    $empty = ['endpoint' => null, 'headers' => '', 'compression' => '', 'timeout' => '', 'transport' => '', 'spool_path' => ''];

    expect(exportSettingsFromEnv($variables, $empty))->toEqual(exportSettingsFromEnv($variables));
});

it('treats a number set to 0 as the default', function () {
    $settings = exportSettingsFromEnv([EXPORT_VARIABLE.'TIMEOUT' => '0', EXPORT_VARIABLE.'INLINE_TIMEOUT' => '0', EXPORT_VARIABLE.'SPOOL_MAX_BYTES' => '0']);

    expect($settings->timeout)->toBe(10000)
        ->and($settings->inlineTimeout)->toBe(2000)
        ->and($settings->spoolMaxBytes)->toBe(64 * 1024 * 1024)
        ->and(exportSettingsFromEnv([EXPORT_VARIABLE.'TIMEOUT' => '3000'], ['timeout' => 0])->timeout)->toBe(10000);
});

it('passes over a timeout that is not a whole number of milliseconds', function (string $value) {
    expect(exportSettingsFromEnv([EXPORT_VARIABLE.'TIMEOUT' => '3000'], ['timeout' => $value])->timeout)->toBe(3000)
        ->and(exportSettingsFromEnv([EXPORT_VARIABLE.'TIMEOUT' => $value])->timeout)->toBe(10000);
})->with(['-1', '5s', '1.5']);

it('passes over a compression it does not speak', function () {
    expect(exportSettingsFromEnv([EXPORT_VARIABLE.'COMPRESSION' => 'NONE'], ['compression' => 'zstd'])->compression)->toBe('none')
        ->and(exportSettingsFromEnv([EXPORT_VARIABLE.'COMPRESSION' => 'zstd'])->compression)->toBe('gzip');
});

it('takes the mode of spool files from the config, then the channel', function () {
    expect(exportSettingsFromEnv([])->spoolFileMode)->toBe(0600);

    config(['observability-log.export.spool_file_mode' => 0660]);

    expect(Settings::resolve()->spoolFileMode)->toBe(0660)
        ->and(Settings::resolve(['spool_file_mode' => 0640])->spoolFileMode)->toBe(0640);
});

it('refuses a mode for spool files that is not octal, or shuts out their owner', function (mixed $mode) {
    Settings::resolve(['spool_file_mode' => $mode]);
})->with([660, 0060, '0660', -1])->throws(InvalidArgumentException::class, 'spool_file_mode');

it('refuses an unknown transport', function () {
    exportSettingsFromEnv([EXPORT_VARIABLE.'TRANSPORT' => 'spol']);
})->throws(InvalidArgumentException::class, 'spol');

it('leaves the log channels alone when an endpoint is set', function () {
    $channels = config('logging.channels');

    $settings = exportSettingsFromEnv([EXPORT_VARIABLE.'ENDPOINT' => 'https://logs.example.com/v1/logs']);

    expect($settings->endpoint)->not->toBeNull()
        ->and(config('observability-log.channel'))->toBeNull()
        ->and(config('logging.channels'))->toBe($channels);
});
