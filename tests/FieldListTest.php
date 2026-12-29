<?php

use DevtimeLtd\LaravelObservabilityLog\Support\EnforceFieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;

function fieldListChannel(string $name, array $extra = []): void
{
    config(['logging.channels.'.$name => array_merge([
        'driver' => 'monolog',
        'handler' => TestHandler::class,
    ], $extra)]);
}

function fieldListHandler(string $name): TestHandler
{
    return app('log')->channel($name)->getLogger()->getHandlers()[0];
}

beforeEach(function () {
    Context::flush();
});

describe('filter', function () {
    it('returns the entry untouched when nothing is configured', function () {
        $entry = ['anything' => 'goes', 'nested' => ['deep' => true]];

        expect(FieldList::filter('http.request', $entry))->toBe($entry);
    });

    it('keeps only the always-allowed set for a message with no list', function () {
        config(['observability-log.fields.enforce' => true]);

        $entry = FieldList::filter('flow.send', [
            'trace_id' => 't',
            'span_id' => 's',
            'service.name' => 'shop',
            'alert' => true,
            'email' => 'a@example.com',
        ]);

        expect($entry)->toBe(['trace_id' => 't', 'span_id' => 's', 'service.name' => 'shop', 'alert' => true]);
    });

    it('adds the configured always list to every message', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.always' => ['tenant'],
        ]);

        expect(FieldList::filter('flow.send', ['tenant' => 'a', 'other' => 'b']))->toBe(['tenant' => 'a']);
    });

    it('reads the always list in either naming, as it reads lines and add', function (string $setting, string $kind, string $listed, array $line, array $expected) {
        config([
            'observability-log.naming' => 'otel',
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => [$kind => []],
            'observability-log.fields.'.$setting => $setting === 'always' ? [$listed] : [$kind => [$listed]],
        ]);

        expect(Pipeline::process($kind, $kind, $line))->toBe($expected);
    })->with(['always', 'lines', 'add'])->with([
        'older name' => ['http.request', 'user_id', ['user_id' => 7, 'method' => 'GET'], ['user.id' => 7]],
        'newer name' => ['http.request', 'user.id', ['user_id' => 7, 'method' => 'GET'], ['user.id' => 7]],
        'nested older name' => ['job.attempt', 'exception.class', ['exception' => ['class' => 'E', 'message' => 'm']], ['exception.type' => 'E']],
        'field renamed on client.action' => ['client.action', 'event', ['kind' => 'action', 'action' => 'copy'], ['action' => 'copy']],
    ]);

    it('uses the lines list for a message', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['flow.send' => ['flow', 'step']],
        ]);

        expect(FieldList::filter('flow.send', ['flow' => 1, 'step' => 2, 'email' => 'x']))
            ->toBe(['flow' => 1, 'step' => 2]);
    });

    it('lets lines replace the preset list for that message', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'standard',
            'observability-log.fields.lines' => ['http.request' => ['status']],
        ]);

        expect(FieldList::filter('http.request', ['status' => 200, 'method' => 'GET']))->toBe(['status' => 200]);
    });

    it('finds the preset list through the configured message of each kind', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'standard',
            'observability-log.requests.message' => 'request',
        ]);

        expect(FieldList::filter('request', ['method' => 'GET', 'email' => 'x']))->toBe(['method' => 'GET'])
            ->and(FieldList::filter('http.request', ['method' => 'GET']))->toBe([]);
    });

    it('allows a nested key with a dotted entry', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['exception.class', 'a.b.c']],
        ]);

        $entry = FieldList::filter('m', [
            'exception' => ['class' => 'E', 'message' => 'secret'],
            'a' => ['b' => ['c' => 1, 'd' => 2], 'e' => 3],
        ]);

        expect($entry)->toBe(['exception' => ['class' => 'E'], 'a' => ['b' => ['c' => 1]]]);
    });

    it('applies a dotted entry to every item of a list', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['previous.class']],
        ]);

        $entry = FieldList::filter('m', ['previous' => [
            ['class' => 'A', 'message' => 'x'],
            ['class' => 'B', 'message' => 'y'],
        ]]);

        expect($entry)->toBe(['previous' => [['class' => 'A'], ['class' => 'B']]]);
    });

    it('drops a scalar where only nested keys are listed', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['exception.class']],
        ]);

        expect(FieldList::filter('m', ['exception' => 'flat string']))->toBe([]);
    });

    it('keeps a scalar whole and restricts an array when both a bare and a dotted entry are listed', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['trace', 'trace.file']],
        ]);

        expect(FieldList::filter('m', ['trace' => '#0 main']))->toBe(['trace' => '#0 main'])
            ->and(FieldList::filter('m', ['trace' => [['file' => 'a.php', 'args' => ['secret']]]]))
            ->toBe(['trace' => [['file' => 'a.php']]]);
    });

    it('matches a literal top-level key that contains dots', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['http.route']],
        ]);

        expect(FieldList::filter('m', ['http.route' => '/users/{id}', 'http' => ['route' => 'x', 'other' => 'y']]))
            ->toBe(['http.route' => '/users/{id}', 'http' => ['route' => 'x']]);
    });

    it('throws an UnlistedField naming the message and the fields under throw', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.lines' => ['m' => ['a']],
        ]);

        try {
            FieldList::filter('m', ['a' => 1, 'b' => 2, 'c' => ['d' => 3]]);
            $this->fail('expected UnlistedField');
        } catch (UnlistedField $e) {
            expect($e->logMessage)->toBe('m')
                ->and($e->fields)->toBe(['b', 'c'])
                ->and($e->getMessage())->toBe('Fields not on the list for "m": b, c');
        }
    });

    it('drops the fields a package sensor knowingly emits without throwing', function () {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.preset' => 'standard',
        ]);

        expect(FieldList::filter('http.request', ['method' => 'GET', 'route_params' => ['id' => '1'], 'headers' => []]))
            ->toBe(['method' => 'GET']);

        expect(fn () => FieldList::filter('http.request', ['method' => 'GET', 'email' => 'x']))
            ->toThrow(UnlistedField::class);
    });
});

describe('never', function () {
    it('drops a never field at any depth whether or not enforce is on', function () {
        config(['observability-log.fields.never.fields' => ['due_month', 'baby.arrived']]);

        $entry = FieldList::filter('m', [
            'keep' => 1,
            'due_month' => '2027-03',
            'props' => ['due_month' => '2027-03', 'ok' => true],
            'baby' => ['arrived' => true, 'id' => 'x'],
            'list' => [['due_month' => 'x', 'n' => 1]],
        ]);

        expect($entry)->toBe([
            'keep' => 1,
            'props' => ['ok' => true],
            'baby' => ['id' => 'x'],
            'list' => [['n' => 1]],
        ]);
    });

    it('drops any string value matching a never pattern', function () {
        config(['observability-log.fields.never.values' => ['/week \d+/i']]);

        $entry = FieldList::filter('m', [
            'step' => 'intro',
            'label' => 'Week 12 email',
            'nested' => ['a' => 'week 3', 'b' => 'fine'],
            'tags' => ['ok', 'week 9'],
        ]);

        expect($entry)->toBe(['step' => 'intro', 'nested' => ['b' => 'fine'], 'tags' => ['ok']]);
    });

    it('throws a ForbiddenField that names the field but not the value', function () {
        config([
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never.values' => ['/week \d+/i'],
            'observability-log.fields.never.fields' => ['due_month'],
        ]);

        try {
            FieldList::filter('m', ['label' => 'Week 12 email', 'props' => ['due_month' => 'x']]);
            $this->fail('expected ForbiddenField');
        } catch (ForbiddenField $e) {
            expect($e->fields)->toBe(['label', 'props.due_month'])
                ->and($e->getMessage())->not->toContain('Week 12');
        }
    });

    it('throws on an invalid never pattern under throw', function () {
        config([
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never.values' => ['/unclosed('],
        ]);

        expect(fn () => FieldList::filter('m', ['a' => 'b']))->toThrow(InvalidArgumentException::class);
    });
});

describe('shapes', function () {
    beforeEach(function () {
        config(['observability-log.fields.shapes' => ['club_id' => '/\Aclub_[0-9a-z]{4}\z/']]);
    });

    it('keeps a value that matches its shape', function () {
        expect(FieldList::filter('m', ['club_id' => 'club_ab12']))->toBe(['club_id' => 'club_ab12']);
    });

    it('drops a value that does not match, with enforce off', function () {
        expect(FieldList::filter('m', ['club_id' => '2027-03', 'other' => 1]))->toBe(['other' => 1]);
    });

    it('drops a value that is not a string', function () {
        expect(FieldList::filter('m', ['club_id' => 1234]))->toBe([]);
    });

    it('throws an UnlistedField on a mismatch under throw', function () {
        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => FieldList::filter('m', ['club_id' => '2027-03']))
            ->toThrow(UnlistedField::class, 'club_id');
    });

    it('checks a nested path, in every item of a list', function () {
        config(['observability-log.fields.shapes' => ['club.id' => '/\Aclub_[0-9a-z]{4}\z/']]);

        expect(FieldList::filter('m', [
            'club' => ['id' => 'march-2027', 'size' => 3],
            'clubs' => [],
        ]))->toBe(['club' => ['size' => 3], 'clubs' => []]);

        config(['observability-log.fields.shapes' => ['clubs.id' => '/\Aclub_[0-9a-z]{4}\z/']]);

        expect(FieldList::filter('m', ['clubs' => [['id' => 'club_ab12'], ['id' => 'bad']]]))
            ->toBe(['clubs' => [['id' => 'club_ab12'], []]]);
    });

    it('checks the parts of an exception object as it checks the fields', function (string $shape, array $dropped, array $rules) {
        config(['observability-log.fields.shapes' => [$shape => '/\Aok\z/'], ...$rules]);

        $written = FieldList::filter('m', ['exception' => new RuntimeException('secret')])['exception'];

        expect(array_diff(['class', 'message', 'code', 'file', 'line', 'trace'], array_keys($written)))->toEqualCanonicalizing($dropped);
    })->with([
        ['exception.message', ['message']],
        ['message', ['message']],
        ['exception.type', ['class']],
        ['exception.class', ['class']],
        ['class', ['class']],
        ['exception.stacktrace', ['trace']],
        ['exception.trace', ['trace']],
        ['trace', ['trace']],
    ])->with([
        'enforce off' => [[]],
        'scope package' => [['observability-log.fields.enforce' => true, 'observability-log.fields.scope' => 'package']],
    ]);

    it('keeps the parts of an exception object that match', function () {
        config(['observability-log.fields.shapes' => [
            'exception.message' => '/\Aboom\z/',
            'exception.type' => '/Exception\z/',
            'exception.stacktrace' => '/\A(?:.+:\d+(?:\n|\z))+\z/',
        ]]);
        $exception = new RuntimeException('boom');

        $written = FieldList::filter('m', ['exception' => $exception])['exception'];

        expect($written['class'])->toBe(RuntimeException::class)
            ->and($written['message'])->toBe('boom')
            ->and($written['trace'])->toBeArray()->not->toBeEmpty();
    });

    it('drops a trace that holds more than text', function () {
        config(['observability-log.fields.shapes' => ['exception.stacktrace' => '/\A.*\z/s']]);

        expect(FieldList::filter('m', ['exception' => ['class' => 'E', 'trace' => ['a.php:1', ['args' => 'secret']]]]))
            ->toBe(['exception' => ['class' => 'E']]);
    });

    it('checks an exception object on the way to a JSON channel', function () {
        fieldListChannel('shaped');
        config(['observability-log.fields.shapes' => ['exception.message' => '/\Aok\z/']]);

        $logger = Log::channel('shaped');
        FieldList::guard($logger);
        $logger->error('hand.written', ['exception' => new RuntimeException('secret')]);

        $written = (new JsonFormatter(includeStacktraces: true))->format(fieldListHandler('shaped')->getRecords()[0]);

        expect($written)->toContain('RuntimeException')->not->toContain('secret');
    });

    it('applies to Context through the guard', function () {
        fieldListChannel('shaped');
        Context::add('club_id', 'march-2027');
        Context::add('flow', 'welcome');

        $logger = Log::channel('shaped');
        FieldList::guard($logger);
        $logger->info('hand.written');

        $record = fieldListHandler('shaped')->getRecords()[0];

        expect($record->extra)->toBe(['flow' => 'welcome']);
    });
});

describe('guard', function () {
    beforeEach(function () {
        fieldListChannel('guarded');
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['flow.send' => ['flow']],
        ]);
    });

    it('does nothing while no rule is on', function () {
        config(['observability-log.fields.enforce' => false]);

        FieldList::guard(Log::channel('guarded'));

        expect(fn () => fieldListHandler('guarded')->popProcessor())->toThrow(LogicException::class);
    });

    it('filters what Context appends to extra and what shareContext adds to context', function () {
        Context::add('trace_id', 'abc');
        Context::add('email', 'a@example.com');
        Log::shareContext(['tenant' => 'acme']);

        $logger = Log::channel('guarded');
        FieldList::guard($logger);
        $logger->info('flow.send', ['flow' => 'welcome', 'name' => 'Ann']);

        $record = fieldListHandler('guarded')->getRecords()[0];

        expect($record->context)->toBe(['flow' => 'welcome'])
            ->and($record->extra)->toBe(['trace_id' => 'abc']);
    });

    it('covers hand-written lines on the same channel', function () {
        FieldList::guard(Log::channel('guarded'));

        Log::channel('guarded')->warning('something.else', ['name' => 'Ann', 'trace_id' => 't']);

        expect(fieldListHandler('guarded')->getRecords()[0]->context)->toBe(['trace_id' => 't']);
    });

    it('throws under throw', function () {
        config(['observability-log.fields.unlisted' => 'throw']);
        Context::add('email', 'a@example.com');

        $logger = Log::channel('guarded');
        FieldList::guard($logger);

        expect(fn () => $logger->info('flow.send', ['flow' => 'x']))->toThrow(UnlistedField::class, 'email');
    });

    it('never throws on the package\'s own error lines and keeps only the always-allowed set', function () {
        config(['observability-log.fields.unlisted' => 'throw']);
        Context::add('trace_id', 'abc');
        Context::add('email', 'a@example.com');

        $logger = Log::channel('guarded');
        FieldList::guard($logger);
        $logger->error('[RequestSensor] boom', ['detail' => 'x']);

        $record = fieldListHandler('guarded')->getRecords()[0];

        expect($record->context)->toBe([])
            ->and($record->extra)->toBe(['trace_id' => 'abc']);
    });

    it('adds one processor per handler however often it runs', function () {
        $logger = Log::channel('guarded');
        FieldList::guard($logger);
        FieldList::guard($logger);
        FieldList::guard(Log::channel('guarded'));

        $handler = fieldListHandler('guarded');
        $handler->popProcessor();

        expect(fn () => $handler->popProcessor())->toThrow(LogicException::class);
    });

    it('tolerates loggers it cannot guard', function () {
        FieldList::guard(null);
        FieldList::guard(new stdClass);
        FieldList::guard(Mockery::mock());
        FieldList::guard(Mockery::mock(\Illuminate\Log\Logger::class));

        expect(true)->toBeTrue();
    });

    it('holds for an on-demand stack of two channels', function () {
        fieldListChannel('second');
        Context::add('email', 'a@example.com');
        Context::add('trace_id', 'abc');

        $stack = Log::stack(['guarded', 'second']);
        FieldList::guard($stack);
        $stack->info('flow.send', ['flow' => 'x', 'name' => 'Ann']);

        foreach (['guarded', 'second'] as $name) {
            $record = fieldListHandler($name)->getRecords()[0];

            expect($record->context)->toBe(['flow' => 'x'])
                ->and($record->extra)->toBe(['trace_id' => 'abc']);
        }
    });

    it('holds for a configured stack', function () {
        fieldListChannel('second');
        config(['logging.channels.both' => ['driver' => 'stack', 'channels' => ['guarded', 'second']]]);
        Context::add('email', 'a@example.com');

        $stack = Log::channel('both');
        FieldList::guard($stack);
        $stack->info('flow.send', ['flow' => 'x']);

        foreach (['guarded', 'second'] as $name) {
            expect(fieldListHandler($name)->getRecords()[0]->extra)->toBe([]);
        }
    });

    it('filters and still throws through a stack that ignores exceptions', function () {
        fieldListChannel('second');
        config(['logging.channels.both' => [
            'driver' => 'stack',
            'channels' => ['guarded', 'second'],
            'ignore_exceptions' => true,
        ]]);
        Context::add('email', 'a@example.com');

        $stack = Log::channel('both');
        FieldList::guard($stack);
        $stack->info('flow.send', ['flow' => 'x']);

        expect(fieldListHandler('second')->getRecords()[0]->extra)->toBe([]);

        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => $stack->info('flow.send', ['flow' => 'x']))->toThrow(UnlistedField::class);
    });

    it('drops an identity value that fails its slot', function () {
        config(['observability-log.identity.session_id' => '/\Asession_[a-z]{4}\z/']);
        Context::add('session_id', 'not-a-session');

        $logger = Log::channel('guarded');
        FieldList::guard($logger);
        $logger->info('flow.send');

        expect(fieldListHandler('guarded')->getRecords()[0]->extra)->toBe([]);
    });
});

describe('EnforceFieldList tap', function () {
    it('guards a channel the package does not write to', function () {
        fieldListChannel('tapped', ['tap' => [EnforceFieldList::class]]);
        config(['observability-log.fields.enforce' => true]);
        Context::add('email', 'a@example.com');

        Log::channel('tapped')->info('app.line', ['name' => 'Ann']);

        $record = fieldListHandler('tapped')->getRecords()[0];

        expect($record->context)->toBe([])
            ->and($record->extra)->toBe([]);
    });

    it('lets records through while no rule is on', function () {
        fieldListChannel('tapped', ['tap' => [EnforceFieldList::class]]);
        Context::add('email', 'a@example.com');

        Log::channel('tapped')->info('app.line', ['name' => 'Ann']);

        $record = fieldListHandler('tapped')->getRecords()[0];

        expect($record->context)->toBe(['name' => 'Ann'])
            ->and($record->extra)->toBe(['email' => 'a@example.com']);
    });
});
