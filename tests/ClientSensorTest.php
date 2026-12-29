<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\ObfuscateIp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

function browserRequest(array $server = []): Request
{
    return Request::create('/_observability', 'POST', [], [], [], array_merge([
        'HTTP_USER_AGENT' => 'Mozilla/5.0',
        'REMOTE_ADDR' => '203.0.113.9',
    ], $server));
}

/** Captures the single entry the sensor emits, or null when it emits none. */
function recordClient(array $payload, ?callable $before = null): ?array
{
    config(['observability-log.client.channel' => 'test-channel']);

    if ($before) {
        $before();
    }

    $captured = null;

    $channel = Mockery::mock();
    $channel->shouldReceive('log')->andReturnUsing(function ($level, $message, $context) use (&$captured) {
        $captured = compact('level', 'message', 'context');
    });

    Log::shouldReceive('channel')->with('test-channel')->andReturn($channel);

    ClientSensor::record(browserRequest(), $payload);

    return $captured;
}

describe('client logging', function () {
    beforeEach(function () {
        ClientSensor::using(null);
        ClientSensor::extend(null);
        ClientSensor::message(null);
    });

    it('emits nothing when no channel is configured', function () {
        config(['observability-log.client.channel' => null]);

        Log::shouldReceive('channel')->never();
        Log::shouldReceive('stack')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'error', 'message' => 'boom']);
    });

    it('logs an error at the failure level with the browser context', function () {
        $entry = recordClient([
            'kind' => 'error',
            'message' => 'boom',
            'type' => 'TypeError',
            'source' => 'https://example.test/app.js',
            'line' => 42,
            'col' => 7,
            'stack' => "at foo\nat bar",
            'url' => 'https://example.test/pricing?plan=pro',
            'referrer' => 'https://example.test/',
            'viewport' => ['w' => 1280, 'h' => 800],
            'page_id' => 'abc123',
            'trace_id' => 'trace-from-the-page',
        ]);

        expect($entry['level'])->toBe('error')
            ->and($entry['message'])->toBe('client.error')
            ->and($entry['context']['kind'])->toBe('error')
            ->and($entry['context']['error_message'])->toBe('boom')
            ->and($entry['context']['error_type'])->toBe('TypeError')
            ->and($entry['context']['line'])->toBe(42)
            ->and($entry['context']['handled'])->toBeFalse()
            ->and($entry['context']['host'])->toBe('example.test')
            ->and($entry['context']['path'])->toBe('/pricing')
            ->and($entry['context']['viewport'])->toBe('1280x800')
            ->and($entry['context']['page_id'])->toBe('abc123')
            ->and($entry['context']['user_agent'])->toBe('Mozilla/5.0')
            ->and($entry['context']['ip'])->toBe('203.0.113.9');
    });

    it('prefers the trace id of the page over the beacon request', function () {
        config(['observability-log.trace_id' => ['X-Trace-Id']]);

        $entry = recordClient([
            'kind' => 'error',
            'message' => 'boom',
            'trace_id' => 'trace-from-the-page',
        ]);

        expect($entry['context']['trace_id'])->toBe('trace-from-the-page');
    });

    it('falls back to the beacon request trace id', function () {
        $entry = recordClient(['kind' => 'error', 'message' => 'boom'], function () {
            config(['observability-log.trace_id' => fn () => 'trace-from-the-beacon']);
        });

        expect($entry['context']['trace_id'])->toBe('trace-from-the-beacon');
    });

    it('logs a vital at the routine level with a rating', function () {
        $entry = recordClient(['kind' => 'vital', 'name' => 'LCP', 'value' => 4200]);

        expect($entry['level'])->toBe('info')
            ->and($entry['message'])->toBe('client.vital')
            ->and($entry['context']['vital'])->toBe('LCP')
            ->and($entry['context']['value'])->toBe(4200.0)
            ->and($entry['context']['rating'])->toBeNull();
    });

    it('keeps a rating the browser sent when it is one we know', function () {
        $entry = recordClient(['kind' => 'vital', 'name' => 'CLS', 'value' => 0.04, 'rating' => 'good']);

        expect($entry['context']['rating'])->toBe('good');
    });

    it('drops a vital it does not recognise', function () {
        Log::shouldReceive('channel')->never();
        config(['observability-log.client.channel' => 'test-channel']);

        ClientSensor::record(browserRequest(), ['kind' => 'vital', 'name' => 'MADE_UP', 'value' => 1]);
    });

    it('drops a vital with a non-numeric value', function () {
        Log::shouldReceive('channel')->never();
        config(['observability-log.client.channel' => 'test-channel']);

        ClientSensor::record(browserRequest(), ['kind' => 'vital', 'name' => 'LCP', 'value' => 'fast']);
    });

    it('logs an allowlisted action', function () {
        $entry = recordClient(['kind' => 'action', 'name' => 'copy', 'props' => ['field' => 'countryCode']], function () {
            config(['observability-log.client.actions' => ['copy']]);
        });

        expect($entry['message'])->toBe('client.action')
            ->and($entry['context']['kind'])->toBe('action')
            ->and($entry['context']['action'])->toBe('copy')
            ->and($entry['context']['props'])->toBe(['field' => 'countryCode']);
    });

    it('drops an action that is not on the allowlist', function () {
        config([
            'observability-log.client.channel' => 'test-channel',
            'observability-log.client.actions' => ['copy'],
        ]);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'action', 'name' => 'not-allowed']);
    });

    it('accepts no actions when the allowlist is empty', function () {
        config([
            'observability-log.client.channel' => 'test-channel',
            'observability-log.client.actions' => [],
        ]);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'action', 'name' => 'copy']);
    });

    it('does not collect pageviews by default', function () {
        config(['observability-log.client.channel' => 'test-channel']);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'pageview', 'to' => 'https://example.test/']);
    });

    it('logs a pageview once the kind is switched on', function () {
        $entry = recordClient(['kind' => 'pageview', 'from' => '/a', 'to' => '/b', 'nav_type' => 'spa'], function () {
            config(['observability-log.client.collect' => ['pageview']]);
        });

        expect($entry['message'])->toBe('client.pageview')
            ->and($entry['context']['from'])->toBe('/a')
            ->and($entry['context']['to'])->toBe('/b')
            ->and($entry['context']['nav_type'])->toBe('spa');
    });

    it('drops a kind the app does not collect', function () {
        config([
            'observability-log.client.channel' => 'test-channel',
            'observability-log.client.collect' => ['error'],
        ]);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'vital', 'name' => 'LCP', 'value' => 1]);
    });

    it('drops a payload that is not an array', function () {
        config(['observability-log.client.channel' => 'test-channel']);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), 'kind=error');
    });

    it('drops an error with no message', function () {
        config(['observability-log.client.channel' => 'test-channel']);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'error', 'stack' => 'at foo']);
    });

    it('caps the stack at the configured byte length', function () {
        $entry = recordClient([
            'kind' => 'error',
            'message' => 'boom',
            'stack' => str_repeat('x', 5000),
        ], function () {
            config(['observability-log.client.stack_max_bytes' => 100]);
        });

        expect(strlen($entry['context']['stack']))->toBe(100);
    });

    describe('an error under the strict preset', function () {
        beforeEach(function () {
            config(['observability-log.fields.enforce' => true, 'observability-log.fields.preset' => 'strict']);
        });

        it('leaves out the source and keeps only the frames of the stack', function (string $stack, ?string $expected) {
            $entry = recordClient([
                'kind' => 'error',
                'message' => 'Bad patient Jane',
                'source' => 'https://app.test/patients/42?token=secret',
                'stack' => $stack,
            ]);

            expect($entry['context'])->toHaveKey('stack', $expected)
                ->and($entry['context'])->not->toHaveKey('source')
                ->and($entry['context'])->not->toHaveKey('error_message');
        })->with([
            'Chrome' => [
                <<<'STACK'
                TypeError: Bad patient Jane
                    at save (https://app.test/build/assets/app.js?v=secret#top:10:5)
                    at Object.load [as run] (http://app.test:8080/js/vendor.js:2:33)
                    at async Promise.all (index 0)
                    at new Patient (https://app.test/js/a.js:1:2)
                    at Array.map (<anonymous>)
                    at https://app.test/patients/42?next=/a/b:3:4
                STACK,
                <<<'STACK'
                    at save (app.js:10:5)
                    at Object.load [as run] (vendor.js:2:33)
                    at async Promise.all (index 0)
                    at new Patient (a.js:1:2)
                    at Array.map (<anonymous>)
                    at inline:3:4
                STACK,
            ],
            'Firefox and Safari' => [
                <<<'STACK'
                save@https://app.test/build/app.js?v=secret:10:5
                async*load/<@https://app.test/js/vendor.js:2:33
                @https://app.test/js/a.js:1:2
                map@[native code]
                global code@https://app.test/patients/42?token=secret:3:4
                https://app.test/js/b.js:5:6
                STACK,
                <<<'STACK'
                save@app.js:10:5
                load/<@vendor.js:2:33
                @a.js:1:2
                map@[native code]
                global code@inline:3:4
                b.js:5:6
                STACK,
            ],
            'a message of several lines' => [
                "Error: Bad patient\n  at the desk of Jane Doe (ward 3)\nJane Doe@https://app.test/x.js:1:2\nat ward/jane:10:30\njane@example.com:1:2\n    at f (https://app.test/a.js:1:2)",
                '    at f (a.js:1:2)',
            ],
            'frames it cannot read' => [
                "Error: x\n    at f (https://app.test/patients/jane\n    at eval (eval at g (https://app.test/patients/42:1:2), <anonymous>:1:1)\n    at h (data:text/javascript,secret/jane:1:2)",
                null,
            ],
            'an address with no file name' => [
                "Error: x\n    at f (https://user:secret@app.test:1:2)\n    at g (https://app.test/patients/?q=1:3:4)",
                "    at f (inline:1:2)\n    at g (inline:3:4)",
            ],
            'each kind of script file' => [
                implode("\n", array_map(fn (string $end) => "at https://app.test/js/a.{$end}:1:2", ['js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue', 'svelte', 'JS'])),
                implode("\n", array_map(fn (string $end) => "    at a.{$end}:1:2", ['js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue', 'svelte', 'JS'])),
            ],
            'a page, whatever its path ends in' => [
                "at f (https://app.test/patients/jane-doe:1:2)\nat f (https://app.test/patients/jane.doe:1:2)\nat f (https://app.test/patients/js:1:2)\nat f (https://app.test/jane.js.html:1:2)\nf@https://app.test/patients/jane-doe:3:4\nhttps://app.test/patients/jane-doe:5:6",
                "    at f (inline:1:2)\n    at f (inline:1:2)\n    at f (inline:1:2)\n    at f (inline:1:2)\nf@inline:3:4\ninline:5:6",
            ],
            'separators that are encoded or backslashes' => [
                "Error: x\n    at f (https://app.test/patients%2Fjane%2Fa.js:1:2)\n    at g (file:///C:\\Users\\jane\\b.js:3:4)",
                "    at f (a.js:1:2)\n    at g (b.js:3:4)",
            ],
            'only a message' => ['Bad patient Jane', null],
        ]);

        it('keeps a type only when it is a class name, and a viewport only when it is a size', function (string $sent, bool $isKept, string $naming) {
            config(['observability-log.naming' => $naming]);

            $entry = recordClient(['kind' => 'error', 'message' => 'm', 'type' => $sent, 'viewport' => $isKept ? ['w' => 390, 'h' => 844] : $sent]);
            $type = $naming === 'otel' && $sent !== 'UnhandledRejection' ? 'exception.type' : 'error_type';

            expect(array_intersect_key($entry['context'], ['exception.type' => 1, 'error_type' => 1, 'viewport' => 1]))
                ->toEqual($isKept ? [$type => $sent, 'viewport' => '390x844'] : []);
        })->with([
            ['TypeError', true], ['_Private$1', true], ['$x', true], ['My.Errors.NotFound', true], [str_repeat('a', 100), true], ['UnhandledRejection', true],
            ['Patient Jane Doe', false], ['jane@example.com', false], ['1Error', false], ["TypeError\nJane", false], ['Jané', false], [str_repeat('a', 101), false], ['390x', false],
        ])->with(['otel', 'legacy']);

        it('keeps the page and trace ids only in the form of an id', function (string $field, mixed $sent, bool $isKept) {
            $entry = recordClient([$field => $sent, 'kind' => 'vital', 'name' => 'LCP', 'value' => 1])['context'];

            expect($entry[$field] ?? null)->toBe($isKept ? $sent : null)
                ->and(array_key_exists($field, $entry))->toBe($isKept);
        })->with([
            ['page_id', 'k3x9-Za_1', true],
            ['page_id', str_repeat('a', 64), true],
            ['page_id', 'free text Jane', false],
            ['page_id', 'jane@example.com', false],
            ['page_id', "abc\nJane", false],
            ['trace_id', '4bf92f3577b34da6a3ce929d0e0e4736', true],
            ['trace_id', '4bf92f35-77b3-4da6-a3ce-929d0e0e4736', true],
            ['trace_id', '01HZXK5V7Q8Y9ABCDEFGHJKMNP', true],
            ['trace_id', str_repeat('a', 128), true],
            ['trace_id', 'free text Jane', false],
            ['trace_id', 'jane@example.com', false],
            ['trace_id', "abc\nJane", false],
        ]);

        it('keeps only a trace id of the W3C form while the package mints them', function (string $sent, bool $isKept) {
            config(['observability-log.trace.mint' => true]);

            $traceId = recordClient(['kind' => 'vital', 'name' => 'LCP', 'value' => 1, 'trace_id' => $sent])['context']['trace_id'];

            expect($traceId === $sent)->toBe($isKept)
                ->and($traceId)->toMatch('/\A(?!0{32})[0-9a-f]{32}\z/');
        })->with([
            ['4bf92f3577b34da6a3ce929d0e0e4736', true],
            ['4bf92f35-77b3-4da6-a3ce-929d0e0e4736', false],
            ['4BF92F3577B34DA6A3CE929D0E0E4736', false],
            [str_repeat('0', 32), false],
            ['4bf92f3577b34da6a3ce929d0e0e47361', false],
            ['free text Jane', false],
        ]);

        it('refuses a trace id of another form from a hook while the package mints them', function () {
            config(['observability-log.trace.mint' => true]);
            ClientSensor::extend(fn ($request, $kind, $entry) => ['trace_id' => '4bf92f35-77b3-4da6-a3ce-929d0e0e4736'] + $entry);

            expect(recordClient(['kind' => 'vital', 'name' => 'LCP', 'value' => 1])['context']['trace_id'])->toMatch('/\A[0-9a-f]{32}\z/');
        });

        it('holds fields a hook wrote under their OpenTelemetry names', function () {
            config(['observability-log.naming' => 'otel']);

            $entry = recordClient(['kind' => 'error', 'message' => 'boom'], fn () => ClientSensor::using(fn () => [
                'kind' => 'error',
                'exception.type' => 'Jane Doe',
                'exception.stacktrace' => "Jane\n    at f (https://app.test/p/a.js:1:2)",
            ]));

            expect($entry['context'])->toBe(['kind' => 'error', 'exception.stacktrace' => '    at f (a.js:1:2)']);
        });

        it('rewrites a stack a hook put on the entry', function (Closure $hook) {
            $entry = recordClient(['kind' => 'error', 'message' => 'boom'], $hook);

            expect($entry['context']['stack'])->toBe('    at f (a.js:1:2)');
        })->with([
            'using' => [fn () => ClientSensor::using(fn () => ['kind' => 'error', 'stack' => "Jane\n    at f (https://app.test/p/a.js:1:2)"])],
            'extend' => [fn () => ClientSensor::extend(fn ($request, $kind, $entry) => ['stack' => "Jane\n    at f (https://app.test/p/a.js:1:2)"] + $entry)],
        ]);
    });

    it('keeps any type, viewport and id outside the strict preset', function () {
        config(['observability-log.fields.preset' => 'standard', 'observability-log.fields.enforce' => true]);

        expect(recordClient(['kind' => 'error', 'message' => 'm', 'type' => 'Odd type', 'viewport' => 'odd', 'page_id' => 'an id', 'trace_id' => 'an id'])['context'])
            ->toMatchArray(['error_type' => 'Odd type', 'viewport' => 'odd', 'page_id' => 'an id', 'trace_id' => 'an id']);
    });

    it('keeps the source and the whole stack outside the strict preset', function (array $config) {
        config($config);
        $stack = "TypeError: boom\n    at f (https://app.test/patients/42?a=1:1:2)";

        $entry = recordClient(['kind' => 'error', 'message' => 'boom', 'source' => 'https://app.test/a.js?v=1', 'stack' => $stack]);

        expect($entry['context']['stack'])->toBe($stack)
            ->and($entry['context']['source'])->toBe('https://app.test/a.js?v=1');
    })->with([
        'no field list' => [[]],
        'strict named, not enforced' => [['observability-log.fields.preset' => 'strict', 'observability-log.fields.enforce' => false]],
        'standard' => [['observability-log.fields.preset' => 'standard', 'observability-log.fields.enforce' => true]],
    ]);

    it('caps the number and length of action props', function () {
        $props = ['long' => str_repeat('y', 400)];
        for ($i = 0; $i < 20; $i++) {
            $props['k'.$i] = $i;
        }

        $entry = recordClient(['kind' => 'action', 'name' => 'copy', 'props' => $props], function () {
            config([
                'observability-log.client.actions' => ['copy'],
                'observability-log.client.max_props' => 3,
                'observability-log.client.prop_max_length' => 10,
            ]);
        });

        expect($entry['context']['props'])->toHaveCount(3)
            ->and(strlen($entry['context']['props']['long']))->toBe(10);
    });

    it('drops props that are not scalar', function () {
        $entry = recordClient([
            'kind' => 'action',
            'name' => 'copy',
            'props' => ['nested' => ['a' => 1], 'ok' => 'yes'],
        ], function () {
            config(['observability-log.client.actions' => ['copy']]);
        });

        expect($entry['context']['props'])->toBe(['ok' => 'yes']);
    });

    it('drops routine kinds when the app asks for failures only', function () {
        config([
            'observability-log.client.channel' => 'test-channel',
            'observability-log.client.failures_only' => true,
            'observability-log.client.actions' => ['copy'],
        ]);

        Log::shouldReceive('channel')->never();

        ClientSensor::record(browserRequest(), ['kind' => 'action', 'name' => 'copy']);
        ClientSensor::record(browserRequest(), ['kind' => 'vital', 'name' => 'LCP', 'value' => 1]);
    });

    it('still logs errors when the app asks for failures only', function () {
        $entry = recordClient(['kind' => 'error', 'message' => 'boom'], function () {
            config(['observability-log.client.failures_only' => true]);
        });

        expect($entry['context']['error_message'])->toBe('boom');
    });

    it('drops props whose key or value is only whitespace', function () {
        $entry = recordClient([
            'kind' => 'action',
            'name' => 'copy',
            'props' => ['  ' => 'value', 'blank' => '   ', 'ok' => 'yes'],
        ], function () {
            config(['observability-log.client.actions' => ['copy']]);
        });

        expect($entry['context']['props'])->toBe(['ok' => 'yes']);
    });

    it('masks the ip with the configured obfuscator', function () {
        $entry = recordClient(['kind' => 'error', 'message' => 'boom'], function () {
            config(['observability-log.client.obfuscate_ip' => [ObfuscateIp::class, 'levelOne']]);
        });

        expect($entry['context']['ip'])->toBe('203.0.113.0');
    });

    it('uses the configured message for a kind', function () {
        $entry = recordClient(['kind' => 'error', 'message' => 'boom'], function () {
            config(['observability-log.client.messages.error' => 'browser.error']);
        });

        expect($entry['message'])->toBe('browser.error');
    });

    it('lets message() override every kind', function () {
        ClientSensor::message(fn (string $kind) => 'client.'.strtoupper($kind));

        $entry = recordClient(['kind' => 'error', 'message' => 'boom']);

        expect($entry['message'])->toBe('client.ERROR');
    });

    it('lets extend() add fields', function () {
        ClientSensor::extend(function ($request, $kind, $entry) {
            $entry['tenant'] = 'acme';

            return $entry;
        });

        $entry = recordClient(['kind' => 'error', 'message' => 'boom']);

        expect($entry['context']['tenant'])->toBe('acme');
    });

    it('lets using() replace the entry', function () {
        ClientSensor::using(fn ($request, $kind, $raw) => ['kind' => $kind, 'only' => 'this']);

        $entry = recordClient(['kind' => 'error', 'message' => 'boom']);

        expect($entry['context'])->toBe(['kind' => 'error', 'only' => 'this']);
    });

    it('falls back to the default entry when using() throws', function () {
        ClientSensor::using(function () {
            throw new RuntimeException('nope');
        });

        Log::shouldReceive('error')->once();

        $entry = recordClient(['kind' => 'error', 'message' => 'boom']);

        expect($entry['context']['error_message'])->toBe('boom');
    });
});
