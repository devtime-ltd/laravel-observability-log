<?php

use DevtimeLtd\LaravelObservabilityLog\ClientScript;
use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Deny\InvalidDenyList;
use DevtimeLtd\LaravelObservabilityLog\Deny\QueryString;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Identity;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    Context::flush();
    DenyRules::flush();

    foreach ([RequestSensor::class, ClientSensor::class, ExceptionSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
    }

    config([
        'logging.channels.review' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.default' => 'review',
        'observability-log.channel' => 'review',
    ]);
});

afterEach(fn () => RequestSensor::message(null));

function reviewRecords(): array
{
    return Log::channel('review')->getLogger()->getHandlers()[0]->getRecords();
}

function reviewOutput(): string
{
    return implode('', array_map(fn ($record) => (new JsonFormatter)->format($record), reviewRecords()));
}

function reviewNever(array $never): void
{
    foreach ($never as $key => $value) {
        config(['observability-log.fields.never.'.$key => $value]);
    }

    FieldList::guardChannels();
}

function reviewThrower(string $blob): never
{
    throw new RuntimeException('x');
}

class ReviewDenyList extends CommonSecrets
{
    public static array $returns = [];

    public function fields(): array
    {
        return self::$returns['fields'] ?? [];
    }

    public function values(): array
    {
        return self::$returns['values'] ?? [];
    }

    public function queryParameters(): array
    {
        return self::$returns['queryParameters'] ?? [];
    }

    public function lines(): array
    {
        return self::$returns['lines'] ?? [];
    }
}

describe('internal reads', function () {
    it('never cuts a trace argument that a class pattern denies', function () {
        ini_set('zend.exception_ignore_args', '0');
        config(['observability-log.exceptions.trace_args' => true]);
        reviewNever(['use' => [CommonSecrets::class]]);

        try {
            reviewThrower(str_repeat('x', 180).' gh'.'p_'.str_repeat('A1b2', 9));
        } catch (RuntimeException $e) {
            app(ExceptionHandler::class)->report($e);
        }

        expect(reviewRecords()[0]->context['trace'][0]['args'])->toBe([])
            ->and(reviewOutput())->not->toContain('gh'.'p_');
    });

    it('masks bound values in the line a sensor writes about its own failure', function () {
        config(['observability-log.exceptions.mask_query_bindings' => true]);
        $request = Request::create('/u');
        $request->setRouteResolver(fn () => throw new QueryException('mysql', 'select * from users where email = ?', ['ann@example.com'], new PDOException('gone away')));

        (new RequestSensor)->handle($request, fn () => response('ok'));

        expect(reviewRecords()[0]->message)->toStartWith('[RequestSensor] gone away')->toContain('email = ?')
            ->and(reviewOutput())->not->toContain('ann@example.com');
    });
});

describe('browser error text', function () {
    beforeEach(function () {
        config(['observability-log.client.channel' => 'review', 'observability-log.client.collect' => ['error', 'action'], 'observability-log.client.actions' => ['copy']]);
    });

    it('blanks query parameters in the stack and the message', function (int $padding) {
        reviewNever(['query_parameters' => ['token']]);

        ClientSensor::record(Request::create('/x', 'POST'), [
            'kind' => 'error',
            'message' => 'Failed https://x.test/r?token=SECRET '.str_repeat('m', $padding),
            'stack' => 'at f (https://x.test/r?token=SECRET:1:2) '.str_repeat('s', $padding),
        ]);

        $line = reviewRecords()[0]->context;
        expect($line['error_message'])->toStartWith('Failed https://x.test/r?token=[redacted]')
            ->and($line['stack'])->toStartWith('at f (https://x.test/r?token=[redacted]')
            ->and(reviewOutput())->not->toContain('SECRET');
    })->with(['short' => 0, 'over the limits' => 5000]);

    it('blanks before the patterns read a long stack, so the stack survives', function () {
        reviewNever(['query_parameters' => ['token'], 'values' => ['/SECRET/']]);

        ClientSensor::record(Request::create('/x', 'POST'), ['kind' => 'error', 'message' => 'm', 'stack' => '?token=SECRET '.str_repeat('s', 5000)]);

        expect(strlen(reviewRecords()[0]->context['stack']))->toBe(4096);
    });

    it('drops a prop whose key a pattern denies, and throws under throw', function (string $key) {
        reviewNever(['values' => ['/@/']]);
        $payload = ['kind' => 'action', 'name' => 'copy', 'props' => [$key => 1, 'ok' => 2]];

        ClientSensor::record(Request::create('/x', 'POST'), $payload);
        expect(reviewRecords()[0]->context['props'])->toBe(['ok' => 2]);

        config(['observability-log.fields.unlisted' => 'throw']);
        expect(fn () => ClientSensor::record(Request::create('/x', 'POST'), $payload))->toThrow(ForbiddenField::class, 'props.(key)');
    })->with(['short' => 'a@b.c', 'over the limit' => str_repeat('k', 70).'a@b.c']);

    it('never splits a character at the body limit', function () {
        config(['observability-log.client.max_body_bytes' => 5]);
        reviewNever(['values' => ['/\Aé+\z/u']]);

        ClientSensor::record(Request::create('/x', 'POST'), ['kind' => 'action', 'name' => 'copy', 'props' => ['p' => str_repeat('é', 200)]]);

        expect(reviewRecords()[0]->context['props'])->toBe([]);

        config(['observability-log.fields.never.values' => ['/never/u'], 'observability-log.client.max_body_bytes' => 501]);
        ClientSensor::record(Request::create('/x', 'POST'), ['kind' => 'error', 'message' => str_repeat('é', 400)]);

        expect(reviewRecords()[1]->context['error_message'])->toBe(str_repeat('é', 250));
    });
});

describe('identity slots and Context', function () {
    beforeEach(function () {
        config(['observability-log.identity.session_id' => '/\A[A-Za-z0-9]{40}\z/']);
        $session = app('session.store');
        $request = Request::create('/');
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        $this->sessionId = $session->getId();
        Context::add('session_id', $this->sessionId);
    });

    it('keeps the Laravel session id out of the extra of a package line, and forgets it', function () {
        ObservabilityLog::emit('in.request');

        expect(reviewOutput())->not->toContain($this->sessionId)
            ->and(Context::has('session_id'))->toBeFalse();

        app()->instance('request', Request::create('/'));
        ObservabilityLog::emit('in.worker');

        expect(reviewOutput())->not->toContain($this->sessionId);
    });

    it('keeps it out of a hand-written line on a guarded channel', function (array $config) {
        config($config);
        FieldList::guardChannels();

        Log::channel('review')->info('hand.written', ['session_id' => $this->sessionId, 'ok' => 1, 'when' => $when = now()]);

        expect(reviewOutput())->not->toContain($this->sessionId)
            ->and(reviewRecords()[0]->context['ok'])->toBe(1);
    })->with([
        'no field rule' => [[]],
        'a deny rule' => [['observability-log.fields.never.fields' => ['other']]],
        'package scope' => [['observability-log.fields.enforce' => true, 'observability-log.fields.scope' => 'package']],
    ]);

    it('changes nothing else on a hand-written line when only a slot is on', function () {
        FieldList::guardChannels();
        $e = new RuntimeException('boom');

        Log::channel('review')->info('hand.written', ['exception' => $e]);

        expect(reviewRecords()[0]->context['exception'])->toBe($e);
    });

    it('never puts it in a job payload', function () {
        Context::add('other', 'kept');
        $payload = json_encode(Context::dehydrate());

        expect($payload)->not->toContain($this->sessionId)->toContain('other');
    });

    it('still puts a valid id in a job payload', function () {
        Identity::set(str_repeat('a', 40));

        expect(json_encode(Context::dehydrate()))->toContain(str_repeat('a', 40));
    });

    it('leaves a field of that name alone while the slot is off', function () {
        config(['observability-log.identity.session_id' => null]);

        ObservabilityLog::emit('flow.sent');

        expect(reviewRecords()[0]->extra)->toBe(['session_id' => $this->sessionId])
            ->and(json_encode(Context::dehydrate()))->toContain($this->sessionId);
    });
});

describe('denied parents under otel naming', function () {
    beforeEach(fn () => config(['observability-log.naming' => 'otel']));

    it('covers every flat name an exception becomes', function (array $never, string $kind) {
        reviewNever($never);

        $line = Pipeline::process($kind, $kind, [
            'status' => 'failed',
            'exception' => ['class' => 'X', 'message' => 'SECRET', 'file' => 'f', 'line' => 1, 'code' => 3, 'extra' => 'y'],
        ]);

        expect(array_values($line))->toBe(['failed']);
    })->with([
        'never.fields' => [['fields' => ['exception']]],
        'never.lines' => [['lines' => ['*' => ['exception']]]],
    ])->with(Naming::NESTED_EXCEPTION_KINDS);

    it('covers the exception code under each of its names', function (string $denied) {
        reviewNever(['fields' => [$denied]]);

        expect(Pipeline::process('job.attempt', 'job.attempt', ['exception' => ['class' => 'X', 'code' => 3]]))->toBe(['exception.type' => 'X']);
    })->with(['exception.code', 'php.exception.code', 'code']);

    it('covers every other field the naming renames', function (string $kind) {
        foreach (Naming::map($kind) as $legacy => $otel) {
            foreach ([$legacy, $otel] as $denied) {
                reviewNever(['fields' => [$denied]]);

                expect(Pipeline::process($kind, $kind, [$legacy => 'x']))->toBe([], $denied);
            }
        }
    })->with(['http.request', 'http.outgoing', 'error.exception']);

    it('covers the array form of a trace', function (string $denied) {
        reviewNever(['fields' => [$denied]]);

        expect(Pipeline::process('error.exception', 'error.exception', ['trace' => [['file' => 'f']]]))->toBe([]);
    })->with(['trace', 'exception.stacktrace']);

    it('covers a nested part of an exception under either name', function (string $legacy, string $otel) {
        foreach (['exception.'.$legacy, $otel] as $denied) {
            reviewNever(['fields' => [$denied]]);

            expect(Pipeline::process('job.attempt', 'job.attempt', ['exception' => [$legacy => 'x']]))->toBe([]);
        }
    })->with([['class', 'exception.type'], ['message', 'exception.message'], ['file', 'code.file.path'], ['line', 'code.line.number']]);
});

describe('a line whose message was overridden', function () {
    beforeEach(function () {
        Route::middleware(RequestSensor::class)->get('/zz', function () {
            Log::channel('review')->info('hand.written');

            return 'ok';
        });
        RequestSensor::message(fn () => 'GET /zz');
        Context::add('tenant', 'SECRET');
        reviewNever(['lines' => ['http.request' => ['tenant']]]);
    });

    it('still loses a denied Context field', function () {
        $this->get('/zz')->assertOk();

        expect(reviewRecords()[0]->extra)->toBe(['tenant' => 'SECRET'])
            ->and(reviewRecords()[1]->message)->toBe('GET /zz')
            ->and(reviewRecords()[1]->extra)->toBe([]);
    });

    it('forgets the kind even when the write throws', function () {
        expect(fn () => FieldList::writing('m', 'http.request', fn () => throw new RuntimeException('disk full')))->toThrow(RuntimeException::class)
            ->and(FieldList::writingKind('m'))->toBeNull();

        FieldList::writing('m', 'http.request', function () {
            FieldList::writing('inner', 'job.attempt', fn () => expect(FieldList::writingKind('inner'))->toBe('job.attempt'));

            expect(FieldList::writingKind('m'))->toBe('http.request')
                ->and(FieldList::writingKind('hand.written'))->toBeNull();
        });
    });

    it('throws from the test fake as a real channel would', function () {
        ObservabilityLog::fake();
        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => $this->withoutExceptionHandling()->get('/zz'))->toThrow(ForbiddenField::class, 'tenant');
    });
});

describe('a Throwable in a hand-written line', function () {
    it('is written as an array the rules have been applied to', function () {
        reviewNever(['query_parameters' => ['token'], 'fields' => ['file']]);
        config(['observability-log.outgoing_http.capture_query_string' => true]);
        $e = new RuntimeException('for https://x.test/?token=SECRET', 7);
        $trace = array_values(array_map(fn (array $frame) => $frame['file'].':'.$frame['line'], array_filter($e->getTrace(), fn (array $frame) => isset($frame['file']))));

        Log::channel('review')->error('boom', ['exception' => $e, 'deep' => ['list' => [$e]]]);

        $expected = ['class' => RuntimeException::class, 'message' => 'for https://x.test/?token=[redacted]', 'code' => 7, 'line' => $e->getLine(), 'trace' => $trace];
        expect($trace)->not->toBeEmpty();
        expect(reviewRecords()[0]->context)->toBe(['exception' => $expected, 'deep' => ['list' => [$expected]]]);
    });

    it('keeps its stack without arguments when Laravel reports it', function () {
        ini_set('zend.exception_ignore_args', '0');
        reviewNever(['fields' => ['other']]);

        try {
            reviewThrower('SECRET-ARGUMENT');
        } catch (RuntimeException $e) {
            app(ExceptionHandler::class)->report($e);
        }

        $line = collect(reviewRecords())->first(fn ($record) => isset($record->context['exception']));
        expect($line->context['exception']['trace'][0])->toStartWith(__FILE__.':')
            ->and($line->context['exception']['trace'])->each->toBeString()
            ->and(json_encode($line->context))->not->toContain('SECRET-ARGUMENT');
    });

    it('caps its trace at the frame limit', function (mixed $max, bool $capped) {
        config(['observability-log.exceptions.trace_args_max_frames' => $max]);
        reviewNever(['fields' => ['other']]);
        $e = new RuntimeException('x');

        $trace = FieldList::filter('m', ['e' => $e])['e']['trace'];

        expect(end($trace) === '... [truncated after 2 frames]')->toBe($capped)
            ->and(count($trace) <= 3)->toBe($capped);
    })->with(['two' => [2, true], 'off' => [null, false], 'zero' => [0, false]]);

    it('carries its previous chain, checked, to the configured depth', function (mixed $depth, int $expected) {
        config(['observability-log.exceptions.previous_max_depth' => $depth]);
        reviewNever(['values' => ['/@/'], 'query_parameters' => ['token']]);
        $e = new RuntimeException('fifth ?token=SECRET');

        foreach (['fourth a@b.c', 'third', 'second', 'first', 'top'] as $message) {
            $e = new LogicException($message, 0, $e);
        }

        $fields = FieldList::filter('m', ['e' => $e])['e'];
        $previous = $fields['previous'] ?? [];

        expect($previous)->toHaveCount($expected)
            ->and(array_key_exists('previous', $fields))->toBe($expected > 0)
            ->and(json_encode($fields))->not->toContain('SECRET')->not->toContain('a@b.c');

        foreach ($previous as $one) {
            expect($one)->toHaveKeys(['class', 'code', 'file', 'line', 'trace']);
        }
    })->with(['default' => [3, 3], 'unbounded' => [null, 5], 'none' => [0, 0], 'one' => [1, 1]]);

    it('loses a message a pattern denies, at any depth', function () {
        reviewNever(['values' => ['/@/']]);
        $context = ['exception' => new RuntimeException('user a@b.c')];

        for ($i = 0; $i < 20; $i++) {
            $context = ['n' => $context];
        }

        Log::channel('review')->error('boom', $context + ['exception' => new RuntimeException('user a@b.c')]);

        expect(serialize(reviewRecords()[0]->context))->not->toContain('a@b.c')
            ->and(reviewRecords()[0]->context['exception'])->toHaveKeys(['class', 'file', 'line']);
    });

    it('has its bound values masked', function () {
        config(['observability-log.exceptions.mask_query_bindings' => true]);
        reviewNever(['fields' => ['other']]);

        Log::channel('review')->error('boom', ['e' => new QueryException('mysql', 'select ?', ['ann@example.com'], new PDOException('gone'))]);

        expect(reviewRecords()[0]->context['e']['message'])->not->toContain('ann@example.com');
    });

    it('is dropped under enforce, with or without a deny rule', function (array $never) {
        config(['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['boom' => ['exception', 'ok']]]);
        reviewNever($never);

        Log::channel('review')->error('boom', ['exception' => new RuntimeException('x'), 'ok' => 1]);

        expect(reviewRecords()[0]->context)->toBe(['ok' => 1]);
    })->with(['no rule' => [[]], 'a rule' => [['fields' => ['other']]]]);

    it('is read on a line package scope leaves alone', function () {
        config(['observability-log.fields.enforce' => true, 'observability-log.fields.scope' => 'package']);
        reviewNever(['values' => ['/@/']]);

        Log::channel('review')->error('boom', ['exception' => new RuntimeException('a@b.c')]);

        expect(reviewRecords()[0]->context['exception'])->toHaveKey('class')->not->toHaveKey('message');
    });
});

describe('name matching', function () {
    it('ignores case, and reads a hyphen as an underscore', function (array $never) {
        reviewNever($never);

        expect(FieldList::filter('m', [
            'API_Key' => 1, 'api-key' => 1, 'user' => ['Api_KEY' => 1, 'ok' => 1], 'Baby' => ['Due-Date' => 1, 'id' => 1], 'due_date' => 1, 'api_key_count' => 1,
        ]))->toBe(['user' => ['ok' => 1], 'Baby' => ['id' => 1], 'due_date' => 1, 'api_key_count' => 1]);
    })->with([
        'never.fields' => [['fields' => ['Api-Key', 'baby.due_date']]],
        'never.lines' => [['lines' => ['m' => ['Api-Key', 'baby.due_date']]]],
    ]);

    it('finds the otel name of a field written in another case', function () {
        config(['observability-log.naming' => 'otel']);
        reviewNever(['fields' => ['Query-String']]);

        expect(Pipeline::process('http.request', 'http.request', ['query_string' => 'a=1']))->toBe([]);
    });

    it('covers the shipped list in any case', function (string $name) {
        reviewNever(['use' => [CommonSecrets::class]]);

        expect(FieldList::filter('m', [$name => 'x']))->toBe([]);
    })->with(['PASSWORD', 'DB_PASSWORD', 'APIKey', 'apiKEY', 'client-Secret', 'AccessToken', 'X-Csrf-Token']);
});

describe('a deny setting of the wrong shape', function () {
    it('stops the application booting', function (string $key, mixed $value, string $message) {
        config(['observability-log.fields.never.'.$key => $value]);

        expect(fn () => (new ObservabilityLogServiceProvider($this->app))->boot())->toThrow(InvalidDenyList::class, $message);
    })->with([
        ['fields', 'password', 'fields must be a list of strings, string given'],
        ['fields', '', 'fields must be a list of strings'],
        ['fields', ['password' => true], 'only non-empty strings, bool given'],
        ['fields', [null], 'only non-empty strings, null given'],
        ['fields', [''], 'only non-empty strings, an empty one given'],
        ['values', '/abc/', 'values must be a list of strings'],
        ['values', [1], 'values must hold only non-empty strings'],
        ['query_parameters', 'token', 'query_parameters must be a list of strings'],
        ['query_parameters', [['token']], 'query_parameters must hold only non-empty strings'],
        ['lines', 'http.request', 'lines must map line names'],
        ['lines', ['http.request'], 'lines must map line names'],
        ['lines', ['http.request' => 'query_string'], "lines['http.request'] must be a list of strings"],
        ['lines', ['http.request' => [false]], "lines['http.request'] must hold only non-empty strings"],
        ['use', CommonSecrets::class, 'use must be a list'],
    ]);

    it('stops the application booting when a class returns it', function (string $method, array $value) {
        ReviewDenyList::$returns = [$method => $value];
        config(['observability-log.fields.never.use' => [ReviewDenyList::class]]);

        expect(fn () => (new ObservabilityLogServiceProvider($this->app))->boot())->toThrow(InvalidDenyList::class, 'ReviewDenyList::'.$method.'()');
    })->with([
        ['fields', ['a' => 1]], ['values', [null]], ['queryParameters', ['']], ['lines', ['http.request' => 'ip']], ['lines', [['ip']]],
    ]);

    it('stops the application booting when never is not an array', function () {
        config(['observability-log.fields.never' => 'password']);

        expect(fn () => (new ObservabilityLogServiceProvider($this->app))->boot())->toThrow(InvalidDenyList::class, 'must be an array');
    });

    it('accepts an array whose keys have gaps', function () {
        $gaps = fn (string $kept) => array_filter([null, $kept, false, $kept]);
        ReviewDenyList::$returns = ['fields' => $gaps('from_class')];
        config(['observability-log.fields.never' => [
            'use' => array_filter([null, ReviewDenyList::class]),
            'fields' => $gaps('denied'),
            'values' => $gaps('/@/'),
            'query_parameters' => $gaps('token'),
            'lines' => ['m' => $gaps('step')],
        ]]);
        (new ObservabilityLogServiceProvider($this->app))->boot();

        expect(FieldList::filter('m', ['denied' => 1, 'from_class' => 1, 'by' => 'a@b.c', 'step' => 1, 'url' => '?token=x']))
            ->toBe(['url' => '?token=[redacted]']);
    });

    it('accepts null and an empty list', function () {
        config(['observability-log.fields.never' => ['use' => null, 'fields' => null, 'values' => [], 'lines' => null]]);
        (new ObservabilityLogServiceProvider($this->app))->boot();

        expect(FieldList::active())->toBeFalse();
    });
});

describe('array keys', function () {
    it('checks them against the value patterns at every depth', function () {
        reviewNever(['values' => ['/@/']]);
        $fields = ['a@b.c' => 1, 'by' => ['a@b.c' => 1, 'ok' => [['x@y.z' => 1, 'n' => 2]]], 'list' => ['fine']];

        expect(FieldList::filter('m', $fields))->toBe(['by' => ['ok' => [['n' => 2]]], 'list' => ['fine']]);

        config(['observability-log.fields.unlisted' => 'throw']);

        try {
            FieldList::filter('m', $fields);
            $this->fail('expected ForbiddenField');
        } catch (ForbiddenField $e) {
            expect($e->fields)->toBe(['(key)', 'by.(key)', 'by.ok.(key)'])
                ->and($e->getMessage())->not->toContain('@');
        }
    });

    it('matches none of the package\'s own keys with the shipped patterns', function () {
        reviewNever(['use' => [CommonSecrets::class]]);
        Route::middleware(RequestSensor::class)->get('/plain', fn () => 'ok');
        $this->get('/plain?a=1');

        expect(reviewRecords()[0]->context)->toHaveKeys(['method', 'url', 'query_string', 'status', 'duration_ms']);
    });
});

describe('encoded query parameters', function () {
    it('blanks them', function (string $url, string $expected) {
        $names = QueryString::names(['token']);

        expect(QueryString::blankUrl($url, $names))->toBe($expected)
            ->and(QueryString::blankText('see '.$url.' ok', $names))->toBe('see '.$expected.' ok')
            ->and(QueryString::blankUrl($expected, $names))->toBe($expected);
    })->with([
        'double-encoded redirect' => ['https://x.test/?a=%2Fcb%253Ftoken%253DSECRET', 'https://x.test/?a=%2Fcb%253Ftoken%253D[redacted]'],
        'encoded three times' => ['https://x.test/?a=%25252Fcb%25253ftoken%25253dSECRET', 'https://x.test/?a=%25252Fcb%25253ftoken%25253d[redacted]'],
        'encoded ampersand' => ['?a=1%252526token%25253DSECRET', '?a=1%252526token%25253D[redacted]'],
        'encoded question mark' => ['https://x.test/cb%3Ftoken=SECRET', 'https://x.test/cb%3Ftoken=[redacted]'],
        'double-encoded question mark' => ['https://x.test/cb%253Ftoken=SECRET', 'https://x.test/cb%253Ftoken=[redacted]'],
        'double-encoded name' => ['?%2574oken=SECRET', '?%2574oken=[redacted]'],
        'null byte' => ['?token%00x=SECRET', '?token%00x=[redacted]'],
        'null byte in brackets' => ['?token%00%5Ba%5D=SECRET', '?token%00%5Ba%5D=[redacted]'],
        'JSON ampersand' => ['?a=1\u0026token=SECRET', '?a=1\u0026token=[redacted]'],
        'JSON equals' => ['?token\u003dSECRET', '?token\u003d[redacted]'],
        'JSON ampersand in the value' => ['?token=SEC\u0026RET&b=1', '?token=[redacted]&b=1'],
        'plain path' => ['https://x.test/100%25/token/a%2Fb', 'https://x.test/100%25/token/a%2Fb'],
    ]);

    it('reads them in linear time', function (string $unit) {
        $names = QueryString::names(['token']);
        $text = '?'.str_repeat($unit, intdiv(102400, strlen($unit)));
        $start = hrtime(true);
        QueryString::blankText($text, $names);
        QueryString::blankUrl($text, $names);
        QueryString::blankUrl(substr($text, 1), $names);

        expect((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0);
    })->with(['%25', '25', '%', '%253D', '%253F', '%2525252525', '=%25', '%00=', '\\', '\u002', '[', '&', '=']);
});

describe('the page script', function () {
    it('carries no trace id a pattern denies, and never throws', function (int $limit, string $unlisted) {
        config([
            'observability-log.client.channel' => 'review',
            'observability-log.trace_id_max_length' => $limit,
            'observability-log.fields.unlisted' => $unlisted,
        ]);
        reviewNever(['values' => ['/acme-[0-9a-z]{20}/']]);
        request()->headers->set('X-Request-Id', 'acme-0123456789abcdefghij');

        expect(ClientScript::render())->toContain('"trace_id":null')->not->toContain('acme-')
            ->and(ClientScript::render(['trace_id' => 'acme-0123456789abcdefghij']))->toContain('"trace_id":null');

        request()->headers->set('X-Request-Id', 'fine');

        expect(ClientScript::render())->toContain('"trace_id":"fine"');
    })->with(['over the limit' => 16, 'under it' => 128])->with(['drop', 'throw']);
});

describe('an over-long trace id', function () {
    it('throws as a short one does', function (int $limit) {
        config(['observability-log.fields.unlisted' => 'throw', 'observability-log.trace_id_max_length' => $limit]);
        reviewNever(['values' => ['/acme-[0-9a-z]{20}/']]);
        $request = Request::create('/u');
        $request->headers->set('X-Request-Id', 'acme-0123456789abcdefghij');

        expect(fn () => (new RequestSensor)->handle($request, fn () => response('ok')))->toThrow(ForbiddenField::class, 'trace_id');
    })->with([16, 128]);
});

it('blanks the fields the documentation names', function () {
    reviewNever(['query_parameters' => ['token']]);
    $url = 'https://x.test/?token=SECRET';
    $documented = collect(file(dirname(__DIR__).'/README.md'))->first(fn (string $line) => str_contains($line, 'keeps the parameter and replaces its value'));
    $fields = ['url', 'url.full', 'query_string', 'url.query', 'referer', 'referrer', 'redirect_to', 'from', 'to', 'source', 'message', 'exception.message', 'error_message', 'stack'];

    foreach ($fields as $field) {
        expect(FieldList::filter('m', [$field => $url]))->toBe([$field => 'https://x.test/?token=[redacted]'], $field)
            ->and($documented)->toContain(chr(96).$field.chr(96));
    }

    $others = ['path' => $url, 'action' => $url, 'label' => $url];

    expect(FieldList::filter('m', $others))->toBe($others);
});
