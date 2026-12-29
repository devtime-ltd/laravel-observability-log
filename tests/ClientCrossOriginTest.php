<?php

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

function bootCrossOriginRoutes(array $config = []): void
{
    config(array_merge(['observability-log.client.channel' => 'test-channel'], $config));

    app()->register(new ObservabilityLogServiceProvider(app()), true);
    Route::getRoutes()->refreshNameLookups();
}

function crossOriginCall(string $method, ?string $origin, array $server = []): TestResponse
{
    if ($origin !== null) {
        $server['HTTP_ORIGIN'] = $origin;
    }

    return test()->call(
        $method,
        '/_observability',
        [],
        [],
        [],
        array_merge(['CONTENT_TYPE' => 'application/json'], $server),
        $method === 'POST' ? json_encode(['entries' => [['kind' => 'error', 'message' => 'boom']]]) : null
    );
}

function hostCall(string $method, string $url, array $headers, string $contentType = 'application/json'): TestResponse
{
    $server = ['CONTENT_TYPE' => $contentType];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call(
        $method,
        $url,
        [],
        [],
        [],
        $server,
        $method === 'POST' ? json_encode(['entries' => [['kind' => 'error', 'message' => 'boom']]]) : null
    );
}

function expectClientLogs(int $times): void
{
    $channel = Mockery::mock();
    $channel->shouldReceive('log')->times($times);
    Log::shouldReceive('channel')->with('test-channel')->andReturn($channel);
}

function expectNoCorsHeaders(TestResponse $response): void
{
    foreach (['Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers', 'Access-Control-Max-Age', 'Access-Control-Allow-Credentials'] as $header) {
        expect($response->headers->has($header))->toBeFalse("unexpected {$header}");
    }
}

describe('client ingest with no allowed origins', function () {
    it('records a post from any origin with no cors headers, as before', function () {
        bootCrossOriginRoutes();
        expectClientLogs(1);

        $response = crossOriginCall('POST', 'https://elsewhere.example.com')->assertNoContent();

        expectNoCorsHeaders($response);
        expect($response->headers->has('Vary'))->toBeFalse();
    });

    it('registers no preflight route', function () {
        bootCrossOriginRoutes();

        expect(Route::has('observability-log.client.preflight'))->toBeFalse();

        $response = crossOriginCall('OPTIONS', 'https://elsewhere.example.com', ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);

        $response->assertOk()->assertHeader('Allow', 'POST');
        expectNoCorsHeaders($response);
    });
});

describe('client ingest with allowed origins', function () {
    beforeEach(fn () => bootCrossOriginRoutes([
        'observability-log.client.allowed_origins' => ['https://app.example.com', 'https://*.example.org'],
    ]));

    it('records a post with no origin header and sends no cors headers', function () {
        expectClientLogs(1);

        expectNoCorsHeaders(crossOriginCall('POST', null)->assertNoContent()->assertHeader('Vary', 'Origin'));
    });

    it('records a post from its own origin and sends no cors headers', function () {
        expectClientLogs(1);

        expectNoCorsHeaders(crossOriginCall('POST', 'http://localhost')->assertNoContent());
    });

    it('records a post from an allowed origin and echoes it back', function () {
        expectClientLogs(1);

        $response = crossOriginCall('POST', 'https://app.example.com')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com')
            ->assertHeader('Vary', 'Origin');

        expect($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
    });

    it('drops a post from an origin not on the list and still answers 204', function (string $origin) {
        Log::shouldReceive('channel')->never();

        expectNoCorsHeaders(crossOriginCall('POST', $origin)->assertNoContent()->assertHeader('Vary', 'Origin'));
    })->with([
        'other host' => 'https://evil.example.com',
        'other scheme' => 'http://app.example.com',
        'other port' => 'https://app.example.com:8443',
        'suffix trick' => 'https://app.example.com.evil.test',
        'opaque origin' => 'null',
        'path smuggled in' => 'https://app.example.com/x',
        'bare wildcard parent' => 'https://example.org',
        'two labels under a wildcard' => 'https://a.b.example.org',
        'lookalike of a wildcard parent' => 'https://evilexample.org',
        'literal wildcard' => 'https://*.example.org',
    ]);

    it('matches scheme, host and port case-insensitively, with default ports implied', function (string $origin) {
        expectClientLogs(1);

        crossOriginCall('POST', $origin)
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', $origin);
    })->with([
        'upper case' => 'HTTPS://App.Example.COM',
        'explicit default port' => 'https://app.example.com:443',
        'one label under a wildcard' => 'https://shop.example.org',
    ]);

    it('answers a preflight from an allowed origin', function () {
        $response = crossOriginCall('OPTIONS', 'https://shop.example.org', [
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://shop.example.org')
            ->assertHeader('Vary', 'Origin')
            ->assertHeader('Access-Control-Allow-Methods', 'POST')
            ->assertHeader('Access-Control-Allow-Headers', 'content-type, traceparent')
            ->assertHeader('Access-Control-Max-Age', '600');

        expect($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
    });

    it('answers a preflight from any other origin with a bare 204', function (?string $origin) {
        Log::shouldReceive('channel')->never();

        expectNoCorsHeaders(crossOriginCall('OPTIONS', $origin)->assertNoContent()->assertHeader('Vary', 'Origin'));
    })->with([
        'not on the list' => 'https://evil.example.com',
        'no origin' => null,
        'its own origin' => 'http://localhost',
    ]);

    it('never echoes a header that is not a plain origin', function () {
        Log::shouldReceive('channel')->never();

        expectNoCorsHeaders(crossOriginCall('POST', "https://app.example.com\r\nSet-Cookie: x=1")->assertNoContent());
    });
});

it('throttles preflights and posts, each with an allowance of its own', function (array|string $middleware) {
    $this->freezeTime();
    bootCrossOriginRoutes([
        'observability-log.client.allowed_origins' => ['https://app.example.com'],
        'observability-log.client.middleware' => $middleware,
    ]);
    Log::shouldReceive('channel')->andReturn(Mockery::mock()->shouldReceive('log')->andReturnNull()->getMock());

    foreach ([204, 204, 429, 429] as $status) {
        crossOriginCall('OPTIONS', 'https://app.example.com')->assertStatus($status);
    }

    foreach ([204, 204, 429] as $status) {
        crossOriginCall('POST', 'https://app.example.com')->assertStatus($status);
    }
})->with([
    'a list' => [['throttle:2,1']],
    'a string' => ['throttle:2,1'],
    'no minutes' => [['throttle:2']],
    'a prefix' => [['throttle:2,1,ours']],
    'the class' => [[Illuminate\Routing\Middleware\ThrottleRequests::class.':2,1']],
]);

it('limits preflights when the posts have no numeric throttle', function (array|string $middleware) {
    expect(DevtimeLtd\LaravelObservabilityLog\Http\ClientIngestController::preflightThrottle($middleware))->toBe('throttle:60,1,observability-preflight:');
})->with([[[]], [['throttle:client']], [['api', 5]], ['web']]);

describe('same-origin detection behind a proxy', function () {
    beforeEach(fn () => bootCrossOriginRoutes([
        'observability-log.client.allowed_origins' => ['https://other.example.com'],
    ]));

    it('records a post whose origin has the same host on another scheme', function () {
        expectClientLogs(1);

        expectNoCorsHeaders(hostCall('POST', 'http://app.test/_observability', ['Origin' => 'https://app.test'])->assertNoContent());
    });

    it('records a post the browser marks as same-origin whatever host the app sees', function () {
        expectClientLogs(1);

        expectNoCorsHeaders(hostCall('POST', 'http://internal:8080/_observability', [
            'Origin' => 'https://app.example.com',
            'Sec-Fetch-Site' => 'same-origin',
        ])->assertNoContent());
    });

    it('compares a port only when the origin names one that is not the default', function () {
        expectClientLogs(1);

        hostCall('POST', 'http://app.test:8443/_observability', ['Origin' => 'https://app.test:8443'])->assertNoContent();
    });

    it('drops a post from the same host on another explicit port', function () {
        Log::shouldReceive('channel')->never();

        hostCall('POST', 'http://app.test/_observability', ['Origin' => 'https://app.test:8443'])->assertNoContent();
    });

    it('does not treat same-site or cross-site as same-origin', function (string $site) {
        Log::shouldReceive('channel')->never();

        hostCall('POST', 'http://app.test/_observability', [
            'Origin' => 'https://shop.app.test',
            'Sec-Fetch-Site' => $site,
        ])->assertNoContent();
    })->with(['same-site', 'cross-site', 'none']);
});

describe('allowed origins as configured', function () {
    it('reads a comma-separated string as a list', function () {
        bootCrossOriginRoutes(['observability-log.client.allowed_origins' => ' https://app.example.com , https://*.example.org,']);

        expect(Route::has('observability-log.client.preflight'))->toBeTrue();

        expectClientLogs(2);

        crossOriginCall('POST', 'https://app.example.com')->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com');
        crossOriginCall('POST', 'https://shop.example.org')->assertHeader('Access-Control-Allow-Origin', 'https://shop.example.org');
        expectNoCorsHeaders(crossOriginCall('POST', 'https://evil.example.net'));
    });

    it('treats an empty string as no list', function (string $value) {
        bootCrossOriginRoutes(['observability-log.client.allowed_origins' => $value]);
        expectClientLogs(1);

        expect(Route::has('observability-log.client.preflight'))->toBeFalse();

        $response = crossOriginCall('POST', 'https://elsewhere.example.com');

        expectNoCorsHeaders($response);
        expect($response->headers->has('Vary'))->toBeFalse();
    })->with(['empty' => '', 'blank' => ' , ']);

    it('fails closed on a value it cannot read', function (mixed $value) {
        bootCrossOriginRoutes(['observability-log.client.allowed_origins' => $value]);

        expect(Route::has('observability-log.client.preflight'))->toBeTrue();

        expectClientLogs(1);

        expectNoCorsHeaders(crossOriginCall('POST', 'https://app.example.com')->assertNoContent()->assertHeader('Vary', 'Origin'));
        expectNoCorsHeaders(crossOriginCall('OPTIONS', 'https://app.example.com')->assertNoContent());
        crossOriginCall('POST', 'http://localhost')->assertNoContent();
    })->with([
        'true' => true,
        'false' => false,
        'number' => 42,
        'list of non-strings' => [[123, ['https://app.example.com']]],
    ]);
});

describe('content type', function () {
    it('reads a text/plain body from an allowed origin as json', function () {
        bootCrossOriginRoutes(['observability-log.client.allowed_origins' => ['https://app.example.com']]);
        expectClientLogs(1);

        hostCall('POST', 'http://localhost/_observability', ['Origin' => 'https://app.example.com'], 'text/plain;charset=UTF-8')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://app.example.com');
    });

    it('reads a body sent with no json content type at all', function () {
        bootCrossOriginRoutes();
        expectClientLogs(1);

        hostCall('POST', 'http://localhost/_observability', [], 'application/x-www-form-urlencoded')->assertNoContent();
    });
});
