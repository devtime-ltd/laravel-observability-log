<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;

/** The database's own words about a failure, which can quote a value that was never bound. */
final class DriverMessage
{
    private const QUOTES = '\'"`«»‹›“”„‟‘’‚';

    private const START = '(?<start>[^()='.self::QUOTES.']*?)';

    private const NAME = '(?:\'[\w$.-]+\'|"[\w$.-]+"|`[^\'"`]+`(?:\.`[^\'"`]+`)*)';

    /** Messages that quote names and no value. */
    private const ONLY_NAMES = [
        '(?:Data truncated|Data too long|Out of range value) for column '.self::NAME.' at row \d+',
        'Column '.self::NAME.' cannot be null',
        'Field '.self::NAME.' doesn\'t have a default value',
        'Cannot (?:add or update a child|delete or update a parent) row: a foreign key constraint fails'
            .'(?: \((?:`[^\'"`]+`[., ]*|(?:CONSTRAINT|FOREIGN KEY|REFERENCES|ON DELETE|ON UPDATE|CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION) ?|\((?:`[^\'"`]+`[, ]*)+\) ?)+\))?',
        'Table '.self::NAME.' (?:doesn\'t exist|already exists)',
        'relation "[\w$.-]+" (?:does not exist|already exists)(?:\s+LINE \d+: .*)?',
    ];

    /** The first line of a PostgreSQL message that goes on to quote the row or the key. */
    private const CONSTRAINT = '(?:duplicate key value violates unique constraint "[^"\n]+"'
        .'|conflicting key value violates exclusion constraint "[^"\n]+"'
        .'|(?:insert or update|update or delete) on table "(?<table>[^"\n]+)" violates (?:RESTRICT setting of )?foreign key constraint "[^"\n]+"(?: on table "[^"\n]+")?'
        .'|null value in column "[^"\n]+" of relation "[^"\n]+" violates not-null constraint'
        .'|new row for relation "[^"\n]+" violates check constraint "[^"\n]+")';

    private const HIDDEN = QueryBindings::PLACEHOLDER;

    /** @param  QueryContext|null  $context  what the query that failed says, when it is known */
    public static function clean(string $text, string $mode, ?QueryContext $context = null): string
    {
        if ($mode === QueryBindings::SHOW) {
            return $text;
        }

        if (preg_match('//u', $text) !== 1) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        $context ??= new QueryContext;
        $named = $mode === QueryBindings::NAMED;

        return self::duplicateEntry($text)
            ?? self::valueForColumn($text, $named, $context)
            ?? self::key($text, $named, $context)
            ?? self::onlyNames($text)
            ?? self::unknown($text);
    }

    private static function duplicateEntry(string $text): ?string
    {
        return self::match('Duplicate entry \'.*\' for key (?<key>'.self::NAME.')', $text, static fn (array $match) => 'Duplicate entry '.self::HIDDEN.' for key '.$match['key']);
    }

    private static function valueForColumn(string $text, bool $named, QueryContext $context): ?string
    {
        return self::match(
            'value: \'(?<value>(?:(?!\' for column ).)*+)\' for column (?<column>'.self::NAME.')(?<end> at row \d+)?',
            $text,
            static function (array $match) use ($named, $context) {
                $path = explode('.', DenyRules::fold(str_replace(['`', '"', '\''], '', $match['column'])));
                $column = ['column' => array_pop($path), 'table' => array_pop($path) ?? $context->table];
                $shown = $named ? self::shown(['columns' => [$column], 'keys' => [], 'json' => false], $match['value'], $context) : null;

                return 'value: '.($shown === null ? self::HIDDEN : '\''.$shown.'\'').' for column '.$match['column'].($match['end'] ?? '');
            },
        );
    }

    private static function key(string $text, bool $named, QueryContext $context): ?string
    {
        return self::match(
            '(?<first>'.self::CONSTRAINT.')(?<detail>\s+DETAIL:\s+)(?:Failing row contains \(.*\)\.|Key \((?<columns>.+?)\)=\((?<values>.*)\) (?<end>already exists\.|is (?:not present in|still referenced from) table "[^"\n]+"\.))',
            $text,
            static function (array $match) use ($named, $context) {
                $start = $match['first'].$match['detail'];

                if (($match['columns'] ?? '') === '') {
                    return $start.'Failing row contains ('.self::HIDDEN.').';
                }

                $stated = $match['table'] === '' ? $context->table : DenyRules::fold($match['table']);

                return $start.'Key ('.$match['columns'].')=('.self::keyValues($match['columns'], $match['values'], $stated, $named, $context).') '.$match['end'];
            },
        );
    }

    private static function keyValues(string $list, string $values, ?string $table, bool $named, QueryContext $context): string
    {
        $columns = $named ? QueryReader::columnsOfList($list, $table, 'pgsql') : null;

        if ($columns === null || $columns === []) {
            return self::HIDDEN;
        }

        $parts = count($columns) === 1 ? [$values] : explode(', ', $values);

        // More parts than columns means a value has a comma in it, and which one cannot be told.
        if (count($parts) !== count($columns)) {
            return self::HIDDEN;
        }

        return implode(', ', array_map(
            static fn (string $value, ?array $column) => self::shown($column, $value, $context) ?? self::HIDDEN,
            $parts,
            $columns,
        ));
    }

    /**
     * @param  array{columns: list<array{table: string|null, column: string}>, keys: list<array{table: string|null, column: string}>, json: bool}|null  $columns
     */
    private static function shown(?array $columns, string $value, QueryContext $context): ?string
    {
        return QueryBindings::allows($columns, $value, $context->prefix) && ! $context->hides($value) ? QueryBindings::shorten($value) : null;
    }

    private static function onlyNames(string $text): ?string
    {
        return self::match('(?:'.implode('|', self::ONLY_NAMES).')', $text, static fn (array $match) => (string) preg_replace('/\s+LINE \d+: .*/s', '', $match['rest']));
    }

    /**
     * Leaves out what may hold a value: an excerpt of the query or of the data, everything from the first quote to the last, and everything from the first bracket to the last. A value may hold quotes and brackets of its own.
     */
    private static function unknown(string $text): string
    {
        $text = (string) preg_replace([
            '/\n\h*[\p{L}\p{M}]+\h*\d+\h*\p{L}*\h*[:：][^\n]*/u',
            '/\n\h*\^\h*(?=\n|\z)/',
            '/,\h*[\p{L}\p{M}]+\h*\d+\h*[:：][^\n]*/u',
            '/\bline\h+\d+\h*:[^\n]*/i',
        ], '', $text);

        $text = self::without('/(?<![nN](?=[\'’]t\b))(?<![a-z](?=[\'’]s\b))['.self::QUOTES.']/u', $text, self::HIDDEN);

        return self::without('/[()]/', $text, '('.self::HIDDEN.')');
    }

    /** The text with one mark in the place of everything from the first match to the last, or to the end when there is only one. */
    private static function without(string $marks, string $text, string $mark): string
    {
        $count = preg_match_all($marks, $text, $matches, PREG_OFFSET_CAPTURE);

        if ($count === false || $count === 0) {
            return $count === false ? $mark : $text;
        }

        [, $first] = $matches[0][0];
        [$closing, $last] = end($matches[0]);

        return substr($text, 0, $first).$mark.($count === 1 ? '' : substr($text, $last + strlen($closing)));
    }

    /**
     * @param  callable(array<string, string>): string  $write
     */
    private static function match(string $form, string $text, callable $write): ?string
    {
        return preg_match('/\A'.self::START.'(?<rest>'.$form.')\s*\z/su', $text, $match) === 1 ? $match['start'].$write($match) : null;
    }
}
