<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameterValue;
use Stringable;
use Throwable;

class TraceArguments
{
    public const SENSITIVE = '[redacted]';

    public const UNCHECKED = '[%d bytes, not checked against fields.never.values]';

    public const MAX_ARGUMENTS = 50;

    public const MAX_ITEMS = 10;

    public const MAX_DEPTH = 3;

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return list<array<string, mixed>>
     */
    public static function remove(array $frames): array
    {
        foreach ($frames as $index => $frame) {
            unset($frames[$index]['args']);
        }

        return $frames;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return list<array<string, mixed>>
     */
    public static function reduce(array $frames, ?int $maxBytes): array
    {
        $patterns = $maxBytes === null ? [] : self::denyPatterns();

        foreach ($frames as $index => $frame) {
            if (is_array($frame['args'] ?? null)) {
                $frames[$index]['args'] = self::items($frame['args'], self::MAX_ARGUMENTS, 0, $maxBytes, $patterns);
            }
        }

        return $frames;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @param  list<string>  $patterns
     * @return array<array-key, mixed>
     */
    private static function items(array $items, int $max, int $depth, ?int $maxBytes, array $patterns): array
    {
        $more = count($items) - $max;
        $list = array_is_list($items);
        $kept = [];

        foreach (array_slice($items, 0, $max, true) as $key => $item) {
            $kept[$key] = self::value($item, $depth + 1, $maxBytes, $patterns);
        }

        if ($more > 0) {
            $marker = sprintf('%d more %s', $more, $more === 1 ? 'item' : 'items');

            if ($list) {
                $kept[] = ['truncated' => $marker];
            } else {
                $kept['truncated'] = $marker;
            }
        }

        return $kept;
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function value(mixed $value, int $depth, ?int $maxBytes, array $patterns): mixed
    {
        if (is_string($value)) {
            return self::string($value, $maxBytes, $patterns);
        }

        if (is_array($value)) {
            if ($value !== [] && $depth > self::MAX_DEPTH) {
                return sprintf('[array of %d]', count($value));
            }

            return self::items($value, self::MAX_ITEMS, $depth, $maxBytes, $patterns);
        }

        if ($value instanceof SensitiveParameterValue) {
            return self::SENSITIVE;
        }

        if ($value instanceof Model) {
            return self::model($value, $maxBytes, $patterns);
        }

        return is_object($value) ? get_debug_type($value) : $value;
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function string(string $value, ?int $maxBytes, array $patterns): string
    {
        if ($maxBytes === null || strlen($value) <= $maxBytes) {
            return $value;
        }

        foreach ($patterns as $pattern) {
            $match = @preg_match($pattern, $value);

            if ($match === false) {
                return sprintf(self::UNCHECKED, strlen($value));
            }

            // Left whole so the deny list still matches it and removes it.
            if ($match === 1) {
                return $value;
            }
        }

        $cut = function_exists('mb_strcut')
            ? mb_strcut($value, 0, $maxBytes, 'UTF-8')
            : substr($value, 0, $maxBytes);

        return $cut.sprintf('... [truncated at %d bytes]', $maxBytes);
    }

    /**
     * @param  list<string>  $patterns
     * @return array{model: string, id: mixed}|string
     */
    private static function model(Model $model, ?int $maxBytes, array $patterns): array|string
    {
        try {
            $key = $model->getKey();
            $key = $key instanceof Stringable ? (string) $key : $key;
        } catch (Throwable) {
            return get_debug_type($model);
        }

        return [
            'model' => get_debug_type($model),
            'id' => $key instanceof Model
                ? get_debug_type($key)
                : self::value($key, self::MAX_DEPTH + 1, $maxBytes, $patterns),
        ];
    }

    /**
     * @return list<string>
     */
    private static function denyPatterns(): array
    {
        return DenyRules::values();
    }
}
