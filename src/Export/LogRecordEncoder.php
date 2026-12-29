<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use Composer\InstalledVersions;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/** Encodes lines as OTLP log records, in the JSON form sent over HTTP. */
class LogRecordEncoder
{
    public const SCOPE = 'devtime-ltd/laravel-observability-log';

    public const SCHEMA_URL = 'https://opentelemetry.io/schemas/1.43.0';

    /** @var list<string> */
    public const RESOURCE_FIELDS = ['service.name', 'service.version', 'deployment.environment.name'];

    private const LINE_NAME = '/\A[a-z][a-z0-9_]*(\.[a-z0-9_]+)+\z/';

    private const LINE_NAME_MAX = 256;

    private const TRACE_ID = '/\A(?!0{32})[0-9a-f]{32}\z/';

    private const SPAN_ID = '/\A(?!0{16})[0-9a-f]{16}\z/';

    /**
     * Leaves out the line's own service fields, which belong to the resource.
     *
     * @return array<string, mixed>
     */
    public static function record(LogRecord $record): array
    {
        $fields = self::fields($record);
        $time = $record->datetime->format('Uu').'000';

        $entry = [
            'timeUnixNano' => $time,
            'observedTimeUnixNano' => $time,
            'severityNumber' => self::severityNumber($record->level),
            'severityText' => $record->level->getName(),
        ];

        if (self::isLineName($record->message)) {
            $entry['eventName'] = $record->message;
        }

        $entry['body'] = AnyValue::from($record->message);

        if (self::matches(self::TRACE_ID, $fields['trace_id'] ?? null)) {
            $entry['traceId'] = $fields['trace_id'];
            unset($fields['trace_id']);

            if (self::matches(self::SPAN_ID, $fields['span_id'] ?? null)) {
                $entry['spanId'] = $fields['span_id'];
                unset($fields['span_id']);
            }

            $entry['flags'] = 1;
        }

        $entry['attributes'] = AnyValue::attributes($fields);

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $resource  attribute names and plain values
     * @param  list<array<string, mixed>>  $records  entries made by record()
     * @return array<string, mixed>
     */
    public static function resourceLogs(array $resource, array $records, bool $legacyNaming = false): array
    {
        $schema = $legacyNaming ? [] : ['schemaUrl' => self::SCHEMA_URL];

        return [
            'resource' => ['attributes' => AnyValue::attributes($resource)],
            'scopeLogs' => [[
                'scope' => ['name' => self::SCOPE, 'version' => self::scopeVersion()],
                'logRecords' => $records,
                ...$schema,
            ]],
            ...$schema,
        ];
    }

    public static function scopeVersion(): string
    {
        try {
            return InstalledVersions::getPrettyVersion(self::SCOPE) ?? 'unknown';
        } catch (Throwable) {
            return 'unknown';
        }
    }

    public static function isLineName(string $message): bool
    {
        return strlen($message) <= self::LINE_NAME_MAX && preg_match(self::LINE_NAME, $message) === 1;
    }

    public static function severityNumber(Level $level): int
    {
        return match ($level) {
            Level::Debug => 5,
            Level::Info => 9,
            Level::Notice => 10,
            Level::Warning => 13,
            Level::Error => 17,
            Level::Critical => 18,
            Level::Alert => 19,
            Level::Emergency => 21,
        };
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function fields(LogRecord $record): array
    {
        $set = static fn (mixed $value): bool => $value !== null;
        $fields = array_filter($record->context, $set) + array_filter($record->extra, $set);

        $exception = self::exception($record->message, $fields['exception'] ?? null);

        if ($exception !== null) {
            unset($fields['exception']);
            $fields += $exception;
        }

        if (is_int($fields['user.id'] ?? null) || is_float($fields['user.id'] ?? null)) {
            $fields['user.id'] = (string) $fields['user.id'];
        }

        return array_diff_key($fields, array_flip(self::RESOURCE_FIELDS));
    }

    /**
     * The standard names for a Throwable, or for the array the deny rules make of one.
     *
     * @return array<string, string>|null
     */
    private static function exception(string $message, mixed $exception): ?array
    {
        if ($exception instanceof Throwable) {
            return AnyValue::exception($exception);
        }

        if (! is_array($exception) || ! self::wasThrowable($message, $exception)) {
            return null;
        }

        $trace = $exception['trace'] ?? null;

        return array_filter([
            'exception.type' => $exception['class'] ?? null,
            'exception.message' => $exception['message'] ?? null,
            'exception.stacktrace' => is_array($trace) ? implode("\n", array_filter($trace, is_string(...))) : null,
        ], is_string(...));
    }

    /**
     * @param  array<array-key, mixed>  $exception
     */
    private static function wasThrowable(string $message, array $exception): bool
    {
        if (array_diff(array_keys($exception), ['class', 'message', 'code', 'file', 'line', 'trace', 'previous']) !== []) {
            return false;
        }

        $sensorsOwn = in_array(FieldList::writingKind($message), Naming::NESTED_EXCEPTION_KINDS, true);

        return isset($exception['trace']) || (! $sensorsOwn && (isset($exception['file']) || isset($exception['line'])));
    }

    private static function matches(string $pattern, mixed $id): bool
    {
        return is_string($id) && preg_match($pattern, $id) === 1;
    }
}
