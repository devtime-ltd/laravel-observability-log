<?php

use DevtimeLtd\LaravelObservabilityLog\Support\ClientErrorClassifier;

const CLIENT_ERROR_APP_JS = 'https://example.test/build/assets/app-3f2a91c4.js';

function classifyClient(array $error, array $firstParty = []): array
{
    return ClientErrorClassifier::classify(
        $error['message'] ?? null,
        $error['type'] ?? null,
        $error['source'] ?? null,
        $error['stack'] ?? null,
        array_key_exists('host', $error) ? $error['host'] : 'example.test',
        $firstParty,
    );
}

function chromeStack(string $message, array $frames): string
{
    return $message."\n".implode("\n", array_map(fn (string $frame) => '    at '.$frame, $frames));
}

dataset('client errors', [
    'Chrome cross-origin script error' => [['message' => 'Script error.'], 'noise'],
    'Firefox script error in lower case with no stop' => [['message' => 'script error', 'stack' => ''], 'noise'],
    'Chrome ResizeObserver' => [['message' => 'ResizeObserver loop limit exceeded'], 'noise'],
    'Firefox ResizeObserver' => [['message' => 'ResizeObserver loop completed with undelivered notifications.', 'stack' => '@'.CLIENT_ERROR_APP_JS.':1:2'], 'noise'],
    'Chrome extension frame' => [[
        'message' => "Cannot read properties of null (reading 'style')",
        'type' => 'TypeError',
        'stack' => chromeStack("TypeError: Cannot read properties of null (reading 'style')", ['inject (chrome-extension://kbfnbcaeplbcioakkpcpgfkobkghlhen/content.js:1:2207)']),
    ], 'noise'],
    'Firefox extension frame' => [[
        'message' => 'e is undefined',
        'type' => 'TypeError',
        'stack' => "inject@moz-extension://0f9d2a1e-8c2b-4c55-9b1e-6f5a3c2d1e0f/content.js:10:5\n@".CLIENT_ERROR_APP_JS.':1:2',
    ], 'noise'],
    'Safari masked extension frame' => [[
        'message' => "undefined is not an object (evaluating 'a.style')",
        'type' => 'TypeError',
        'stack' => "@webkit-masked-url://hidden/:15:3\nglobal code@".CLIENT_ERROR_APP_JS.':1:2',
    ], 'noise'],
    'Safari extension source with no stack' => [['message' => 'oops', 'source' => 'safari-web-extension://ABCDEF12-3456/script.js'], 'noise'],
    'Non-Error promise rejection with no detail' => [['message' => 'Non-Error promise rejection captured with value: undefined'], 'noise'],
    'agent rejection with no reason' => [['message' => 'Unhandled rejection', 'type' => 'UnhandledRejection'], 'noise'],

    'webpack ChunkLoadError in Chrome' => [[
        'message' => "Loading chunk 123 failed.\n(error: https://example.test/static/js/123.abcdef12.chunk.js)",
        'type' => 'ChunkLoadError',
        'stack' => chromeStack('ChunkLoadError: Loading chunk 123 failed.', ['__webpack_require__.f.j (https://example.test/static/js/runtime-main.abcdef12.js:1:2650)']),
    ], 'chunk_load'],
    'ChunkLoadError by type alone' => [['message' => 'boom', 'type' => 'ChunkLoadError'], 'chunk_load'],
    'webpack CSS chunk' => [['message' => "Loading CSS chunk 42 failed.\n(/static/css/42.3f2a91c4.css)"], 'chunk_load'],
    'Vite in Chrome' => [['message' => 'Failed to fetch dynamically imported module: https://example.test/build/assets/Settings-BqX9aZ_1.js', 'type' => 'TypeError'], 'chunk_load'],
    'Vite in Firefox' => [['message' => 'error loading dynamically imported module: https://example.test/build/assets/Settings-BqX9aZ_1.js', 'type' => 'TypeError'], 'chunk_load'],
    'Vite in Safari' => [['message' => 'Importing a module script failed.', 'type' => 'TypeError'], 'chunk_load'],
    'Vite CSS preload' => [['message' => 'Unable to preload CSS for /build/assets/app-3f2a91c4.css'], 'chunk_load'],

    'Chrome fetch' => [['message' => 'Failed to fetch', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: Failed to fetch', ['load (' . CLIENT_ERROR_APP_JS . ':1:2)'])], 'network'],
    'Chrome fetch naming the host' => [['message' => 'Failed to fetch (api.example.test)', 'type' => 'TypeError'], 'network'],
    'Firefox fetch' => [['message' => 'NetworkError when attempting to fetch resource.', 'type' => 'TypeError'], 'network'],
    'Safari fetch' => [['message' => 'Load failed', 'type' => 'TypeError'], 'network'],
    'React Native fetch' => [['message' => 'Network request failed', 'type' => 'TypeError'], 'network'],
    'axios' => [['message' => 'Network Error', 'type' => 'AxiosError'], 'network'],
    'Safari offline' => [['message' => 'The Internet connection appears to be offline.', 'type' => 'TypeError'], 'network'],
    'Safari connection lost' => [['message' => 'The network connection was lost.', 'type' => 'TypeError'], 'network'],
    'Chrome abort' => [['message' => 'The user aborted a request.', 'type' => 'AbortError'], 'network'],
    'Chrome abort signal' => [['message' => 'signal is aborted without reason', 'type' => 'AbortError'], 'network'],
    'Firefox abort' => [['message' => 'The operation was aborted. ', 'type' => 'DOMException'], 'network'],
    'axios timeout' => [['message' => 'timeout of 10000ms exceeded', 'type' => 'AxiosError'], 'network'],
    'fetch timeout signal' => [['message' => 'signal timed out', 'type' => 'TimeoutError'], 'network'],

    'Chrome top frame on a tag manager' => [[
        'message' => "Cannot read properties of undefined (reading 'push')",
        'type' => 'TypeError',
        'stack' => chromeStack('TypeError: x', ['r (https://www.googletagmanager.com/gtm.js?id=GTM-ABC123:123:45)', 'init (' . CLIENT_ERROR_APP_JS . ':1:2)']),
    ], 'third_party'],
    'Firefox top frame on a payment script' => [['message' => 'n is null', 'type' => 'TypeError', 'stack' => "n@https://js.stripe.com/v3/:1:2345\n@".CLIENT_ERROR_APP_JS.':4:5'], 'third_party'],
    'third-party source with no stack' => [['message' => 'fbq is not defined', 'type' => 'ReferenceError', 'source' => 'https://connect.facebook.net/en_US/fbevents.js'], 'third_party'],

    'Chrome app error' => [[
        'message' => "Cannot read properties of undefined (reading 'map')",
        'type' => 'TypeError',
        'stack' => chromeStack("TypeError: Cannot read properties of undefined (reading 'map')", ['renderList (' . CLIENT_ERROR_APP_JS . ':12:3456)', 'HTMLButtonElement.onclick (' . CLIENT_ERROR_APP_JS . ':1:99)']),
    ], 'app'],
    'Firefox app error' => [['message' => 'list is undefined', 'type' => 'TypeError', 'stack' => "renderList@".CLIENT_ERROR_APP_JS.":12:3456\n@".CLIENT_ERROR_APP_JS.':1:99'], 'app'],
    'Safari app error' => [['message' => "undefined is not an object (evaluating 'list.map')", 'type' => 'TypeError', 'stack' => "renderList@".CLIENT_ERROR_APP_JS.":12:3456\nglobal code@".CLIENT_ERROR_APP_JS.':1:99'], 'app'],
    'Chrome anonymous frame' => [['message' => 'boom', 'type' => 'Error', 'stack' => chromeStack('Error: boom', [CLIENT_ERROR_APP_JS . ':12:34'])], 'app'],
    'script error with a usable stack' => [['message' => 'Script error.', 'stack' => chromeStack('Error', ['run (' . CLIENT_ERROR_APP_JS . ':1:2)'])], 'app'],
    'rejection with a reason' => [['message' => 'checkout failed', 'type' => 'UnhandledRejection'], 'app'],
    'first-party source with no stack' => [['message' => 'x is not defined', 'type' => 'ReferenceError', 'source' => CLIENT_ERROR_APP_JS], 'app'],
]);

describe('error class', function () {
    it('classifies realistic browser errors', function (array $error, string $class) {
        expect(classifyClient($error)['error_class'])->toBe($class);
    })->with('client errors');

    it('calls a chunk load error with an extension frame noise', function () {
        $error = [
            'message' => 'Loading chunk 7 failed.',
            'type' => 'ChunkLoadError',
            'stack' => chromeStack('ChunkLoadError: Loading chunk 7 failed.', ['a (chrome-extension://abc/background.js:1:2)']),
        ];

        expect(classifyClient($error)['error_class'])->toBe('noise');
    });

    it('keeps the real class of an error whose stack passes through an extension lower down', function () {
        $app = ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', [
            'render (https://example.test/assets/app.js:1:1)',
            'window.fetch (chrome-extension://abc/inject.js:1:1)',
            'load (https://example.test/assets/app.js:2:2)',
        ])];
        $network = ['message' => 'Failed to fetch'] + $app;

        expect(classifyClient($app)['error_class'])->toBe('app')
            ->and(classifyClient($network)['error_class'])->toBe('network');
    });

    it('calls an error noise when its top frame is an extension, past native frames', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', [
            'Array.forEach (<anonymous>)',
            'inject (chrome-extension://abc/content.js:1:2)',
            'load ('.CLIENT_ERROR_APP_JS.':2:2)',
        ])];

        expect(classifyClient($error)['error_class'])->toBe('noise');
    });

    it('calls an error noise when every frame is an extension', function () {
        $error = ['message' => 'boom', 'stack' => "a@moz-extension://abc/one.js:1:2
b@moz-extension://abc/two.js:3:4"];

        expect(classifyClient($error)['error_class'])->toBe('noise');
    });

    it('does not call an app error noise because its source is an extension when the stack says otherwise', function () {
        $error = ['message' => 'boom', 'source' => 'chrome-extension://abc/content.js', 'stack' => chromeStack('Error: boom', ['load ('.CLIENT_ERROR_APP_JS.':2:2)'])];

        expect(classifyClient($error)['error_class'])->toBe('app');
    });

    it('matches browser network and chunk phrases with the prefixes and tails browsers add', function (string $message, string $class) {
        $error = ['message' => $message, 'stack' => chromeStack('Error', ['load ('.CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($error)['error_class'])->toBe($class);
    })->with([
        ['Uncaught TypeError: Failed to fetch', 'network'],
        ['Uncaught (in promise) TypeError: Failed to fetch', 'network'],
        ['TypeError: Load failed (api.example.test)', 'network'],
        ['AbortError: The user aborted a request.', 'network'],
        ['This operation was aborted', 'network'],
        ['Request aborted', 'network'],
        ['The request timed out.', 'network'],
        ['TypeError: error loading dynamically imported module: https://example.test/build/assets/Settings-BqX9aZ_1.js', 'chunk_load'],
        ['Importing a module script failed.', 'chunk_load'],
        ['Loading chunk vendors~main failed.', 'chunk_load'],
    ]);

    it('leaves the app\'s own messages that only contain a browser phrase as app', function (string $message) {
        $error = ['message' => $message, 'type' => 'Error', 'stack' => chromeStack("Error: {$message}", ['load ('.CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($error)['error_class'])->toBe('app');
    })->with([
        'Failed to fetch orders: 500',
        'Payment request timed out',
        'Load failed: could not parse profile',
        'Load failed: invoice template missing',
        'Network request failed validation',
        'Request aborted by the user',
        'The operation was aborted because the form is invalid',
        'Failed to fetch dynamically imported module list from the API',
        'Loading chunk of the report failed',
        'Unable to preload CSS',
        'ResizeObserved panel failed to fetch',
        'Could not complete: Failed to fetch',
    ]);

    it('calls a network error from a third-party host network', function () {
        $error = [
            'message' => 'Failed to fetch',
            'type' => 'TypeError',
            'stack' => chromeStack('TypeError: Failed to fetch', ['send (https://cdn.segment.com/analytics.js/v1/abc/analytics.min.js:1:2)']),
        ];

        expect(classifyClient($error)['error_class'])->toBe('network');
    });

    it('calls a chunk load error network-shaped message chunk_load', function () {
        expect(classifyClient(['message' => 'Failed to fetch dynamically imported module: '.CLIENT_ERROR_APP_JS])['error_class'])->toBe('chunk_load');
    });

    it('takes the top frame that carries a file, past native frames', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', ['Array.forEach (<anonymous>)', 'r (https://www.googletagmanager.com/gtm.js:1:2)'])];

        expect(classifyClient($error)['error_class'])->toBe('third_party');
    });

    it('treats an exact first-party host as the app', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', ['f (https://cdn.example.test/app.js:1:2)'])];

        expect(classifyClient($error)['error_class'])->toBe('third_party')
            ->and(classifyClient($error, ['cdn.example.test'])['error_class'])->toBe('app')
            ->and(classifyClient($error, ['CDN.Example.Test'])['error_class'])->toBe('app');
    });

    it('treats a subdomain of a wildcard first-party host as the app', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', ['f (https://static.cdn.example.test/app.js:1:2)'])];

        expect(classifyClient($error, ['*.example.test'])['error_class'])->toBe('app');
    });

    it('does not let a wildcard match a lookalike host or the bare domain', function () {
        $lookalike = ['message' => 'boom', 'source' => 'https://example.test.evil.com/x.js'];
        $bare = ['message' => 'boom', 'source' => 'https://example.org/x.js'];

        expect(classifyClient($lookalike, ['*.example.test'])['error_class'])->toBe('third_party')
            ->and(classifyClient($bare, ['*.example.org'])['error_class'])->toBe('third_party');
    });

    it('cannot call anything third party with no page host and no first-party hosts', function () {
        $error = ['message' => 'boom', 'source' => 'https://www.googletagmanager.com/gtm.js', 'host' => null];

        expect(classifyClient($error)['error_class'])->toBe('app');
    });

    it('never calls a frame third party when the page host is unknown, whatever the first-party hosts', function (string $frame) {
        $error = ['message' => 'boom', 'host' => null, 'stack' => chromeStack('Error: boom', ["onPress ({$frame}:1:2345)"])];

        expect(classifyClient($error, ['cdn.example.com'])['error_class'])->toBe('app')
            ->and(classifyClient($error)['error_class'])->toBe('app');
    })->with([
        'an app bundle url' => ['app:///main.jsbundle'],
        'a file path' => ['file:///var/containers/Bundle/Application/ABC/App.app/main.jsbundle'],
        'a bare bundle name' => ['index.android.bundle'],
        'an http url' => ['https://app.test/a.js'],
    ]);

    it('never calls a frame with no http host third party when the page host is known', function (string $frame) {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', ["onPress ({$frame}:1:2)"])];

        expect(classifyClient($error)['error_class'])->toBe('app');
    })->with([
        'a Capacitor url' => ['capacitor://localhost/main.js'],
        'an app bundle url' => ['app:///main.jsbundle'],
        'webpack internal' => ['webpack-internal:///./src/app.js'],
    ]);

    it('treats a bundle with no host as the app', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error: boom', ['onPress (index.android.bundle:1:2345)'])];

        expect(classifyClient($error)['error_class'])->toBe('app');
    });
});

describe('fingerprint', function () {
    it('is sixteen lowercase hex characters', function () {
        expect(classifyClient(['message' => 'boom'])['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/');
    });

    it('matches the same error across builds', function (string $first, string $second) {
        $error = fn (string $file, int $line) => [
            'message' => 'list is undefined',
            'type' => 'TypeError',
            'stack' => chromeStack('TypeError: list is undefined', ["renderList ({$file}:{$line}:".($line * 7).')']),
        ];

        expect(classifyClient($error($first, 12))['fingerprint'])->toBe(classifyClient($error($second, 980))['fingerprint']);
    })->with([
        'dash hash' => ['https://example.test/build/assets/app-3f2a91c4.js', 'https://example.test/build/assets/app-9b1c77e0.js'],
        'dot hash' => ['https://example.test/index.3f2a91c4.js', 'https://example.test/index.77e0aa12.js'],
        'upper-case hash' => ['https://example.test/chunk-ABCD1234.js', 'https://example.test/chunk-WXYZ9876.js'],
        'Vite hash with a dash and an underscore' => ['https://example.test/build/assets/Settings-BqX9aZ_1.js', 'https://example.test/build/assets/Settings-Cd-3kLmN.js'],
        'webpack chunk' => ['https://example.test/static/js/main.3f2a91c4e5b6a7d8.chunk.js', 'https://example.test/static/js/main.0a1b2c3d4e5f6a7b.chunk.js'],
        'Next.js build id directory' => ['https://example.test/_next/static/aB3dE5fG7hI9jK1lM2nO/pages/_app-3f2a91c4e5b6a7d8.js', 'https://example.test/_next/static/Zy9xW8vU7tS6rQ5pO4nM/pages/_app-0a1b2c3d4e5f6a7b.js'],
        'query and fragment' => ['https://example.test/app.js?v=1#x', 'https://example.test/app.js?v=2'],
    ]);

    it('matches the same path served from another first-party host', function () {
        $error = fn (string $file) => ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ["renderList ({$file}:1:2)"])];

        expect(classifyClient($error('https://example.test/build/app-3f2a91c4.js'), ['*.example.test'])['fingerprint'])
            ->toBe(classifyClient($error('https://cdn.example.test/build/app-9b1c77e0.js'), ['*.example.test'])['fingerprint']);
    });

    it('matches across builds in Firefox and Safari stacks', function () {
        $firefox = ['message' => 'list is undefined', 'type' => 'TypeError', 'stack' => 'renderList@https://example.test/build/assets/app-3f2a91c4.js:12:3456'];
        $safari = ['message' => "undefined is not an object (evaluating 'list.map')", 'type' => 'TypeError', 'stack' => 'renderList@https://example.test/build/assets/app-9b1c77e0.js:80:12'];

        expect(classifyClient($firefox)['fingerprint'])->toBe(classifyClient($safari)['fingerprint']);
    });

    it('matches across builds when the function name is minified', function () {
        $first = ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ['e.t (https://example.test/app-3f2a91c4.js:1:2)'])];
        $second = ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ['n.r (https://example.test/app-9b1c77e0.js:1:9)'])];

        expect(classifyClient($first)['fingerprint'])->toBe(classifyClient($second)['fingerprint']);
    });

    it('keeps a readable name in a file name apart from a hash', function () {
        $error = fn (string $file) => ['message' => 'boom', 'stack' => chromeStack('Error', ["run (https://example.test/{$file}:1:2)"])];

        expect(classifyClient($error('settings-page.js'))['fingerprint'])->not->toBe(classifyClient($error('billing-page.js'))['fingerprint'])
            ->and(classifyClient($error('Base64Encoder.js'))['fingerprint'])->not->toBe(classifyClient($error('Utf8Encoder.js'))['fingerprint']);
    });

    it('matches the same method under different minified owners across builds', function () {
        $first = ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ['Xe.handleClick (https://example.test/assets/index-3f2a91c4.js:1:100)'])];
        $second = ['message' => 'bang', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: bang', ['Qe.handleClick (https://example.test/assets/index-9b1c77e0.js:1:150)'])];

        expect(classifyClient($first)['fingerprint'])->toBe(classifyClient($second)['fingerprint']);
    });

    it('differs across methods under the same minified owner', function () {
        $error = fn (string $function) => ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ["{$function} (https://example.test/assets/index-3f2a91c4.js:1:100)"])];

        expect(classifyClient($error('Xe.handleClick'))['fingerprint'])->not->toBe(classifyClient($error('Xe.handleSubmit'))['fingerprint']);
    });

    it('tells apart two different TypeErrors in one minified file with one-letter function names', function () {
        $first = ['message' => "Cannot read properties of undefined (reading 'id')", 'type' => 'TypeError', 'stack' => chromeStack('TypeError: x', ['e (https://example.test/assets/index-3f2a91c4.js:1:100)'])];
        $second = ['message' => 'n.map is not a function', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: x', ['t (https://example.test/assets/index-3f2a91c4.js:1:98765)'])];

        expect(classifyClient($first)['fingerprint'])->not->toBe(classifyClient($second)['fingerprint']);
    });

    it('matches the same minified error across two builds', function () {
        $error = fn (string $build, string $function, int $col) => [
            'message' => 'n.map is not a function',
            'type' => 'TypeError',
            'stack' => chromeStack('TypeError: n.map is not a function', ["{$function} (https://example.test/assets/index-{$build}.js:1:{$col})", "r.o (https://example.test/assets/index-{$build}.js:1:5)"]),
        ];

        expect(classifyClient($error('3f2a91c4', 't', 98765))['fingerprint'])->toBe(classifyClient($error('9b1c77e0', 'a', 99012))['fingerprint']);
    });

    it('tells apart the same message thrown from two minified files', function () {
        $error = fn (string $file) => ['message' => 'n.map is not a function', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: x', ["t (https://example.test/assets/{$file}:1:2)"])];

        expect(classifyClient($error('index-3f2a91c4.js'))['fingerprint'])->not->toBe(classifyClient($error('admin-3f2a91c4.js'))['fingerprint']);
    });

    it('reads the method from Firefox nesting and Chrome aliases', function () {
        $chrome = ['message' => 'a', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: a', ['Object.Xe [as handleClick] (https://example.test/app.js:1:2)'])];
        $firefox = ['message' => 'b', 'type' => 'TypeError', 'stack' => 'Xe/handleClick/<@https://example.test/app.js:3:4'];
        $chromeDotted = ['message' => 'c', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: c', ['Qe.handleClick (https://example.test/app.js:5:6)'])];

        expect(classifyClient($firefox)['fingerprint'])->toBe(classifyClient($chromeDotted)['fingerprint'])
            ->and(classifyClient($chrome)['fingerprint'])->toBe(classifyClient($chromeDotted)['fingerprint']);
    });

    it('differs across functions in the same file', function () {
        $error = fn (string $function) => ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', ["{$function} (".CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($error('renderList'))['fingerprint'])->not->toBe(classifyClient($error('saveForm'))['fingerprint']);
    });

    it('differs by type in the same file and function', function () {
        $error = fn (string $type) => ['message' => 'boom', 'type' => $type, 'stack' => chromeStack("{$type}: boom", ['renderList ('.CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($error('TypeError'))['fingerprint'])->not->toBe(classifyClient($error('RangeError'))['fingerprint']);
    });

    it('shares a fingerprint for different messages with the same type in the same file and function', function () {
        $error = fn (string $message) => ['message' => $message, 'type' => 'TypeError', 'stack' => chromeStack("TypeError: {$message}", ['renderList ('.CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($error('a is undefined'))['fingerprint'])->toBe(classifyClient($error('b is null'))['fingerprint']);
    });

    it('differs by class for the same frame', function () {
        $app = ['message' => 'boom', 'stack' => chromeStack('Error', ['send ('.CLIENT_ERROR_APP_JS.':1:2)'])];
        $network = ['message' => 'Failed to fetch', 'stack' => chromeStack('Error', ['send ('.CLIENT_ERROR_APP_JS.':1:2)'])];

        expect(classifyClient($app)['fingerprint'])->not->toBe(classifyClient($network)['fingerprint']);
    });

    it('uses the first in-app frame below third-party frames', function () {
        $error = fn (string $build) => ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', [
            'r (https://www.googletagmanager.com/gtm.js?id=GTM-ABC123:1:2)',
            "track (https://example.test/build/app-{$build}.js:3:4)",
        ])];
        $other = ['message' => 'boom', 'type' => 'TypeError', 'stack' => chromeStack('TypeError: boom', [
            'r (https://www.googletagmanager.com/gtm.js?id=GTM-ABC123:1:2)',
            'checkout (https://example.test/build/app-3f2a91c4.js:3:4)',
        ])];

        expect(classifyClient($error('3f2a91c4'))['fingerprint'])->toBe(classifyClient($error('9b1c77e0'))['fingerprint'])
            ->and(classifyClient($error('3f2a91c4'))['fingerprint'])->not->toBe(classifyClient($other)['fingerprint']);
    });

    it('falls back to the message with numbers, strings, ids and urls normalised', function () {
        $first = ['message' => "Request 123 for 'abc' failed at https://api.example.test/v1/orders?id=9 (0xdeadbeef, 3f2a91c4e5b6a7d8, 0f9d2a1e-8c2b-4c55-9b1e-6f5a3c2d1e0f)", 'type' => 'Error'];
        $second = ['message' => "Request  4567 for \"xyz\" failed at https://api.example.test/v2/users (0x1f, 0a1b2c3d4e5f6a7b, 11111111-2222-3333-4444-555555555555)", 'type' => 'Error'];
        $different = ['message' => 'Order 1 was rejected', 'type' => 'Error'];

        expect(classifyClient($first)['fingerprint'])->toBe(classifyClient($second)['fingerprint'])
            ->and(classifyClient($first)['fingerprint'])->not->toBe(classifyClient($different)['fingerprint']);
    });

    it('caps the normalised message at 200 characters', function () {
        $prefix = str_repeat('word ', 40);

        expect(classifyClient(['message' => $prefix.'one ending'])['fingerprint'])
            ->toBe(classifyClient(['message' => $prefix.'another ending'])['fingerprint']);
    });

    it('falls back to the message when every frame is third party', function () {
        $error = fn (string $message) => ['message' => $message, 'stack' => chromeStack('Error', ['r (https://www.googletagmanager.com/gtm.js:1:2)'])];

        expect(classifyClient($error('first'))['fingerprint'])->not->toBe(classifyClient($error('second'))['fingerprint']);
    });
});

describe('hostile input', function () {
    it('never throws and always answers a class and a fingerprint', function (array $error) {
        $result = classifyClient($error);

        expect($result['error_class'])->toBeIn(ClientErrorClassifier::CLASSES)
            ->and($result['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/');
    })->with([
        'nothing at all' => [['message' => null, 'type' => null, 'source' => null, 'stack' => null, 'host' => null]],
        'empty strings' => [['message' => '', 'type' => '', 'source' => '', 'stack' => '', 'host' => '']],
        'one long line at the stack cap' => [['message' => 'boom', 'stack' => '    at '.str_repeat('a', 4090)]],
        'a long line of at and parentheses' => [['message' => 'boom', 'stack' => 'at '.str_repeat('f (', 1360)]],
        'a long line of at signs' => [['message' => 'boom', 'stack' => str_repeat('@a:', 1365)]],
        'a long line of spaced words' => [['message' => 'boom', 'stack' => str_repeat('a ', 2048).'@']],
        'binary junk' => [['message' => implode('', array_map('chr', range(0, 255))), 'stack' => str_repeat(implode('', array_map('chr', range(255, 0, -1))), 16), 'source' => "\xff\xfe\x00http://"]],
        'invalid UTF-8' => [['message' => "\xc3\x28 \xa0\xa1", 'type' => "\xe2\x28\xa1", 'stack' => "at f\xc3\x28 (https://ex\xa0ample.test/a.js:1:2)"]],
        'nested parentheses' => [['message' => 'boom', 'stack' => chromeStack('Error', ['new Foo (eval at bar (eval at baz ('.CLIENT_ERROR_APP_JS.':1:2)), <anonymous>:1:1)', 'a ((((b)))) (((('])]],
        'no newline' => [['message' => 'boom', 'stack' => 'renderList@'.CLIENT_ERROR_APP_JS.':1:2 at f ('.CLIENT_ERROR_APP_JS.':3:4)']],
        'ten thousand lines' => [['message' => 'boom', 'stack' => str_repeat("    at f (".CLIENT_ERROR_APP_JS.":1:2)\n", 10000)]],
        'a malformed url' => [['message' => 'boom', 'stack' => '    at f (https://:80:1:2)', 'source' => 'http:///x']],
    ]);

    it('reads the url inside nested eval parentheses', function () {
        $error = ['message' => 'boom', 'stack' => chromeStack('Error', ['new Foo (eval at bar (https://www.googletagmanager.com/gtm.js:1:2), <anonymous>:1:1)'])];

        expect(classifyClient($error)['error_class'])->toBe('third_party');
    });

    it('ignores lines it cannot parse', function () {
        $error = ['message' => 'boom', 'type' => 'Error', 'stack' => "Error: user@example.test said no\n\nsomething odd\n    at renderList (".CLIENT_ERROR_APP_JS.':1:2)'];
        $clean = ['message' => 'boom', 'type' => 'Error', 'stack' => '    at renderList ('.CLIENT_ERROR_APP_JS.':9:9)'];

        expect(classifyClient($error)['fingerprint'])->toBe(classifyClient($clean)['fingerprint']);
    });

    it('stays quick on a stack built to make regular expressions backtrack', function () {
        $started = microtime(true);

        classifyClient(['message' => str_repeat('1', 500), 'stack' => str_repeat(str_repeat('a ', 1000)."\n", 100)]);

        expect(microtime(true) - $started)->toBeLessThan(60.0);
    });
});
