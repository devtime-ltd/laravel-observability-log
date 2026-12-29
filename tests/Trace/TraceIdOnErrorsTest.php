<?php

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    Context::flush();
    config([
        'app.debug' => false,
        'observability-log.trace.mint' => true,
        'observability-log.trace.response_header' => 'X-Trace-Id',
    ]);
    ObservabilityLog::fake();
    $this->app->make(Kernel::class)->prependMiddleware(RequestSensor::class);
    Route::get('/broken', fn () => throw new RuntimeException('broken'));
});

it('puts the trace id in the body of a JSON error reply', function () {
    (new Exceptions($this->app->make(ExceptionHandler::class)))->respond(function (Response $response) {
        $traceId = ObservabilityLog::traceId();

        if ($traceId !== null && $response instanceof JsonResponse) {
            $response->setData([...(array) $response->getData(true), 'trace_id' => $traceId]);
        }

        return $response;
    });

    $response = $this->getJson('/broken')->assertStatus(500);
    [$line] = ObservabilityLog::logged('http.request');

    $response->assertExactJson(['message' => 'Server Error', 'trace_id' => $line['trace_id']])
        ->assertHeader('X-Trace-Id', $line['trace_id']);
});

it('puts the trace id on an error page', function () {
    $views = sys_get_temp_dir().'/observability-views-'.uniqid();
    mkdir($views.'/errors', 0777, true);
    file_put_contents($views.'/errors/500.blade.php', <<<'BLADE'
        @if ($traceId = \DevtimeLtd\LaravelObservabilityLog\ObservabilityLog::traceId())
            <p>Reference: <code>{{ $traceId }}</code></p>
        @endif
        BLADE);
    config(['view.paths' => [$views]]);

    try {
        $response = $this->get('/broken')->assertStatus(500);
    } finally {
        unlink($views.'/errors/500.blade.php');
        rmdir($views.'/errors');
        rmdir($views);
    }

    $response->assertSee('Reference: <code>'.ObservabilityLog::logged('http.request')[0]['trace_id'].'</code>', false);
});
