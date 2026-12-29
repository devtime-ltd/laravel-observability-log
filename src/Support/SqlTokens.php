<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

/**
 * Splits SQL into tokens. Stops at the first place where the reading would be a guess, such as a backslash in a string when the driver is not known.
 *
 * @phpstan-type Token array{type: string, value: string, at: int, length: int, quoted: bool, keep: bool, mayBeName: bool, exact: bool}
 */
final class SqlTokens
{
    public const WORD = 'word';

    public const LITERAL = 'literal';

    public const POSITIONAL = 'positional';

    public const NAMED = 'named';

    public const KEY = 'key';

    public const VARIABLE = 'variable';

    public const OPERATOR = 'operator';

    public const MAX_BYTES = 32768;

    private const PATH_OPERATORS = ['->', '->>', '#>', '#>>', '#-'];

    private const JSON_WRITERS = ['json_set', 'json_insert', 'json_replace', 'json_array_append', 'json_array_insert', 'jsonb_set', 'jsonb_set_lax', 'jsonb_insert', 'jsonb_replace', 'json_modify'];

    private const JSON_READERS = [
        'json_extract', 'json_value', 'json_query', 'json_type', 'json_length', 'json_keys', 'json_remove', 'json_exists', 'json_each', 'json_tree', 'json_array_length',
        'jsonb_extract', 'jsonb_remove', 'jsonb_each', 'jsonb_tree', 'json_extract_path', 'json_extract_path_text', 'jsonb_extract_path', 'jsonb_extract_path_text',
        'jsonb_path_exists', 'jsonb_path_match', 'jsonb_path_query', 'jsonb_path_query_array', 'jsonb_path_query_first', 'openjson',
    ];

    private const TYPES = [
        'char', 'varchar', 'nchar', 'nvarchar', 'character', 'varying', 'binary', 'varbinary', 'bit', 'decimal', 'numeric', 'dec',
        'int', 'integer', 'tinyint', 'smallint', 'mediumint', 'bigint', 'float', 'double', 'real', 'datetime', 'datetime2', 'timestamp', 'time',
    ];

    /**
     * @return array{tokens: list<Token>, comments: list<array{at: int, length: int}>, end: int, complete: bool}
     */
    public static function read(string $sql, ?string $driver = null): array
    {
        $driver = match ($driver) {
            'mariadb' => 'mysql',
            'mysql', 'pgsql', 'sqlite', 'sqlsrv' => $driver,
            default => null,
        };
        $text = substr($sql, 0, self::MAX_BYTES);
        $length = strlen($text);
        $backticks = $driver === 'mysql' || ($driver === null && str_contains($text, '`'));
        $tokens = [];
        $comments = [];
        $at = 0;

        while (true) {
            $at += strspn($text, " \t\n\r\f\v", $at);

            if ($at >= $length) {
                break;
            }

            $token = self::next($text, $at, $driver, $backticks, end($tokens)['type'] ?? '');

            if ($token === null) {
                break;
            }

            [$type, $value, $size] = $token;

            if ($type === 'comment') {
                $comments[] = ['at' => $at, 'length' => $size];
            } else {
                $tokens[] = ['type' => $type, 'value' => $value, 'at' => $at, 'length' => $size, 'quoted' => $token[3] ?? false, 'keep' => false, 'mayBeName' => $token[4] ?? false, 'exact' => self::isExact($type, $value, substr($text, $at, $size))];
            }

            $at += $size;
        }

        $complete = $at >= $length && $length === strlen($sql);

        return ['tokens' => self::markKept($tokens), 'comments' => $comments, 'end' => $complete ? strlen($sql) : $at, 'complete' => $complete];
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3?: bool, 4?: bool}|null
     */
    private static function next(string $sql, int $at, ?string $driver, bool $doubleQuotesHoldStrings, string $before): ?array
    {
        $char = $sql[$at];
        $two = substr($sql, $at, 2);

        if ($two === '--') {
            $spaced = ! isset($sql[$at + 2]) || ctype_space($sql[$at + 2]);

            return match (true) {
                $spaced, in_array($driver, ['pgsql', 'sqlite', 'sqlsrv'], true) => ['comment', '', strcspn($sql, "\r\n", $at)],
                $driver === 'mysql' => [self::OPERATOR, '-', 1],
                default => null,
            };
        }

        if ($two === '/*') {
            $end = strpos($sql, '*/', $at + 2);

            // MySQL runs what is inside /*! */, and PostgreSQL lets comments nest.
            return $end === false || $sql[$at + 2] === '!' || str_contains(substr($sql, $at + 2, $end - $at - 2), '/*')
                ? null
                : ['comment', '', $end + 2 - $at];
        }

        if ($char === '#' && $driver !== 'pgsql' && $driver !== 'sqlsrv') {
            return $doubleQuotesHoldStrings ? ['comment', '', strcspn($sql, "\r\n", $at)] : null;
        }

        if (preg_match('/(?:[nxb]|(e)|u&|_[a-z0-9]+)?+\'/Ai', substr($sql, $at, 32), $match) === 1) {
            return self::string($sql, $at, strlen($match[0]) - 1, ($match[1] ?? '') !== '' ? 'mysql' : $driver);
        }

        if ($char === '"' && $doubleQuotesHoldStrings) {
            return self::string($sql, $at, 0, $driver);
        }

        if ($char === '"' || $char === '`') {
            $name = self::quotedName($sql, $at, $char);

            // Some databases take a name they cannot find as a string.
            if ($char === '"' && $name !== null && $before !== '.' && preg_match('/\A[\p{L}\p{M}\p{N}_$]+\z/u', $name[1]) !== 1
                && preg_match('/\s*+\./A', $sql, $match, 0, $at + $name[2]) !== 1) {
                $name[0] = self::LITERAL;
                $name[4] = true;
            }

            return $name;
        }

        if ($char === '[') {
            $isName = $driver === 'sqlsrv' || $driver === 'sqlite'
                || ($driver === null && preg_match('/\[[a-z_][^\[\]?\'",]*\]/Ai', $sql, $match, 0, $at) === 1);

            return $isName ? self::quotedName($sql, $at, ']') : ['[', '[', 1];
        }

        if ($char === '$' && $driver !== 'mysql') {
            if (preg_match('/\$(?:[a-z_]\w*)?\$/Ai', $sql, $match, 0, $at) !== 1 || ($end = strpos($sql, $match[0], $at + strlen($match[0]))) === false) {
                return null;
            }

            $tag = strlen($match[0]);

            return [self::LITERAL, substr($sql, $at + $tag, $end - $at - $tag), $end + $tag - $at, true];
        }

        if ($char === '?') {
            return $two === '??' ? [self::OPERATOR, '??', 2] : [self::POSITIONAL, '?', 1];
        }

        if ($char === ':') {
            return match (true) {
                $two === '::', $two === ':=' => [self::OPERATOR, $two, 2],
                preg_match('/:([a-z0-9_]+)/Ai', $sql, $match, 0, $at) === 1 => [self::NAMED, $match[1], strlen($match[0])],
                default => null,
            };
        }

        if ($char === '@' && $driver !== 'pgsql') {
            return preg_match('/@@?[\w$.]+/A', $sql, $match, 0, $at) === 1 ? [self::VARIABLE, $match[0], strlen($match[0])] : null;
        }

        if (preg_match('/(?:0x[0-9a-f]+|(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(?![\w$\x80-\xff])/Ai', $sql, $match, 0, $at) === 1) {
            return [self::LITERAL, $match[0], strlen($match[0])];
        }

        $start = $driver === 'mysql' ? 'a-z0-9_$' : ($driver === 'sqlsrv' ? 'a-z_#' : 'a-z_');

        if (preg_match('/['.$start.'\x80-\xff][\w$#\x80-\xff]*/Ai', $sql, $match, 0, $at) === 1) {
            $word = $driver === 'sqlsrv' ? $match[0] : substr($match[0], 0, strcspn($match[0], '#'));

            return [self::WORD, $word, strlen($word)];
        }

        if (preg_match('/->>|->|#>>|#>|#-|&&|\|\||[-=<>!+*\/%^&|~#@]/A', $sql, $match, 0, $at) === 1) {
            return [self::OPERATOR, $match[0], strlen($match[0])];
        }

        return str_contains('().,;]', $char) ? [$char, $char, 1] : null;
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: bool}|null
     */
    private static function string(string $sql, int $at, int $prefix, ?string $driver): ?array
    {
        $quote = $sql[$at + $prefix];
        $from = $at + $prefix + 1;
        $length = strlen($sql);

        for ($i = $from; $i < $length; $i++) {
            $i += strcspn($sql, $quote.'\\', $i);

            if ($i >= $length) {
                return null;
            }

            if ($sql[$i] === '\\') {
                if ($driver === null) {
                    return null;
                }

                $i += $driver === 'mysql' ? 1 : 0;
            } elseif (($sql[$i + 1] ?? '') === $quote) {
                $i++;
            } else {
                return [self::LITERAL, substr($sql, $from, $i - $from), $i + 1 - $at, true];
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: bool}|null
     */
    private static function quotedName(string $sql, int $at, string $close): ?array
    {
        for ($end = strpos($sql, $close, $at + 1); $end !== false; $end = strpos($sql, $close, $end + 2)) {
            if (($sql[$end + 1] ?? '') !== $close) {
                $name = str_replace($close.$close, $close, substr($sql, $at + 1, $end - $at - 1));

                return [self::WORD, $name, $end + 1 - $at, true];
            }
        }

        return null;
    }

    /**
     * Finds the literals that hold no value: JSON paths, the numbers of a limit and the length of a type.
     *
     * @param  list<Token>  $tokens
     * @return list<Token>
     */
    private static function markKept(array $tokens): array
    {
        $callers = [];
        $definesTables = in_array(strtolower($tokens[0]['value'] ?? ''), ['create', 'alter'], true);

        foreach ($tokens as $i => $token) {
            $before = $tokens[$i - 1] ?? null;

            if ($token['type'] === '(') {
                $word = self::word($before);
                $isType = in_array($word, self::TYPES, true)
                    && ($definesTables || $word === 'varying' || self::word($tokens[$i - 2] ?? null) === 'as' || ($tokens[$i - 2]['value'] ?? '') === '::');
                $callers[] = [$isType ? '(type)' : ($before !== null && $before['type'] === self::WORD ? strtolower($before['value']) : ''), 0];
            } elseif ($token['type'] === '[') {
                $callers[] = ['', 0];
            } elseif ($token['type'] === ')' || $token['type'] === ']') {
                array_pop($callers);
            } elseif ($token['type'] === ',' && $callers !== []) {
                $callers[count($callers) - 1][1]++;
            }

            if ($token['type'] !== self::LITERAL) {
                continue;
            }

            [$caller, $argument] = end($callers) ?: ['', 0];
            $afterPath = $before !== null && $before['type'] === self::OPERATOR && in_array($before['value'], self::PATH_OPERATORS, true);

            if ($afterPath || self::isSubscript($tokens, $i) || ($token['quoted'] && self::isPathArgument($caller, $argument, $token['value'], $before))) {
                $tokens[$i]['type'] = self::KEY;
            } elseif (! $token['quoted']) {
                $tokens[$i]['keep'] = $caller === '(type)'
                    || in_array(self::word($before), ['limit', 'offset', 'top'], true)
                    || (in_array(self::word($before), ['next', 'first'], true) && self::word($tokens[$i - 2] ?? null) === 'fetch')
                    || ($before !== null && $before['type'] === ',' && ($tokens[$i - 2]['keep'] ?? false) && $caller !== '(type)');
            }
        }

        return $tokens;
    }

    /** Whether a literal stands for the very text between its quotes: no prefix, no backslash and no quote in it. */
    private static function isExact(string $type, string $value, string $source): bool
    {
        if ($type !== self::LITERAL || ctype_digit($source)) {
            return $type === self::LITERAL;
        }

        return in_array($source[0], ['\'', '"'], true)
            && strlen($source) === strlen($value) + 2
            && strpbrk($value, $source[0].'\\') === false;
    }

    /**
     * Whether a string is the key in data['key'].
     *
     * @param  list<Token>  $tokens
     */
    private static function isSubscript(array $tokens, int $i): bool
    {
        $holder = $tokens[$i - 2] ?? null;

        return $tokens[$i]['quoted'] && ($tokens[$i - 1]['type'] ?? '') === '[' && ($tokens[$i + 1]['type'] ?? '') === ']'
            && in_array($holder['type'] ?? '', [self::WORD, ']', ')'], true) && self::word($holder) !== 'array';
    }

    /** Whether an argument of a JSON function is a path. Null for a function that is not known to take one. */
    public static function takesPath(string $function, int $argument, int $count = 0): ?bool
    {
        return match (true) {
            $function === 'json_modify' => $argument === 1,
            in_array($function, self::JSON_WRITERS, true) => $argument === 1 || ($argument % 2 === 1 && (! str_starts_with($function, 'jsonb_') || $count > 4)),
            in_array($function, self::JSON_READERS, true) => $argument >= 1,
            $function === 'json_contains', $function === 'json_contains_path' => $argument >= 2,
            $function === 'json_search' => $argument >= 4,
            default => null,
        };
    }

    /**
     * @param  Token|null  $before
     */
    private static function isPathArgument(string $caller, int $argument, string $value, ?array $before): bool
    {
        if (($before['type'] ?? '') !== ',' || self::takesPath($caller, $argument, PHP_INT_MAX) !== true) {
            return false;
        }

        return str_contains($caller, '_extract_path')
            || preg_match('/\A(?:(?:lax|strict) +)?\$(?:[.\[][^?()=<>]*)?\z/', $value) === 1
            || ($argument === 1 && str_starts_with($caller, 'jsonb_') && preg_match('/\A\{[^:]*\}\z/', $value) === 1);
    }

    /**
     * @param  Token|null  $token
     */
    private static function word(?array $token): string
    {
        return $token !== null && $token['type'] === self::WORD && ! $token['quoted'] ? strtolower($token['value']) : '';
    }
}
