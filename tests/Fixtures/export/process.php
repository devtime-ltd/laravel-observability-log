<?php

use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\Foundation\Application;

require __DIR__.'/../../../vendor/autoload.php';

[, $endpoint, $ending] = $argv;

ini_set('display_errors', '0');
ini_set('log_errors', '0');

$app = Application::create(options: ['extra' => ['providers' => [ObservabilityLogServiceProvider::class]]]);

$app['config']->set([
    'logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => $endpoint, 'compression' => 'none'],
]);

Log::channel('export')->info('unit.finished');

if ($ending === 'fatal') {
    ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
    str_repeat('x', 64 * 1024 * 1024);
}

if ($ending === 'exit') {
    exit(3);
}
