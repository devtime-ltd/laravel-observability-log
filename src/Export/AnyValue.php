<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use BackedEnum;
use DateTimeInterface;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use JsonSerializable;
use stdClass;
use Stringable;
use Throwable;
use UnitEnum;

class AnyValue
{
    public const MAX_DEPTH = 10;

    private const TOO_DEEP = '[nested too deeply]';

    /**
     * @return array<string, mixed>|stdClass
     */
    public static function from(mixed $value): array|stdClass
    {
        return self::encode($value, 0);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return list<array{key: string, value: array<string, mixed>|stdClass}>
     */
    public static function attributes(array $fields): array
    {
        $fields = array_filter($fields, static fn (mixed $value, int|string $key): bool => $value !== null && $key !== '', ARRAY_FILTER_USE_BOTH);

        return self::pairs($fields, 0);
    }

    /**
     * @return array{'exception.type': string, 'exception.message': string, 'exception.stacktrace': string}
     */
    public static function exception(Throwable $e): array
    {
        return [
            'exception.type' => get_class($e),
            'exception.message' => QueryMessage::for($e),
            'exception.stacktrace' => self::stack($e),
        ];
    }

    /**
     * @return array<string, mixed>|stdClass
     */
    private static function encode(mixed $value, int $depth): array|stdClass
    {
        return match (true) {
            $value === null => new stdClass,
            is_string($value) => ['stringValue' => self::utf8($value)],
            is_int($value) => ['intValue' => (string) $value],
            is_float($value) => ['doubleValue' => self::double($value)],
            is_bool($value) => ['boolValue' => $value],
            (is_array($value) || is_object($value)) && $depth >= self::MAX_DEPTH => ['stringValue' => self::TOO_DEEP],
            is_array($value) && array_is_list($value) => ['arrayValue' => [
                'values' => array_map(static fn (mixed $item): array|stdClass => self::encode($item, $depth + 1), $value),
            ]],
            is_array($value) => ['kvlistValue' => ['values' => self::pairs($value, $depth + 1)]],
            is_object($value) => self::encode(self::unwrap($value), $depth + 1),
            default => ['stringValue' => get_debug_type($value)],
        };
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return list<array{key: string, value: array<string, mixed>|stdClass}>
     */
    private static function pairs(array $fields, int $depth): array
    {
        $pairs = [];

        foreach ($fields as $key => $value) {
            $key = self::utf8((string) $key);
            $pairs[$key] ??= ['key' => $key, 'value' => self::encode($value, $depth)];
        }

        return array_values($pairs);
    }

    private static function unwrap(object $value): mixed
    {
        try {
            return match (true) {
                $value instanceof Throwable => self::exception($value),
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::RFC3339),
                $value instanceof JsonSerializable => $value->jsonSerialize(),
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                $value instanceof Stringable => (string) $value,
                default => get_debug_type($value),
            };
        } catch (Throwable) {
            return get_debug_type($value);
        }
    }

    private static function double(float $value): float|string
    {
        return match (true) {
            is_nan($value) => 'NaN',
            is_infinite($value) => $value > 0 ? 'Infinity' : '-Infinity',
            default => $value,
        };
    }

    private static function utf8(string $value): string
    {
        return preg_match('//u', $value) === 1
            ? $value
            : json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function stack(Throwable $e): string
    {
        $lines = [];

        foreach ($e->getTrace() as $index => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $index,
                isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? 0).')' : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        $lines[] = '#'.count($lines).' {main}';
        $stack = implode("\n", $lines);
        $max = config('observability-log.exceptions.trace_string_max_bytes', 16384);

        if (! is_numeric($max) || (int) $max <= 0 || strlen($stack) <= (int) $max) {
            return $stack;
        }

        $cut = substr($stack, 0, (int) $max);
        $newline = strrpos($cut, "\n");

        return ($newline === false ? $cut : substr($cut, 0, $newline)).sprintf("\n... [truncated at %d bytes]", $max);
    }
}
