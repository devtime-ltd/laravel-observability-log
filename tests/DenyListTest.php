<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyList;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Deny\InvalidDenyList;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

class ProjectSecrets extends CommonSecrets
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function fields(): array
    {
        return [...parent::fields(), 'due_date'];
    }

    public function lines(): array
    {
        return ['http.request' => ['query_string'], 'flow.*' => ['step']];
    }
}

beforeEach(function () {
    Context::flush();
    DenyRules::flush();
    ProjectSecrets::$built = 0;
});

describe('classes', function () {
    it('ships with no class switched on', function () {
        expect(config('observability-log.fields.never'))->toBe([
            'use' => [], 'fields' => [], 'values' => [], 'values_except' => [], 'query_parameters' => [], 'lines' => [],
        ])->and(FieldList::active())->toBeFalse();
    });

    it('merges a class with the project\'s own entries', function () {
        config(['observability-log.fields.never' => [
            'use' => [CommonSecrets::class],
            'fields' => ['email'],
            'values' => ['/week \d+/'],
        ]]);

        expect(FieldList::filter('m', [
            'email' => 'a@example.com',
            'label' => 'week 12',
            'nested' => ['password' => 'x', 'ok' => 1],
            'note' => 'Bearer abcdefghijklmnop1234',
            'kept' => 'fine',
        ]))->toBe(['nested' => ['ok' => 1], 'kept' => 'fine']);
    });

    it('lets a project extend the shipped list', function () {
        config(['observability-log.fields.never.use' => [ProjectSecrets::class]]);

        expect(FieldList::filter('m', ['due_date' => '2027-05-14', 'token' => 'x', 'ok' => 1]))->toBe(['ok' => 1]);
    });

    it('throws a ForbiddenField under throw', function () {
        config(['observability-log.fields.never.use' => [CommonSecrets::class], 'observability-log.fields.unlisted' => 'throw']);

        expect(fn () => FieldList::filter('m', ['user' => ['api_key' => 'x']]))->toThrow(ForbiddenField::class, 'user.api_key');
    });

    it('applies to hand-written lines and to Context', function () {
        config([
            'logging.channels.denied' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'observability-log.channel' => 'denied',
            'observability-log.fields.never.use' => [CommonSecrets::class],
        ]);
        Context::add('token', 'x');
        FieldList::guardChannels();

        Log::channel('denied')->info('hand.written', ['secret' => 'x', 'ok' => 1]);

        $record = Log::channel('denied')->getLogger()->getHandlers()[0]->getRecords()[0];
        expect($record->context)->toBe(['ok' => 1])->and($record->extra)->toBe([]);
    });

    it('refuses a class it cannot use, at boot', function (mixed $use, string $message, bool $enforce) {
        config(['observability-log.fields.never.use' => $use, 'observability-log.fields.enforce' => $enforce]);

        expect(fn () => (new ObservabilityLogServiceProvider($this->app))->boot())->toThrow(InvalidDenyList::class, $message)
            ->and(fn () => FieldList::filter('m', ['a' => 1]))->toThrow(InvalidDenyList::class, $message);
    })->with([
        'missing' => [['App\\Nowhere'], 'does not exist'],
        'wrong type' => [[stdClass::class], 'does not implement'],
        'not a name' => [[42], 'must hold class names'],
        'not a list' => [CommonSecrets::class, 'must be a list'],
    ])->with(['enforce off' => false, 'enforce on' => true]);

    it('follows the config from one application to the next without a flush', function () {
        config(['observability-log.fields.never.use' => [CommonSecrets::class]]);
        FieldList::guardChannels();
        expect(FieldList::filter('m', ['token' => 'x', 'due_date' => 'y']))->toBe(['due_date' => 'y']);

        $first = $this->app;
        $this->refreshApplication();
        expect($this->app)->not->toBe($first)
            ->and(FieldList::filter('m', ['token' => 'x', 'due_date' => 'y']))->toBe(['token' => 'x', 'due_date' => 'y']);

        config(['observability-log.fields.never.use' => [ProjectSecrets::class]]);
        expect(FieldList::filter('m', ['token' => 'x', 'due_date' => 'y', 'ok' => 1]))->toBe(['ok' => 1]);
    });

    it('builds each class once until flushed', function () {
        config(['observability-log.fields.never.use' => [ProjectSecrets::class]]);

        FieldList::filter('m', ['a' => 1]);
        FieldList::filter('m', ['a' => 1]);
        expect(ProjectSecrets::$built)->toBe(1);

        DenyRules::flush();
        FieldList::filter('m', ['a' => 1]);
        expect(ProjectSecrets::$built)->toBe(2);
    });
});

describe('a field the package has already redacted', function () {
    beforeEach(function () {
        config([
            'logging.channels.redacted' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'observability-log.requests.channel' => 'redacted',
            'observability-log.capture_headers' => true,
            'observability-log.fields.never.use' => [CommonSecrets::class],
        ]);
        RequestSensor::using(null);
        RequestSensor::extend(null);
        RequestSensor::message(null);
        Route::middleware(RequestSensor::class)->get('/redacted', fn () => 'ok');
        $this->withoutExceptionHandling();
    });

    it('stays in the captured headers', function (string $unlisted) {
        config(['observability-log.fields.unlisted' => $unlisted]);

        $this->get('/redacted', ['Authorization' => 'Basic abc', 'Cookie' => 'a=b'])->assertOk();

        $headers = Log::channel('redacted')->getLogger()->getHandlers()[0]->getRecords()[0]->context['headers'];
        expect($headers['authorization'])->toBe('[redacted]')->and($headers['cookie'])->toBe('[redacted]');
    })->with(['drop', 'throw']);

    it('is a hit with any other value', function (mixed $value) {
        $entry = ['headers' => ['cookie' => $value, 'authorization' => '[redacted]']];

        expect(FieldList::filter('m', $entry))->toBe(['headers' => ['authorization' => '[redacted]']]);

        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => FieldList::filter('m', $entry))->toThrow(ForbiddenField::class, 'headers.cookie');
    })->with(['a=b', '[redacted] a=b', '[REDACTED]', '', 'a list' => [['[redacted]']]]);
});

describe('never.lines', function () {
    it('drops a field from one kind of line only', function (bool $enforce) {
        config([
            'observability-log.fields.enforce' => $enforce,
            'observability-log.fields.preset' => 'standard',
            'observability-log.fields.never.lines' => ['http.request' => ['query_string']],
        ]);

        $entry = ['method' => 'GET', 'query_string' => 'q=1'];

        expect(FieldList::filter('http.request', $entry))->toBe(['method' => 'GET'])
            ->and(FieldList::filter('http.outgoing', $entry))->toBe($entry);
    })->with(['enforce off' => false, 'enforce on' => true]);

    it('covers the same field under both namings', function (string $listed) {
        config([
            'observability-log.naming' => 'otel',
            'observability-log.fields.never.lines' => ['http.request' => [$listed]],
        ]);

        $entry = ['method' => 'GET', 'query_string' => 'q=1'];

        expect(Pipeline::process('http.request', 'http.request', $entry))->toBe(['http.request.method' => 'GET'])
            ->and(Pipeline::process('http.outgoing', 'http.outgoing', $entry))->toBe(['http.request.method' => 'GET', 'url.query' => 'q=1']);
    })->with(['query_string', 'url.query']);

    it('matches a name at any depth or a full path', function () {
        config(['observability-log.fields.never.lines' => ['flow.sent' => ['due', 'baby.name']]]);

        expect(FieldList::filter('flow.sent', ['name' => 'x', 'baby' => ['name' => 'y', 'id' => 1], 'list' => [['due' => 1, 'n' => 2]]]))
            ->toBe(['name' => 'x', 'baby' => ['id' => 1], 'list' => [['n' => 2]]]);
    });

    it('applies every key that matches, patterns included', function () {
        config(['observability-log.fields.never.lines' => ['job.*' => ['queue'], 'job.attempt' => ['class']]]);

        expect(FieldList::filter('job.attempt', ['class' => 'A', 'queue' => 'q', 'status' => 's']))->toBe(['status' => 's'])
            ->and(FieldList::filter('job.queued', ['class' => 'A', 'queue' => 'q']))->toBe(['class' => 'A']);
    });

    it('finds a package line by its kind when its message was changed', function () {
        config([
            'observability-log.requests.message' => 'web',
            'observability-log.fields.never.lines' => ['http.request' => ['ip']],
        ]);

        expect(FieldList::filter('web', ['ip' => 'x', 'method' => 'GET']))->toBe(['method' => 'GET'])
            ->and(Pipeline::process('http.request', 'set by message()', ['ip' => 'x', 'method' => 'GET']))->toBe(['method' => 'GET']);
    });

    it('takes the map from a class, beside the project\'s own', function () {
        config([
            'logging.channels.lines' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'observability-log.channel' => 'lines',
            'observability-log.fields.never.use' => [ProjectSecrets::class],
            'observability-log.fields.never.lines' => ['flow.sent' => ['size']],
        ]);

        ObservabilityLog::emit('flow.sent', ['step' => 1, 'size' => 2, 'flow' => 'f']);
        ObservabilityLog::emit('other', ['step' => 1, 'size' => 2]);

        $records = Log::channel('lines')->getLogger()->getHandlers()[0]->getRecords();
        expect($records[0]->context)->toBe(['flow' => 'f'])
            ->and($records[1]->context)->toBe(['step' => 1, 'size' => 2]);
    });

    it('throws under throw', function () {
        config([
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never.lines' => ['http.request' => ['query_string']],
        ]);

        expect(fn () => FieldList::filter('http.request', ['query_string' => 'q=1']))->toThrow(ForbiddenField::class, 'query_string')
            ->and(FieldList::filter('http.outgoing', ['query_string' => 'q=1']))->toBe(['query_string' => 'q=1']);
    });
});

describe('CommonSecrets', function () {
    beforeEach(fn () => config(['observability-log.fields.never.use' => [CommonSecrets::class]]));

    it('drops these field names', function (string $name) {
        expect(FieldList::filter('m', [$name => 'x', 'nested' => [$name => 'x']]))->toBe(['nested' => []]);
    })->with([
        'password', 'passwd', 'secret', 'token', '_token', 'api_key', 'apiKey', 'api-key', 'x-api-key', 'X-Api-Key', 'authorization',
        'Authorization', 'cookie', 'set-cookie', 'private_key', 'access_token', 'accessToken', 'refresh_token', 'client_secret',
        'password_confirmation', 'remember_token', 'user.password', 'stripe.secret_key', 'token.count',
    ]);

    it('keeps these field names', function (string $name) {
        expect(FieldList::filter('m', [$name => 'x']))->toBe([$name => 'x']);
    })->with([
        'token_count', 'tokens', 'secretary', 'passwordless', 'password_changed_at', 'cookie_banner', 'keyboard', 'key', 'code',
        'authorization_status', 'session_id',
    ]);

    it('names no field a line of the package carries', function () {
        $own = array_merge(FieldList::ALWAYS, ...array_values(Standard::emitted()));
        $names = array_map(fn (string $field) => last(explode('.', $field)), $own);

        expect(array_values(array_intersect($names, (new CommonSecrets)->fields())))->toBe([]);
    });

    it('drops these values', function (string $value) {
        expect(FieldList::filter('m', ['note' => $value, 'text' => 'before '.$value.' after']))->toBe([]);
    })->with([
        'bearer' => ['Bearer 12|abcdefghijklmnopqrstuvwxyz'],
        'encoded bearer' => ['x%20bearer%20abcdefghijklmnopqrst'],
        'private key' => ["-----BEGIN PRIVATE KEY-----\nMIIE"],
        'rsa key' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIE"],
        'pgp key' => ['-----BEGIN PGP PRIVATE KEY BLOCK-----'],
        'jwt' => ['eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0In0.c2lnbmF0dXJl'],
        'stripe' => ['sk_'.'live_abcdefghij1234567890'],
        'stripe webhook' => ['whsec_'.'abcdefghij1234567890'],
        'ai key' => ['sk-'.'ant-api03-abcdefghij1234567890'],
        'github' => ['ghp_'.str_repeat('a1', 18)],
        'github pat' => ['github_'.'pat_'.str_repeat('a1', 18)],
        'gitlab' => ['glpat-'.str_repeat('a1', 10)],
        'npm' => ['npm_'.str_repeat('a1', 18)],
        'slack' => ['xoxb-'.'123456789012-abcdef'],
        'google' => ['AIza'.str_repeat('a', 35)],
        'aws' => ['AKIA'.str_repeat('A1', 8)],
    ]);

    it('keeps these values', function (string $value) {
        expect(FieldList::filter('m', ['note' => $value]))->toBe(['note' => $value]);
    })->with([
        'Bearer token is missing', 'Bearer authentication failed', '-----BEGIN PUBLIC KEY-----', '-----BEGIN CERTIFICATE-----',
        'eyJhbGciOiJIUzI1NiJ9', 'the task_live_count is 3', 'npm_install', 'App\\Http\\Controllers\\TokenController', 'AKIA',
    ]);

    it('checks a 100 KB value quickly', function (string $unit) {
        $value = substr(str_repeat($unit, intdiv(102400, strlen($unit)) + 1), 0, 102400);
        $start = hrtime(true);

        expect(FieldList::filter('m', ['note' => $value]) === ['note' => $value])->toBeTrue()
            ->and((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0);
    })->with([
        'a', 'A', ' ', 'eyJ', '-eyJ', '-eyJaaaaaa', 'eyJaaaaaaaa.x', 'bearer ', 'bearer        ', '-----BEGIN ', '-----BEGIN A ', 'sk_live_', 'xoxb-a.', 'AKIA', '%20',
    ]);
});
