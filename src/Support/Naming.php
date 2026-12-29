<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

class Naming
{
    /** @var array<string, string> */
    public const REQUEST = [
        'method' => 'http.request.method',
        'status' => 'http.response.status_code',
        'url' => 'url.full',
        'scheme' => 'url.scheme',
        'host' => 'server.address',
        'path' => 'url.path',
        'query_string' => 'url.query',
        'user_agent' => 'user_agent.original',
        'ip' => 'client.address',
        'response_size' => 'http.response.body.size',
        'user_id' => 'user.id',
        'route_pattern' => 'http.route',
        'route' => 'laravel.route.name',
    ];

    /** @var array<string, string> */
    public const OUTGOING = [
        'method' => 'http.request.method',
        'status' => 'http.response.status_code',
        'url' => 'url.full',
        'host' => 'server.address',
        'path' => 'url.path',
        'query_string' => 'url.query',
        'response_size' => 'http.response.body.size',
    ];

    /** @var array<string, string> */
    public const EXCEPTION = [
        'class' => 'exception.type',
        'message' => 'exception.message',
        'file' => 'code.file.path',
        'line' => 'code.line.number',
    ];

    public const EXCEPTION_CODE = 'laravel.exception.code';

    /** @var list<string> */
    public const NESTED_EXCEPTION_KINDS = ['job.attempt', 'schedule.task', 'http.outgoing'];

    public static function otel(): bool
    {
        return config('observability-log.naming') === 'otel';
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function apply(string $kind, array $entry): array
    {
        if (self::otel()) {
            $entry = self::rename($kind, $entry);
        }

        return self::stampService($entry);
    }

    /**
     * @return array<string, string>
     */
    public static function map(string $kind): array
    {
        return match ($kind) {
            'http.request' => self::REQUEST,
            'http.outgoing' => self::OUTGOING,
            'error.exception' => self::EXCEPTION + ['trace' => 'exception.stacktrace', 'code' => self::EXCEPTION_CODE] + self::REQUEST,
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    public static function aliases(string $field): array
    {
        $pairs = [];

        foreach (['http.request', 'http.outgoing', 'error.exception'] as $kind) {
            foreach (self::map($kind) as $legacy => $otel) {
                $pairs[] = [$legacy, $otel];
            }
        }

        foreach (self::EXCEPTION as $legacy => $otel) {
            $pairs[] = ['exception.'.$legacy, $otel];
        }

        $pairs[] = ['exception.code', self::EXCEPTION_CODE];

        $aliases = [$field => true];

        foreach ($pairs as [$legacy, $otel]) {
            if ($legacy === $field) {
                $aliases[$otel] = true;
            } elseif ($otel === $field) {
                $aliases[$legacy] = true;
            }
        }

        return array_keys($aliases);
    }

    /**
     * The aliases of a field, and the flat names it becomes when it is a parent the otel naming takes apart.
     *
     * @return list<string>
     */
    public static function covers(string $field): array
    {
        return $field === 'exception'
            ? [$field, ...array_values(self::EXCEPTION), self::EXCEPTION_CODE]
            : self::aliases($field);
    }

    /** True for a name like url.path beside the renamed field "url", which is its neighbour and not its parent. */
    public static function sharesPrefix(string $name, string $prefix): bool
    {
        $renamed = [];

        foreach (['http.request', 'http.outgoing', 'error.exception'] as $kind) {
            $renamed += self::map($kind);
        }

        return isset($renamed[$prefix]) && in_array($name, $renamed, true);
    }

    public static function translate(string $kind, string $field): string
    {
        $map = self::map($kind);

        if (isset($map[$field])) {
            return $map[$field];
        }

        if (in_array($kind, self::NESTED_EXCEPTION_KINDS, true) && str_starts_with($field, 'exception.')) {
            return self::EXCEPTION[substr($field, 10)] ?? ($field === 'exception.code' ? self::EXCEPTION_CODE : $field);
        }

        return $field;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function rename(string $kind, array $entry): array
    {
        $map = self::map($kind);
        $nested = in_array($kind, self::NESTED_EXCEPTION_KINDS, true);

        if ($map === [] && ! $nested) {
            return $entry;
        }

        $out = [];

        foreach ($entry as $key => $value) {
            if ($nested && $key === 'exception' && is_array($value)) {
                $rest = [];

                foreach ($value as $field => $fieldValue) {
                    if (is_string($field) && isset(self::EXCEPTION[$field])) {
                        $out[self::EXCEPTION[$field]] = $fieldValue;
                    } elseif ($field === 'code') {
                        $out[self::EXCEPTION_CODE] = $fieldValue;
                    } else {
                        $rest[$field] = $fieldValue;
                    }
                }

                if ($rest !== []) {
                    $out['exception'] = $rest;
                }

                continue;
            }

            if ($key === 'trace' && $kind === 'error.exception' && ! is_string($value)) {
                $out[$key] = $value;

                continue;
            }

            if ($key === 'path' && isset($map[$key]) && is_string($value) && ! str_starts_with($value, '/')) {
                $value = '/'.$value;
            }

            $out[$map[$key] ?? $key] = $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function stampService(array $entry): array
    {
        $service = config('observability-log.service');

        if (! is_array($service)) {
            return $entry;
        }

        foreach (['name' => 'service.name', 'version' => 'service.version', 'environment' => 'deployment.environment.name'] as $option => $key) {
            $value = $service[$option] ?? null;

            if (is_string($value) && $value !== '' && ! array_key_exists($key, $entry)) {
                $entry[$key] = $value;
            }
        }

        return $entry;
    }

    /**
     * @return array<string, string|null>
     */
    public static function routeFields(Request $request): array
    {
        if (! self::otel() && ! FieldList::enforcing()) {
            return [];
        }

        return ['route_pattern' => self::routePattern($request->route())];
    }

    public static function routePattern(mixed $route): ?string
    {
        if (! $route instanceof Route || $route->isFallback) {
            return null;
        }

        $uri = $route->uri();

        return str_starts_with($uri, '/') ? $uri : '/'.$uri;
    }
}
