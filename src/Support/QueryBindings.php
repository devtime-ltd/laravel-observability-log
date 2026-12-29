<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use BackedEnum;
use DateTimeInterface;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use Illuminate\Database\QueryException;
use Stringable;
use Throwable;

/** Which values of a failed query are written, from exceptions.query_bindings and its lists of columns. */
final class QueryBindings
{
    public const MASK = 'mask';

    public const SHOW = 'show';

    public const NAMED = 'named';

    public const PLACEHOLDER = '?';

    private const CONFIG = 'observability-log.exceptions.';

    private const EVERY = '*';

    public static function mode(): string
    {
        $mode = config(self::CONFIG.'query_bindings');

        if ($mode === null || $mode === '') {
            return FieldList::enforcing() || config(self::CONFIG.'mask_query_bindings', false) ? self::MASK : self::SHOW;
        }

        if ($mode === self::NAMED && in_array([null, self::EVERY], self::entries('query_bindings_never') ?? [], true)) {
            return self::MASK;
        }

        return in_array($mode, [self::SHOW, self::NAMED], true) ? $mode : self::MASK;
    }

    /**
     * The query with the values that may be written in their places, and what is known for reading the database's own text about it.
     *
     * @return array{string, QueryContext}
     */
    public static function sql(QueryException $e, string $mode): array
    {
        $sql = (string) $e->getSql();
        $query = QueryReader::read($sql, self::setting($e, 'driver'));
        $prefix = (string) self::setting($e, 'prefix');
        $bindings = $mode === self::NAMED && $query['readable'] ? self::byPlace($query['values'], $e->getBindings()) : null;
        $hidden = $bindings === null ? array_map(self::text(...), array_values($e->getBindings())) : [];
        $written = [];
        $refused = [];

        foreach ($query['values'] as $i => $value) {
            $isLiteral = $value['type'] === SqlTokens::LITERAL;
            $text = $isLiteral ? str_replace("''", "'", $value['name']) : self::text($bindings[$i] ?? null);

            if ($bindings !== null && self::allows($value['columns'], $text, $prefix)) {
                $written[$i] = $text;
            } elseif ($isLiteral) {
                array_push($hidden, $text, stripslashes($text));
            } else {
                $hidden[] = $text;
                $refused += $value['type'] === SqlTokens::NAMED ? [$value['name'] => true] : [];
            }
        }

        $context = new QueryContext($query['table'], $prefix, $hidden);
        $pieces = array_map(static fn (array $comment) => [...$comment, 'text' => null], $query['comments']);

        foreach ($query['values'] as $i => $value) {
            $source = substr($sql, $value['at'], $value['length']);
            $isLiteral = $value['type'] === SqlTokens::LITERAL;
            $shown = array_key_exists($i, $written) && ($isLiteral || ! isset($refused[$value['name']])) && ! $context->hides($written[$i]) && ! ($isLiteral && $context->hides(stripslashes($written[$i])))
                ? ($isLiteral ? self::shorten($source) : self::write($bindings[$i]))
                : null;

            $pieces[] = ['at' => $value['at'], 'length' => $value['length'], 'text' => $shown ?? ($isLiteral ? self::PLACEHOLDER : $source)];
        }

        usort($pieces, static fn (array $one, array $other) => $one['at'] <=> $other['at']);

        return [self::assemble($sql, $pieces, $query['end']), $context];
    }

    /**
     * @param  list<array{at: int, length: int, text: string|null}>  $pieces  null for a comment, which is left out
     */
    private static function assemble(string $sql, array $pieces, int $end): string
    {
        $out = '';
        $at = 0;

        foreach ($pieces as $piece) {
            $out .= substr($sql, $at, $piece['at'] - $at);
            $at = $piece['at'] + $piece['length'];
            $out = $piece['text'] === null ? rtrim($out).(ctype_space($sql[$at] ?? ' ') ? '' : ' ') : $out.$piece['text'];
        }

        return $out.substr($sql, $at, $end - $at).($end < strlen($sql) ? self::PLACEHOLDER : '');
    }

    /**
     * Whether a value of these columns may be written.
     *
     * @param  array{columns: list<array{table: string|null, column: string}>, keys: list<array{table: string|null, column: string}>, json: bool}|null  $columns
     */
    public static function allows(?array $columns, ?string $value = null, string $prefix = ''): bool
    {
        $never = self::entries('query_bindings_never');
        $safe = self::entries('query_bindings_safe');

        if ($columns === null || $columns['columns'] === [] || $never === null || $safe === null) {
            return false;
        }

        $keys = $value === null ? null : JsonKeys::in($value);

        if ($columns['json'] && ($keys === null || json_decode((string) $value) === null)) {
            return false;
        }

        $tables = array_unique(array_column($columns['columns'], 'table'));
        $table = count($tables) === 1 ? $tables[0] : null;
        $names = [
            ...$columns['columns'],
            ...$columns['keys'],
            ...array_map(static fn (string $key) => ['table' => $table, 'column' => DenyRules::fold($key)], $keys ?? []),
        ];

        foreach ($names as $name) {
            // One quoted name can hold a dot, as in "user.email".
            $dot = strrpos($name['column'], '.');
            $isBanned = self::isBanned($name['table'], $name['column'], $never, $prefix)
                || ($dot !== false && self::isBanned(null, substr($name['column'], $dot + 1), $never, $prefix));

            if ($isBanned) {
                return false;
            }
        }

        if (in_array(config(self::CONFIG.'query_bindings_safe'), [null, []], true)) {
            return true;
        }

        foreach ($columns['columns'] as $column) {
            if (! self::isSafe($column['table'], $column['column'], $safe, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{string|null, string}>  $never
     */
    private static function isBanned(?string $table, string $column, array $never, string $prefix): bool
    {
        // The database's text does not say which connection it is about, so every prefix counts.
        $prefixes = [$prefix, ...array_column((array) config('database.connections'), 'prefix')];

        foreach ($never as [$bannedTable, $banned]) {
            if (($banned === $column || $banned === self::EVERY)
                && ($bannedTable === null || $table === null || self::isTable($bannedTable, $table, $prefixes))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{string|null, string}>  $safe
     */
    private static function isSafe(?string $table, string $column, array $safe, string $prefix): bool
    {
        foreach ($safe as [$safeTable, $name]) {
            if ($safeTable === null ? ($name === $column || $name === self::EVERY) : ($table !== null && ($name === $column || $name === self::EVERY) && self::isTable($safeTable, $table, [$prefix]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $prefixes
     */
    private static function isTable(string $entry, string $table, array $prefixes): bool
    {
        if ($entry === $table) {
            return true;
        }

        foreach ($prefixes as $prefix) {
            if (is_string($prefix) && $prefix !== '' && DenyRules::fold($prefix).$entry === $table) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tables exceptions.query_bindings_safe names, as written there but without a schema or quotes.
     *
     * @return list<string>
     */
    public static function safeTables(): array
    {
        $tables = [];

        foreach ((array) config(self::CONFIG.'query_bindings_safe') as $key => $entry) {
            $path = is_string($key) ? self::path($key) : array_slice(self::path(is_string($entry) ? $entry : ''), 0, -1);
            $tables[] = self::tableNamed(end($path) ?: null);
        }

        return array_values(array_unique(array_filter($tables)));
    }

    /** A value cut to exceptions.trace_arg_max_bytes, or null for one that a deny pattern would no longer find once cut. */
    public static function shorten(string $value): ?string
    {
        $max = config(self::CONFIG.'trace_arg_max_bytes', 200);

        if (! is_numeric($max) || (int) $max <= 0 || strlen($value) <= (int) $max) {
            return $value;
        }

        if (FieldList::deniesValue($value, 'exception.message', 'error.exception')) {
            return null;
        }

        $cut = function_exists('mb_strcut') ? mb_strcut($value, 0, (int) $max, 'UTF-8') : substr($value, 0, (int) $max);

        return $cut.sprintf('... [truncated at %d bytes]', $max);
    }

    /**
     * The binding of each placeholder. Null when they do not match up.
     *
     * @param  list<array{type: string, name: string, at: int, length: int, columns: mixed}>  $values
     * @param  array<array-key, mixed>  $bindings
     * @return array<int, mixed>|null
     */
    private static function byPlace(array $values, array $bindings): ?array
    {
        $placeholders = array_filter($values, static fn (array $value) => $value['type'] !== SqlTokens::LITERAL);
        $names = array_unique(array_column(array_filter($placeholders, static fn (array $value) => $value['type'] === SqlTokens::NAMED), 'name'));

        if ($names === []) {
            ksort($bindings);

            return count($placeholders) === count($bindings) && array_is_list($bindings)
                ? array_combine(array_keys($placeholders), $bindings)
                : null;
        }

        $named = [];

        foreach ($bindings as $name => $value) {
            $named[ltrim((string) $name, ':')] = $value;
        }

        if (count($named) !== count($bindings) || count($names) !== count($named) || array_diff($names, array_map(strval(...), array_keys($named))) !== []) {
            return null;
        }

        $placed = [];

        foreach ($placeholders as $i => $placeholder) {
            if ($placeholder['type'] !== SqlTokens::NAMED) {
                return null;
            }

            $placed[$i] = $named[$placeholder['name']];
        }

        return $placed;
    }

    /** A binding as text. Null for null and for what has no text. */
    private static function text(mixed $value): ?string
    {
        try {
            return match (true) {
                $value instanceof BackedEnum => (string) $value->value,
                $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
                is_bool($value) => $value ? '1' : '0',
                is_scalar($value), $value instanceof Stringable => (string) $value,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private static function write(mixed $value): ?string
    {
        $text = self::text($value);

        if ($text === null) {
            return $value === null ? 'null' : null;
        }

        if (is_int($value) || is_float($value) || is_bool($value) || ($value instanceof BackedEnum && is_int($value->value))) {
            return $text;
        }

        $shown = preg_match('//u', $text) === 1 ? self::shorten($text) : null;

        return $shown === null ? null : "'".str_replace("'", "''", $shown)."'";
    }

    /**
     * @return list<array{string|null, string}>|null pairs of table and column; null for a setting that cannot be read
     */
    private static function entries(string $key): ?array
    {
        $setting = config(self::CONFIG.$key) ?? [];

        if (! is_array($setting)) {
            return null;
        }

        $entries = [];

        foreach ($setting as $table => $entry) {
            if (is_string($table)) {
                $path = self::path(DenyRules::fold($table));
                $name = self::tableNamed(end($path));

                if ($entry !== self::EVERY && ! is_array($entry)) {
                    return null;
                }

                foreach ((array) $entry as $column) {
                    if (! is_string($column)) {
                        return null;
                    }

                    $entries[] = [$name, trim(DenyRules::fold($column))];
                }
            } elseif (! is_string($entry) || trim($entry) === '') {
                return null;
            } else {
                $path = self::path(DenyRules::fold($entry));

                // PHP makes a plain entry of '2024' => '*', so on its own it must not open every table.
                if ($path === [self::EVERY] && $key === 'query_bindings_safe') {
                    continue;
                }

                $column = array_pop($path);
                $entries[] = [self::tableNamed(array_pop($path)), $column];
            }
        }

        return $entries;
    }

    /** An asterisk stands for every table, as does no table at all. */
    private static function tableNamed(?string $table): ?string
    {
        return $table === self::EVERY ? null : $table;
    }

    /**
     * @return list<string>
     */
    private static function path(string $name): array
    {
        return array_map(trim(...), explode('.', str_replace(['"', '`', '[', ']'], '', $name)));
    }

    private static function setting(QueryException $e, string $key): ?string
    {
        $connection = ((array) config('database.connections'))[explode('::', (string) $e->getConnectionName())[0]] ?? null;
        $value = $key === 'driver' && method_exists($e, 'getConnectionDetails') ? ($e->getConnectionDetails()['driver'] ?? null) : null;
        $value ??= is_array($connection) ? ($connection[$key] ?? null) : null;

        return is_string($value) ? $value : null;
    }
}
