<?php

namespace DevtimeLtd\LaravelObservabilityLog;

use DevtimeLtd\LaravelObservabilityLog\Concerns\EmitsEntries;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Identity;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryBindings;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use DevtimeLtd\LaravelObservabilityLog\Support\UnguardedHandler;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Testing\ObservabilityLogFake;
use Illuminate\Support\Facades\Log;
use Throwable;

class ObservabilityLog
{
    use EmitsEntries;

    public const TEST_ALERT = 'alert.test';

    protected const CONFIG_PATH = 'observability-log';

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function emit(string $name, array $fields = [], ?string $level = null): void
    {
        unset($fields['alert']);

        self::write($name, $fields, $level ?? self::defaultLevel());
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function alert(string $name, array $fields = []): void
    {
        $allowed = self::alertNames()[$name] ?? null;
        $throws = config('observability-log.fields.unlisted') === 'throw';

        if ($allowed === null) {
            if ($throws) {
                throw new UnlistedField($name, [], sprintf('Alert "%s" is not registered in observability-log.alerts.names.', $name));
            }

            $fields = [];
        } else {
            $stray = array_values(array_diff(array_map('strval', array_keys($fields)), $allowed));

            if ($stray !== [] && $throws) {
                throw new UnlistedField($name, $stray);
            }

            $fields = array_intersect_key($fields, array_flip($allowed));
        }

        $fields['alert'] = true;

        $level = config('observability-log.alerts.level', 'error');

        self::write($name, $fields, is_string($level) && $level !== '' ? $level : 'error');
    }

    /**
     * @return array<string, list<string>>
     */
    public static function alertNames(): array
    {
        $names = [];

        $configured = config('observability-log.alerts.names', []);

        if (is_array($configured)) {
            foreach ($configured as $name => $fields) {
                if (is_string($name) && $name !== '' && is_array($fields)) {
                    $names[$name] = array_values(array_filter($fields, 'is_string'));
                }
            }
        }

        return self::builtInLines() + $names;
    }

    /**
     * @return array<string, list<string>>
     */
    public static function builtInLines(): array
    {
        return [
            self::TEST_ALERT => [],
            self::heartbeatMessage() => ['wait_ms'],
            self::queueHeartbeatMessage() => ['wait_ms'],
        ];
    }

    public static function heartbeatMessage(): string
    {
        $message = config('observability-log.heartbeat.message');

        return is_string($message) && $message !== '' ? $message : 'scheduler.heartbeat';
    }

    public static function queueHeartbeatMessage(): string
    {
        $message = config('observability-log.heartbeat.queue_message');

        return is_string($message) && $message !== '' ? $message : 'queue.heartbeat';
    }

    /**
     * @return list<string>
     */
    public static function channels(): array
    {
        return self::normaliseChannels(config('observability-log.channel'));
    }

    /**
     * The tables exceptions.query_bindings_safe names, for an application's test to compare with its schema.
     *
     * @return list<string>
     */
    public static function safeQueryTables(): array
    {
        return QueryBindings::safeTables();
    }

    public static function identify(?string $sessionId = null, ?string $pseudonymId = null): void
    {
        Identity::set($sessionId, $pseudonymId);
    }

    public static function forgetIdentity(): void
    {
        Identity::forget();
    }

    public static function traceId(): ?string
    {
        return TraceContext::traceId();
    }

    public static function fake(): ObservabilityLogFake
    {
        return ObservabilityLogFake::install();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function logged(?string $line = null): array
    {
        return ObservabilityLogFake::current()->logged($line);
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public static function assertLogged(string $line, ?callable $where = null): void
    {
        ObservabilityLogFake::current()->assertLogged($line, $where);
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public static function assertNotLogged(string $line, ?callable $where = null): void
    {
        ObservabilityLogFake::current()->assertNotLogged($line, $where);
    }

    public static function assertNothingLogged(): void
    {
        ObservabilityLogFake::current()->assertNothingLogged();
    }

    public static function assertLoggedTimes(string $line, int $times): void
    {
        ObservabilityLogFake::current()->assertLoggedTimes($line, $times);
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public static function assertAlerted(string $name, ?callable $where = null): void
    {
        ObservabilityLogFake::current()->assertAlerted($name, $where);
    }

    public static function assertNotAlerted(string $name): void
    {
        ObservabilityLogFake::current()->assertNotAlerted($name);
    }

    private static function defaultLevel(): string
    {
        $level = config('observability-log.level', 'info');

        return is_string($level) && $level !== '' ? $level : 'info';
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private static function write(string $name, array $fields, string $level): void
    {
        try {
            self::dispatchEntry(config('observability-log.channel'), $level, $name, $fields);
        } catch (UnlistedField|ForbiddenField|UnguardedHandler $e) {
            throw $e;
        } catch (Throwable $e) {
            try {
                Log::error('[ObservabilityLog] '.QueryMessage::for($e));
            } catch (Throwable) {
            }
        }
    }
}
