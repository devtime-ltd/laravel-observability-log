<?php

use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

const CUT_SECRET = 'acme-0123456789abcdefghij';

beforeEach(function () {
    Context::flush();
    RequestSensor::using(null);
    RequestSensor::extend(null);
    RequestSensor::message(null);

    config([
        'logging.channels.cut' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.requests.channel' => 'cut',
        'observability-log.capture_headers' => true,
        'observability-log.header_value_max_length' => 16,
        'observability-log.trace_id_max_length' => 16,
        'observability-log.fields.never.values' => ['/acme-[0-9a-z]{20}/'],
    ]);

    Route::middleware(RequestSensor::class)->get('/cut', fn () => 'ok');
});

function cutLine(): array
{
    return Log::channel('cut')->getLogger()->getHandlers()[0]->getRecords()[0]->context;
}

it('drops a header whose secret the byte limit would have cut in half', function () {
    $this->get('/cut', ['X-Upstream' => CUT_SECRET, 'X-Other' => str_repeat('o', 40)])->assertOk();

    expect(cutLine()['headers'])->not->toHaveKey('x-upstream')
        ->and(cutLine()['headers']['x-other'])->toBe(str_repeat('o', 16))
        ->and(json_encode(cutLine()))->not->toContain('acme-');
});

it('drops only the matching value of a repeated header', function () {
    $request = Request::create('/cut');
    $request->headers->set('X-Multi', [CUT_SECRET, str_repeat('o', 40)]);

    expect(DevtimeLtd\LaravelObservabilityLog\Support\FieldList::filter('m', ['headers' => RequestContext::headers($request)])['headers']['x-multi'])
        ->toBe([str_repeat('o', 16)]);
});

it('throws for such a header under throw', function () {
    config(['observability-log.fields.unlisted' => 'throw']);
    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/cut', ['X-Upstream' => CUT_SECRET]))->toThrow(ForbiddenField::class, 'headers.x-upstream');
});

it('drops a trace id whose secret the byte limit would have cut in half', function () {
    $this->get('/cut', ['X-Request-Id' => CUT_SECRET])->assertOk();

    expect(cutLine())->not->toHaveKey('trace_id')
        ->and(json_encode(cutLine()))->not->toContain('acme-');
});
