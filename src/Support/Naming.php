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

    /** @var array<string, string> the page and the visitor of a browser line, whose other fields keep their names */
    public const BROWSER = [
        'url' => 'url.full',
        'path' => 'url.path',
        'user_agent' => 'user_agent.original',
        'ip' => 'client.address',
    ];

    /** @var array<string, string> */
    public const BROWSER_ERROR = self::BROWSER + [
        'error_message' => 'exception.message',
        'error_type' => 'exception.type',
        'stack' => 'exception.stacktrace',
    ];

    /** What the browser agent sends as the type of a rejection that carries no error. It names the handler, not a class. */
    private const HANDLER_TYPE = 'UnhandledRejection';

    /** @var array<string, array<string, string>> the request and browser fields each kind of line renames */
    private const REQUEST_FIELDS = [
        'http.request' => self::REQUEST,
        'http.outgoing' => self::OUTGOING,
        'error.exception' => self::REQUEST,
        'client.error' => self::BROWSER_ERROR,
        'client.vital' => self::BROWSER,
        'client.action' => self::BROWSER,
        'client.pageview' => self::BROWSER,
    ];

    /** @var array<string, string> */
    public const EXCEPTION = [
        'class' => 'exception.type',
        'message' => 'exception.message',
        'file' => 'code.file.path',
        'line' => 'code.line.number',
    ];

    public const EXCEPTION_CODE = 'php.exception.code';

    /** What 0.8.0 wrote, which an application's config may still name. */
    public const OLD_EXCEPTION_CODE = 'laravel.exception.code';

    /** @var array<string, string> what points at a person or holds an address or text. A rule that removes one removes both, on every line. A list that keeps one does not. */
    public const SHARED = [
        'user_id' => 'user.id',
        'ip' => 'client.address',
        'user_agent' => 'user_agent.original',
        'url' => 'url.full',
        'path' => 'url.path',
        'query_string' => 'url.query',
        'message' => 'exception.message',
        'response_size' => 'http.response.body.size',
        'route_pattern' => 'http.route',
    ];

    /** The scope of an exception's own fields. */
    public const IN_EXCEPTION = 'exception';

    /** The scope of the line being read, once its kind is known. */
    public const ON_THIS_LINE = 'line';

    /** @var list<string> the parts of an exception under their older names */
    public const OLDER_EXCEPTION_NAMES = ['class', 'message', 'file', 'line', 'code', 'trace'];

    /** @var list<string> */
    public const NESTED_EXCEPTION_KINDS = ['job.attempt', 'schedule.task', 'http.outgoing'];

    public static function otel(): bool
    {
        return config('observability-log.naming') !== 'legacy';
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
        $exception = $kind === 'error.exception'
            ? self::EXCEPTION + ['trace' => 'exception.stacktrace', 'code' => self::EXCEPTION_CODE]
            : [];

        return $exception + (self::REQUEST_FIELDS[$kind] ?? []);
    }

    /**
     * @return list<string>
     */
    public static function aliases(string $field): array
    {
        $pairs = [];

        foreach (array_keys(self::REQUEST_FIELDS) as $kind) {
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
     * The aliases of a field, each with the scope it holds in, and the flat names the field becomes when it is a parent the default names take apart.
     *
     * @return list<string>
     */
    public static function covers(string $field): array
    {
        if ($field === 'exception') {
            return [$field, ...array_values(self::EXCEPTION), self::EXCEPTION_CODE];
        }

        if ($field === self::OLD_EXCEPTION_CODE) {
            return [$field, ...self::covers(self::EXCEPTION_CODE)];
        }

        $names = [];

        foreach (self::aliases($field) as $alias) {
            $scopes = self::aliasScopes($field, $alias);

            array_push($names, ...($scopes === [] ? [$alias] : array_map(static fn (string $scope) => self::within($scope, $alias), $scopes)));
        }

        return $names;
    }

    /**
     * Where an alias of a field is that field: inside an exception, or on the kinds of line that rename it. Empty when it is so anywhere.
     *
     * @return list<string>
     */
    public static function aliasScopes(string $field, string $alias): array
    {
        if ($field === $alias || (self::SHARED[$field] ?? null) === $alias || (self::SHARED[$alias] ?? null) === $field) {
            return [];
        }

        if (in_array($alias, self::OLDER_EXCEPTION_NAMES, true)) {
            return ['error.exception', self::IN_EXCEPTION];
        }

        if (in_array($field, self::OLDER_EXCEPTION_NAMES, true)) {
            return ['error.exception', ...self::NESTED_EXCEPTION_KINDS];
        }

        return array_keys(array_filter(
            self::REQUEST_FIELDS,
            static fn (array $map) => ($map[$field] ?? null) === $alias || ($map[$alias] ?? null) === $field,
        ));
    }

    /** Whether an alias of a field is that field at the top of a line of this kind. */
    public static function aliasHolds(string $field, string $alias, ?string $kind): bool
    {
        $scopes = self::aliasScopes($field, $alias);

        return $scopes === [] || in_array($kind, $scopes, true);
    }

    /** True for a name like url.path beside the renamed field "url", which is its neighbour and not its parent. */
    public static function sharesPrefix(string $name, string $prefix): bool
    {
        $renamed = [];

        foreach (array_keys(self::REQUEST_FIELDS) as $kind) {
            $renamed += self::map($kind);
        }

        return isset($renamed[$prefix]) && in_array($name, $renamed, true);
    }

    /** How a deny list holds a name that counts only in one scope. */
    public static function within(string $scope, string $name): string
    {
        return $scope.'>'.$name;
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

            if ($key === 'error_type' && $value === self::HANDLER_TYPE) {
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
