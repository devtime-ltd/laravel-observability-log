<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Throwable;

class RequestContext
{
    public const REDACTED = '[redacted]';

    /** @return array<string, string|array<int, string>>|null */
    public static function headers(?Request $request): ?array
    {
        if ($request === null) {
            return null;
        }

        return self::redactHeaders($request->headers->all());
    }

    /** @return array<string, string|array<int, string>>|null */
    public static function clientHeaders(?ClientRequest $request): ?array
    {
        if ($request === null) {
            return null;
        }

        return self::redactHeaders($request->headers());
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string|array<int, string>>
     */
    private static function redactHeaders(array $headers): array
    {
        $redact = collect(config('observability-log.redact_headers', []))
            ->filter(static fn ($value) => is_string($value))
            ->map(static fn (string $value) => strtolower($value))
            ->flip()
            ->all();

        $valueCap = config('observability-log.header_value_max_length');

        $out = [];

        foreach ($headers as $name => $values) {
            $lower = strtolower((string) $name);

            if (isset($redact[$lower])) {
                $out[$lower] = self::REDACTED;

                continue;
            }

            $values = is_array($values) ? $values : [$values];

            if (count($values) === 1) {
                $out[$lower] = self::cutHeader($lower, (string) $values[0], $valueCap);
            } else {
                $out[$lower] = array_map(
                    static fn ($value) => self::cutHeader($lower, (string) $value, $valueCap),
                    $values
                );
            }
        }

        return $out;
    }

    /** Resolves via configured callable, configured header list, then Context::get('trace_id'). */
    public static function traceId(?Request $request): ?string
    {
        if (TraceContext::enabled()) {
            return TraceContext::traceId();
        }

        $value = self::resolveTraceId($request);

        if ($value === null) {
            return null;
        }

        $cut = self::truncate($value, config('observability-log.trace_id_max_length'));

        return $cut !== $value && FieldList::deniesValue($value, 'trace_id') ? $value : $cut;
    }

    private static function resolveTraceId(?Request $request): ?string
    {
        $config = config('observability-log.trace_id');

        if (is_callable($config)) {
            try {
                $result = call_user_func($config, $request);
            } catch (Throwable $e) {
                try {
                    Log::error('[RequestContext] trace_id callable threw: '.QueryMessage::for($e));
                } catch (Throwable) {
                }

                return null;
            }

            return self::stringOrNull($result);
        }

        if (is_array($config) && $request !== null) {
            foreach ($config as $header) {
                $value = $request->header($header);

                $resolved = self::stringOrNull($value);

                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        try {
            return self::stringOrNull(Context::get('trace_id'));
        } catch (Throwable) {
            return null;
        }
    }

    /** A denied value stays whole, so the field list still recognises and drops it. */
    private static function cutHeader(string $name, string $value, mixed $max): string
    {
        $value = FieldList::blankField($name, $value);
        $cut = self::truncate($value, $max);

        return $cut !== $value && FieldList::deniesValue($value, 'headers.'.$name) ? $value : $cut;
    }

    /** Non-positive / non-numeric $max disables the cap. */
    private static function truncate(string $value, mixed $max): string
    {
        if (is_int($max)) {
            $limit = $max;
        } elseif (is_numeric($max)) {
            $limit = (int) $max;
        } else {
            return $value;
        }

        if ($limit <= 0 || strlen($value) <= $limit) {
            return $value;
        }

        return function_exists('mb_strcut')
            ? mb_strcut($value, 0, $limit, 'UTF-8')
            : substr($value, 0, $limit);
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        if (is_object($value) && ! method_exists($value, '__toString')) {
            return null;
        }

        try {
            $string = (string) $value;
        } catch (Throwable) {
            return null;
        }

        return $string === '' ? null : $string;
    }
}
