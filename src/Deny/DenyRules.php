<?php

namespace DevtimeLtd\LaravelObservabilityLog\Deny;

use DevtimeLtd\LaravelObservabilityLog\Support\ClientAction;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use Illuminate\Support\Str;

/** The project's own fields.never entries merged with those of the classes in fields.never.use. */
class DenyRules
{
    private const CONFIG = 'observability-log.fields.never';

    /** @var array<string, array{fields: array<string, true>, values: list<string>, parameters: array<string, true>, lines: array<string, array<string, true>>}> */
    private static array $resolved = [];

    /** @var array<string, true> */
    private static array $compiled = [];

    /** Forget the resolved deny list classes. */
    public static function flush(): void
    {
        self::$resolved = [];
    }

    /** Throws when fields.never holds a class or a pattern that cannot be used. */
    public static function assertValid(): void
    {
        self::fields();
        self::values();
        self::queryParameters();
        self::valuesExcept();
        self::lineMap(self::own('lines'), self::CONFIG.'.lines');
    }

    /** Names are compared without regard to case, and with "-" and "_" as the same character. */
    public static function fold(string $name): string
    {
        return strtr(strtolower($name), '-', '_');
    }

    public static function any(): bool
    {
        if (self::lists() !== []) {
            return true;
        }

        foreach (['fields', 'values', 'query_parameters', 'lines'] as $key) {
            if (! in_array(self::own($key), [null, []], true)) {
                return true;
            }
        }

        return false;
    }

    private static function own(string $key): mixed
    {
        $never = config(self::CONFIG);

        if ($never !== null && ! is_array($never)) {
            throw new InvalidDenyList(sprintf('%s must be an array, %s given.', self::CONFIG, get_debug_type($never)));
        }

        return $never[$key] ?? null;
    }

    /**
     * @return array<string, true>
     */
    public static function fields(): array
    {
        $names = self::fieldNames(self::own('fields'), self::CONFIG.'.fields');

        foreach (self::lists() as $list) {
            $names += $list['fields'];
        }

        return $names;
    }

    /**
     * Every matching key applies, unlike the field list's own keys, where one wins.
     *
     * @return array<string, true>
     */
    public static function fieldsFor(string $message, ?string $kind): array
    {
        $maps = [self::lineMap(self::own('lines'), self::CONFIG.'.lines')];

        foreach (self::lists() as $list) {
            $maps[] = $list['lines'];
        }

        $maps = array_filter($maps);

        if ($maps === []) {
            return [];
        }

        $kind ??= FieldList::kindFor($message);
        $lineNames = array_filter([$message, $kind, $kind === ClientAction::LINE ? ClientAction::OLD_LINE : null], is_string(...));
        $names = [];

        foreach ($maps as $map) {
            foreach ($map as $line => $fields) {
                foreach ($lineNames as $lineName) {
                    if (Str::is($line, $lineName)) {
                        $names += $fields;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        $patterns = [self::patterns(self::own('values'), self::CONFIG.'.values')];

        foreach (self::lists() as $list) {
            $patterns[] = $list['values'];
        }

        return array_values(array_unique(array_merge(...$patterns)));
    }

    /**
     * The fields the value patterns do not apply to.
     *
     * @return array<string, true>
     */
    public static function valuesExcept(): array
    {
        return self::fieldNames(self::own('values_except'), self::CONFIG.'.values_except');
    }

    /**
     * @return array<string, true>
     */
    public static function queryParameters(): array
    {
        $names = QueryString::names(self::strings(self::own('query_parameters'), self::CONFIG.'.query_parameters'));

        foreach (self::lists() as $list) {
            $names += $list['parameters'];
        }

        return $names;
    }

    /**
     * @return list<array{fields: array<string, true>, values: list<string>, parameters: array<string, true>, lines: array<string, array<string, true>>}>
     */
    private static function lists(): array
    {
        $classes = self::own('use');

        if ($classes === null || $classes === []) {
            return [];
        }

        if (! is_array($classes)) {
            throw new InvalidDenyList(self::CONFIG.'.use must be a list of class names.');
        }

        return array_map(self::resolve(...), array_values($classes));
    }

    /**
     * @return array{fields: array<string, true>, values: list<string>, parameters: array<string, true>, lines: array<string, array<string, true>>}
     */
    private static function resolve(mixed $class): array
    {
        if (! is_string($class)) {
            throw new InvalidDenyList(sprintf(self::CONFIG.'.use must hold class names, %s given.', get_debug_type($class)));
        }

        if (isset(self::$resolved[$class])) {
            return self::$resolved[$class];
        }

        if (! class_exists($class)) {
            throw new InvalidDenyList(sprintf('Deny list class "%s" in observability-log.fields.never.use does not exist.', $class));
        }

        if (! is_subclass_of($class, DenyList::class)) {
            throw new InvalidDenyList(sprintf('Deny list class "%s" in observability-log.fields.never.use does not implement %s.', $class, DenyList::class));
        }

        $list = app($class);

        return self::$resolved[$class] = [
            'fields' => self::fieldNames($list->fields(), $class.'::fields()'),
            'values' => self::patterns($list->values(), $class.'::values()'),
            'parameters' => QueryString::names(self::strings($list->queryParameters(), $class.'::queryParameters()')),
            'lines' => self::lineMap($list->lines(), $class.'::lines()'),
        ];
    }

    /**
     * @return array<string, array<string, true>>
     */
    private static function lineMap(mixed $lines, string $source): array
    {
        if ($lines !== null && ! is_array($lines)) {
            throw new InvalidDenyList(sprintf('%s must map line names to lists of field names, %s given.', $source, get_debug_type($lines)));
        }

        $map = [];

        foreach ($lines ?? [] as $line => $fields) {
            if (! is_string($line) || $line === '' || $fields === null) {
                throw new InvalidDenyList(sprintf('%s must map line names to lists of field names.', $source));
            }

            $map[$line] = self::fieldNames($fields, $source."['".$line."']");
        }

        return $map;
    }

    /**
     * @return array<string, true>
     */
    private static function fieldNames(mixed $fields, string $source): array
    {
        $names = [];

        foreach (self::strings($fields, $source) as $field) {
            foreach (Naming::covers(self::fold($field)) as $name) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private static function patterns(mixed $values, string $source): array
    {
        $patterns = self::strings($values, $source);

        foreach ($patterns as $pattern) {
            if (isset(self::$compiled[$pattern])) {
                continue;
            }

            if (@preg_match($pattern, '') === false) {
                throw new InvalidDenyList(sprintf('"%s" in %s is not a valid regular expression.', $pattern, $source));
            }

            self::$compiled[$pattern] = true;
        }

        return $patterns;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $values, string $source): array
    {
        if ($values === null) {
            return [];
        }

        if (! is_array($values)) {
            throw new InvalidDenyList(sprintf('%s must be a list of strings, %s given.', $source, get_debug_type($values)));
        }

        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidDenyList(sprintf('%s must hold only non-empty strings, %s given.', $source, $value === '' ? 'an empty one' : get_debug_type($value)));
            }
        }

        return array_values($values);
    }
}
