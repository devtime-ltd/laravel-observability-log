<?php

use DevtimeLtd\LaravelObservabilityLog\Http\ClientIngestController;
use DevtimeLtd\LaravelObservabilityLog\Http\ClientScriptController;
use Illuminate\Support\Facades\Route;

$middleware = config('observability-log.client.middleware', ['throttle:60,1']);
$middleware = is_array($middleware) || is_string($middleware) ? $middleware : [];
$path = config('observability-log.client.path', '_observability');

Route::post($path, ClientIngestController::class)
    ->middleware($middleware)
    ->name('observability-log.client');

if (ClientIngestController::allowedOrigins() !== null) {
    Route::options($path, [ClientIngestController::class, 'preflight'])
        ->middleware(ClientIngestController::preflightThrottle($middleware))
        ->name('observability-log.client.preflight');
}

Route::get(rtrim($path, '/').'/client.js', ClientScriptController::class)
    ->name('observability-log.client.script');
