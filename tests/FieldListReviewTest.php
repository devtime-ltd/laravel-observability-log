<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Strict;
use DevtimeLtd\LaravelObservabilityLog\Support\UnguardedHandler;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use JsonSerializable;
use LogicException;
use Monolog\Handler\Handler as MonologBaseHandler;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use RuntimeException;
use stdClass;
use Stringable;

class ReviewPlainHandler extends MonologBaseHandler
{
    /** @var list<LogRecord> */
    public static array $records = [];

    public function isHandling(LogRecord $record): bool
    {
        return true;
    }

    public function handle(LogRecord $record): bool
    {
        self::$records[] = $record;

        return true;
    }
}

class ReviewAddIpTap
{
    public function __invoke($logger): void
    {
        foreach ($logger->getHandlers() as $handler) {
            $handler->pushProcessor(fn (LogRecord $record) => $record->with(extra: [...$record->extra, 'client_ip' => '203.0.113.9']));
        }
    }
}

class ReviewMember extends Model
{
    protected $guarded = [];
}

class FieldListReviewTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('logging.channels.obs', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        $app['config']->set('logging.channels.plain', ['driver' => 'monolog', 'handler' => ReviewPlainHandler::class]);
        $app['config']->set('logging.channels.tapped', ['driver' => 'monolog', 'handler' => TestHandler::class, 'tap' => [ReviewAddIpTap::class]]);
        $app['config']->set('observability-log.channel', 'obs');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Context::flush();
        ExceptionSensor::using(null);
        ExceptionSensor::extend(null);
        ExceptionSensor::message(null);
        ReviewPlainHandler::$records = [];
    }

    /** @return list<LogRecord> */
    private function records(string $channel = 'obs'): array
    {
        return Log::channel($channel)->getLogger()->getHandlers()[0]->getRecords();
    }

    public function test_identity_fields_are_ordinary_fields_while_their_slot_is_off(): void
    {
        config(['observability-log.fields.enforce' => true]);
        Context::add('session_id', 'Xb3kq9LaravelSessionCookieValue');

        ObservabilityLog::emit('flow.sent', ['pseudonym_id' => 'jane.doe@example.com']);

        $record = $this->records()[0];
        $this->assertSame([], $record->context);
        $this->assertSame([], $record->extra);
    }

    public function test_an_identity_field_with_its_slot_off_throws_like_any_unlisted_field(): void
    {
        config(['observability-log.fields.enforce' => true, 'observability-log.fields.unlisted' => 'throw']);

        $this->expectException(UnlistedField::class);

        ObservabilityLog::emit('flow.sent', ['pseudonym_id' => 'jane.doe@example.com']);
    }

    public function test_identity_fields_are_always_allowed_while_their_slot_has_a_pattern(): void
    {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.identity.session_id' => '/\Asession_[a-z]{4}\z/',
        ]);
        Context::add('session_id', 'session_abcd');

        ObservabilityLog::emit('flow.sent');

        $this->assertSame(['session_id' => 'session_abcd'], $this->records()[0]->extra);
    }

    public function test_alert_is_kept_only_when_it_is_true(): void
    {
        config(['observability-log.fields.enforce' => true]);

        FieldList::guardChannels();

        Log::channel('obs')->info('flow.sent', ['alert' => 'week 23', 'trace_id' => 'free form while mint is off']);
        Log::channel('obs')->info('flow.sent', ['alert' => true]);

        $this->assertSame(['trace_id' => 'free form while mint is off'], $this->records()[0]->context);
        $this->assertSame(['alert' => true], $this->records()[1]->context);
    }

    public function test_trace_ids_must_have_their_w3c_shape_under_mint_and_are_dropped_silently(): void
    {
        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.trace.mint' => true,
        ]);

        $fields = FieldList::filter('flow.sent', [
            'trace_id' => 'due 2027-05-14',
            'span_id' => 'ABCDEF0123456789',
            'parent_span_id' => '0123456789abcdef',
        ]);

        $this->assertSame(['parent_span_id' => '0123456789abcdef'], $fields);

        $fields = FieldList::filter('flow.sent', ['trace_id' => str_repeat('a1', 16), 'span_id' => str_repeat('b2', 8)]);

        $this->assertSame(['trace_id' => str_repeat('a1', 16), 'span_id' => str_repeat('b2', 8)], $fields);
    }

    public function test_the_strict_preset_keeps_no_client_action_props(): void
    {
        $this->assertNotContains('props', Strict::lists()['client.action']);

        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.preset' => 'strict',
        ]);

        $this->assertSame(['action' => 'copy'], FieldList::filter('client.action', ['action' => 'copy', 'props' => ['typed' => 'x']]));
    }

    public function test_never_rules_see_objects_and_scalars_as_they_will_be_written(): void
    {
        config(['observability-log.fields.never' => [
            'fields' => ['due_month'],
            'values' => ['/\A\d{4}-\d{2}(-\d{2})?/', '/\A23\z/', '/secret-class/i'],
        ]]);

        ObservabilityLog::emit('flow.sent', [
            'due' => Carbon::parse('2027-05-14', 'UTC'),
            'member' => new class implements JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    return ['due_month' => '2027-05', 'club' => 'c1'];
                }
            },
            'list' => collect(['due_month' => '2027-05', 'size' => 3]),
            'week' => 23,
            'ratio' => 23.0,
            'plain' => '2027-05',
            'label' => new class implements Stringable
            {
                public function __toString(): string
                {
                    return '2027-05-14';
                }
            },
            'kept' => 'fine',
        ]);

        $this->assertSame([
            'member' => ['club' => 'c1'],
            'list' => ['size' => 3],
            'kept' => 'fine',
        ], $this->records()[0]->context);
    }

    public function test_normalisation_turns_models_and_other_objects_into_safe_values(): void
    {
        config(['observability-log.fields.never.fields' => ['nothing_matches']]);

        $member = new ReviewMember(['id' => 7, 'email' => 'a@example.com']);

        $fields = FieldList::filter('flow.sent', [
            'member' => $member,
            'when' => Carbon::parse('2027-05-14 10:00:00', 'UTC'),
            'thing' => new stdClass,
        ]);

        $this->assertSame([
            'member' => ['model' => ReviewMember::class, 'id' => 7],
            'when' => '2027-05-14T10:00:00+00:00',
            'thing' => stdClass::class,
        ], $fields);
    }

    public function test_throwables_are_read_with_enforce_off_and_dropped_with_it_on(): void
    {
        $exception = new RuntimeException('boom');
        config(['observability-log.fields.never.fields' => ['nothing_matches']]);

        $fields = FieldList::filter('m', ['exception' => $exception])['exception'];

        $this->assertSame(['class', 'message', 'code', 'file', 'line', 'trace'], array_keys($fields));
        $this->assertSame([RuntimeException::class, 'boom', 0, $exception->getFile(), $exception->getLine()], array_slice(array_values($fields), 0, 5));
        $this->assertNotEmpty($fields['trace']);

        config(['observability-log.fields.never.fields' => [], 'observability-log.fields.shapes' => ['other' => '/x/']]);

        $this->assertSame($fields, FieldList::filter('m', ['exception' => $exception])['exception']);

        config([
            'observability-log.fields.enforce' => true,
            'observability-log.fields.lines' => ['m' => ['exception']],
        ]);

        $this->assertSame([], FieldList::filter('m', ['exception' => $exception]));

        config(['observability-log.fields.unlisted' => 'throw']);

        $this->expectException(UnlistedField::class);
        FieldList::filter('m', ['exception' => $exception]);
    }

    public function test_nothing_is_normalised_while_no_rule_is_on(): void
    {
        $date = Carbon::parse('2027-05-14', 'UTC');

        ObservabilityLog::emit('flow.sent', ['due' => $date]);

        $this->assertSame($date, $this->records()[0]->context['due']);
    }

    public function test_never_fields_and_shapes_in_legacy_names_apply_under_otel_naming(): void
    {
        config([
            'observability-log.naming' => 'otel',
            'observability-log.fields.never' => ['fields' => ['ip', 'url', 'query_string', 'user_agent'], 'values' => []],
            'observability-log.fields.shapes' => ['user_id' => '/\Ausr_[a-z0-9]{8}\z/'],
        ]);

        $out = Pipeline::process('http.request', 'http.request', [
            'ip' => '203.0.113.9',
            'url' => 'https://x.test/clubs/2027-05?due=2027-05-14',
            'query_string' => 'due=2027-05-14',
            'user_agent' => 'UA',
            'user_id' => 12345,
            'method' => 'GET',
        ]);

        $this->assertSame(['http.request.method' => 'GET'], $out);
    }

    public function test_never_fields_in_otel_names_apply_under_legacy_naming(): void
    {
        config(['observability-log.fields.never' => ['fields' => ['client.address', 'exception.message'], 'values' => []]]);

        $out = Pipeline::process('error.exception', 'error.exception', ['ip' => '203.0.113.9', 'message' => 'boom', 'class' => 'E']);

        $this->assertSame(['class' => 'E'], $out);
    }

    public function test_naming_aliases_cover_every_map(): void
    {
        $this->assertEqualsCanonicalizing(['ip', 'client.address'], Naming::aliases('ip'));
        $this->assertEqualsCanonicalizing(['client.address', 'ip'], Naming::aliases('client.address'));
        $this->assertEqualsCanonicalizing(['exception.type', 'class', 'exception.class', 'error_type'], Naming::aliases('exception.type'));
        $this->assertSame(['due_month'], Naming::aliases('due_month'));
    }

    public function test_a_handler_that_cannot_take_processors_throws_under_throw(): void
    {
        config(['observability-log.fields.enforce' => true, 'observability-log.fields.unlisted' => 'throw']);

        try {
            FieldList::install(Log::channel('plain'), 'plain');
            $this->fail('expected UnguardedHandler');
        } catch (UnguardedHandler $e) {
            $this->assertInstanceOf(LogicException::class, $e);
            $this->assertStringContainsString(ReviewPlainHandler::class, $e->getMessage());
            $this->assertStringContainsString('"plain"', $e->getMessage());
        }
    }

    public function test_a_package_write_to_an_unguardable_handler_fails_a_test_under_throw(): void
    {
        config([
            'observability-log.channel' => 'plain',
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
        ]);

        $this->expectException(UnguardedHandler::class);

        ObservabilityLog::emit('flow.sent');
    }

    public function test_an_unguardable_handler_does_not_leave_the_others_unguarded(): void
    {
        config(['observability-log.fields.enforce' => true]);
        Context::add('due_month', '2027-05');

        FieldList::install(Log::stack(['plain', 'obs']));

        $logger = Log::channel('obs');
        $logger->info('hand.written', ['secret' => 'typed']);

        $record = $this->records()[0];
        $this->assertSame([], $record->context);
        $this->assertSame([], $record->extra);
    }

    public function test_the_guard_runs_after_a_processor_a_tap_pushed_earlier(): void
    {
        config(['observability-log.channel' => 'tapped', 'observability-log.fields.enforce' => true]);

        ObservabilityLog::emit('flow.sent', ['x' => 1]);

        $record = $this->records('tapped')[0];
        $this->assertSame([], $record->context);
        $this->assertSame([], $record->extra);
    }

    public function test_moving_the_guard_last_stays_idempotent_and_keeps_every_processor(): void
    {
        config(['observability-log.fields.enforce' => true]);

        $logger = Log::channel('tapped');
        FieldList::install($logger);
        FieldList::install($logger);
        FieldList::install(Log::channel('tapped'));

        $handler = $logger->getLogger()->getHandlers()[0];
        $handler->popProcessor();
        $handler->popProcessor();

        $this->expectException(LogicException::class);
        $handler->popProcessor();
    }

    public function test_a_processor_pushed_after_the_guard_runs_before_it(): void
    {
        config(['observability-log.fields.enforce' => true]);

        $logger = Log::channel('obs');
        FieldList::install($logger);
        $logger->getLogger()->getHandlers()[0]->pushProcessor(fn (LogRecord $record) => $record->with(extra: ['late' => 'x']));

        $logger->info('hand.written');

        $this->assertSame([], $this->records()[0]->extra);
    }

    public function test_the_exception_sensor_lets_field_violations_propagate_under_throw(): void
    {
        config([
            'observability-log.exceptions.channel' => 'obs',
            'observability-log.fields.enforce' => true,
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never' => ['fields' => ['due_date'], 'values' => []],
        ]);
        ExceptionSensor::extend(fn ($e, array $entry) => $entry + ['due_date' => '2027-05-14']);

        try {
            ExceptionSensor::report(new RuntimeException('boom'));
            $this->fail('expected ForbiddenField');
        } catch (ForbiddenField $e) {
            $this->assertSame(['due_date'], $e->fields);
        }

        $this->assertFalse(app()->bound(ExceptionSensor::REPORTING_BINDING));

        ExceptionSensor::extend(fn ($e, array $entry) => $entry + ['stray' => 1]);

        $this->expectException(UnlistedField::class);
        ExceptionSensor::report(new RuntimeException('boom'));
    }

    public function test_only_the_package_own_error_lines_are_exempt_from_throwing(): void
    {
        config([
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never' => ['fields' => ['due_month'], 'values' => []],
        ]);
        $logger = Log::channel('obs');
        FieldList::install($logger);

        $logger->error('[RequestSensor] boom', ['due_month' => '2027-05']);
        $this->assertSame([], $this->records()[0]->context);

        $this->assertTrue(FieldList::isInternal('[ObservabilityLog] x'));
        $this->assertFalse(FieldList::isInternal('[RequestSensor]x'));
        $this->assertFalse(FieldList::isInternal('[Stripe] webhook'));

        $this->expectException(ForbiddenField::class);
        $logger->info('[Stripe] webhook', ['due_month' => '2027-05']);
    }
}
