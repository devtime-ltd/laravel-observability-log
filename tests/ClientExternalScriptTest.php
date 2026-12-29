<?php

use DevtimeLtd\LaravelObservabilityLog\ClientScript;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;

function bootClientScriptRoute(array $config = []): void
{
    config(array_merge(['observability-log.client.channel' => 'test-channel'], $config));

    app()->register(new ObservabilityLogServiceProvider(app()), true);
}

/** @return array<string, mixed> */
function externalScriptConfig(string $html): array
{
    preg_match('/data-observability="([^"]*)"/', $html, $match);

    return json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'), true) ?? [];
}

function clientScriptVersion(): string
{
    return substr(hash('sha256', trim(file_get_contents(__DIR__.'/../resources/client.min.js'))), 0, 12);
}

describe('external client script tag', function () {
    beforeEach(function () {
        ClientScript::flushSource();
        config(['observability-log.client.channel' => 'test-channel']);
    });

    it('stays inline unless asked for the external tag', function () {
        expect(ClientScript::render(['external' => false]))->toStartWith('<script>window.__observability=');
    });

    it('renders a deferred tag that loads the agent from its route', function () {
        $html = ClientScript::render(['external' => true, 'trace_id' => 'trace-1']);

        expect($html)->toBe('<script src="/_observability/client.js?v='.clientScriptVersion().'" defer data-observability="'
            .htmlspecialchars(json_encode(externalScriptConfig($html), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
            .'"></script>')
            ->and($html)->not->toContain('window.__observability')
            ->and(externalScriptConfig($html))->toMatchArray([
                'endpoint' => '/_observability',
                'trace_id' => 'trace-1',
                'collect' => ['error', 'vital', 'action'],
                'max_errors' => 10,
                'max_bytes' => 8192,
            ]);
    });

    it('carries a csp nonce on the external tag', function () {
        expect(ClientScript::render(['external' => true, 'nonce' => 'abc123']))
            ->toStartWith('<script nonce="abc123" src="/_observability/client.js?v=');
    });

    it('keeps a hostile config value inside the attribute', function () {
        $html = ClientScript::render(['external' => true, 'trace_id' => '"><script>alert(1)</script>']);

        expect($html)->not->toContain('<script>alert(1)')
            ->and(substr_count($html, '<script'))->toBe(1)
            ->and(externalScriptConfig($html)['trace_id'])->toBe('"><script>alert(1)</script>');
    });

    it('follows the configured path and a subdirectory mount', function () {
        config(['observability-log.client.path' => '_obs']);

        app()->instance('request', Request::create('/app/pricing', 'GET', [], [], [], [
            'SCRIPT_FILENAME' => '/var/www/app/public/index.php',
            'SCRIPT_NAME' => '/app/index.php',
            'PHP_SELF' => '/app/index.php',
        ]));

        $html = ClientScript::render(['external' => true]);

        expect($html)->toContain('src="/app/_obs/client.js?v=')
            ->and(externalScriptConfig($html)['endpoint'])->toBe('/app/_obs');
    });

    it('renders through the blade directive', function () {
        expect(Blade::render("@observabilityClient(['external' => true])"))
            ->toStartWith('<script src="/_observability/client.js?v=');
    });

    it('renders nothing while the sensor is off', function () {
        config(['observability-log.client.channel' => null]);

        expect(ClientScript::render(['external' => true]))->toBe('');
    });
});

describe('endpoint option', function () {
    beforeEach(function () {
        ClientScript::flushSource();
        config(['observability-log.client.channel' => 'test-channel']);
    });

    it('overrides the computed address with an absolute url', function () {
        expect(ClientScript::render(['endpoint' => 'https://collect.example.com/_observability']))
            ->toContain('"endpoint":"https://collect.example.com/_observability"');

        $html = ClientScript::render(['external' => true, 'endpoint' => 'https://collect.example.com/_observability']);

        expect(externalScriptConfig($html)['endpoint'])->toBe('https://collect.example.com/_observability')
            ->and($html)->toContain('src="/_observability/client.js?v=');
    });

    it('ignores a value that is not an absolute http url', function (mixed $endpoint) {
        expect(ClientScript::render(['endpoint' => $endpoint]))->toContain('"endpoint":"/_observability"');
    })->with([
        'relative' => '/elsewhere',
        'javascript' => 'javascript:alert(1)',
        'protocol relative' => '//collect.example.com/x',
        'not a string' => [['https://collect.example.com']],
        'empty' => '',
    ]);
});

describe('client script route', function () {
    beforeEach(fn () => ClientScript::flushSource());

    it('is not registered while the sensor is off', function () {
        expect(Route::has('observability-log.client.script'))->toBeFalse();

        test()->get('/_observability/client.js')->assertNotFound();
    });

    it('serves the agent as a long-cached script', function () {
        bootClientScriptRoute();

        $response = test()->get('/_observability/client.js?v='.clientScriptVersion());

        $response->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        expect($response->getContent())->toBe(trim(file_get_contents(__DIR__.'/../resources/client.min.js')))
            ->and(array_map('trim', explode(',', $response->headers->get('Cache-Control'))))
            ->toEqualCanonicalizing(['public', 'max-age=31536000', 'immutable']);
    });

    it('does not let a stale or missing version be cached', function (?string $version) {
        bootClientScriptRoute();

        $response = test()->get('/_observability/client.js'.($version === null ? '' : '?v='.$version));

        $response->assertOk();

        expect(array_map('trim', explode(',', $response->headers->get('Cache-Control'))))->toContain('no-cache')
            ->not->toContain('immutable');

        expect($response->getContent())->toBe(trim(file_get_contents(__DIR__.'/../resources/client.min.js')));
    })->with([
        'missing' => null,
        'another build' => '000000000000',
        'empty' => '',
        'array' => 'x&v[]=1',
    ]);

    it('follows the configured path', function () {
        bootClientScriptRoute(['observability-log.client.path' => '_obs']);

        test()->get('/_obs/client.js')->assertOk();
    });

    it('does not run the ingest middleware', function () {
        bootClientScriptRoute(['observability-log.client.middleware' => ['throttle:1,1']]);

        Route::getRoutes()->refreshNameLookups();

        expect(Route::getRoutes()->getByName('observability-log.client.script')->gatherMiddleware())->toBe([]);

        test()->get('/_observability/client.js')->assertOk();
        test()->get('/_observability/client.js')->assertOk();
        test()->get('/_observability/client.js')->assertOk();
    });
});
