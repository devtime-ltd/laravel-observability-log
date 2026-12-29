<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

/**
 * Finds the columns each placeholder and literal of a query is written to or compared with.
 *
 * @phpstan-type Column array{table: string|null, column: string}
 * @phpstan-type Columns array{columns: list<Column>, keys: list<Column>, json: bool} "json" when only a JSON document may be shown
 * @phpstan-type Output array{name: string|null, columns: Columns|null}
 * @phpstan-type Value array{type: string, name: string, at: int, length: int, columns: Columns|null}
 * @phpstan-type Node array{type: string, value: string, quoted: bool, at?: int, nodes?: list<mixed>}
 * @phpstan-type Scope array{tables: list<array{name: string|null, alias: string|null, computed?: bool}>, others: array<string, string|null>, parent: mixed}
 */
final class QueryReader
{
    private const MAX_DEPTH = 32;

    private const NOT_COLUMNS = [
        'all', 'and', 'any', 'array', 'as', 'asc', 'between', 'binary', 'by', 'case', 'cast', 'collate', 'cross', 'default', 'desc', 'distinct',
        'div', 'else', 'end', 'escape', 'exists', 'false', 'filter', 'from', 'group', 'having', 'ilike', 'in', 'inner', 'interval', 'into', 'is',
        'isnull', 'join', 'like', 'limit', 'natural', 'not', 'notnull', 'null', 'nulls', 'offset', 'on', 'or', 'order', 'over', 'partition',
        'regexp', 'rlike', 'row', 'select', 'similar', 'some', 'sounds', 'symmetric', 'then', 'to', 'true', 'unknown', 'using', 'values',
        'when', 'where', 'within', 'xor', 'set', 'union', 'current_date', 'current_time', 'current_timestamp',
    ];

    private const VALUE_WORDS = ['null', 'true', 'false', 'default', 'current_date', 'current_time', 'current_timestamp'];

    private const PREDICATES = ['is', 'in', 'like', 'ilike', 'rlike', 'regexp', 'similar', 'between', 'not', 'sounds'];

    private const BEFORE_OPERANDS = ['and', 'or', 'xor', 'not', 'when', 'between', 'by', 'where', 'on', 'having'];

    private const JSON_OBJECTS = ['json_object', 'jsonb_object', 'json_build_object', 'jsonb_build_object', 'json_objectagg', 'json_object_agg', 'jsonb_object_agg', 'hstore'];

    private const JSON_DOCUMENTS = ['json', 'jsonb', 'to_json', 'to_jsonb', 'json_patch', 'jsonb_patch', 'json_merge', 'json_merge_patch', 'json_merge_preserve'];

    private const FUNCTIONS = [
        'lower', 'upper', 'initcap', 'trim', 'ltrim', 'rtrim', 'btrim', 'concat', 'concat_ws', 'coalesce', 'ifnull', 'nullif', 'isnull', 'nvl', 'if', 'iif',
        'substring', 'substr', 'left', 'right', 'lpad', 'rpad', 'length', 'char_length', 'len', 'replace', 'reverse', 'position', 'unaccent', 'cast', 'convert',
        'text', 'varchar', 'date', 'date_trunc', 'date_part', 'date_format', 'to_char', 'to_date', 'year', 'month', 'day', 'time', 'extract', 'strftime', 'now',
        'abs', 'round', 'floor', 'ceil', 'ceiling', 'greatest', 'least', 'count', 'sum', 'min', 'max', 'avg',
        'to_tsvector', 'to_tsquery', 'plainto_tsquery', 'phraseto_tsquery', 'websearch_to_tsquery', 'similarity', 'match',
    ];

    private const DATE_PARTS = ['year', 'quarter', 'month', 'week', 'day', 'hour', 'minute', 'second', 'epoch', 'dow', 'doy', 'isodow', 'isoyear'];

    private const TYPE_WORDS = ['varying', 'precision', 'with', 'without', 'time', 'zone'];

    private const JOIN_WORDS = ['join', 'inner', 'left', 'right', 'full', 'cross', 'natural', 'outer', 'straight_join', 'apply'];

    private const CLAUSES = [
        'select', 'from', 'where', 'group', 'having', 'order', 'limit', 'offset', 'fetch', 'for', 'window', 'returning', 'into', 'option', 'lock',
    ];

    private const LIMIT_WORDS = ['all', 'null', 'offset', 'row', 'rows', 'only', 'next', 'first', 'with', 'ties', 'percent'];

    private const SET_OPERATORS = ['union', 'intersect', 'except', 'minus'];

    /** @var array<int, Columns> by the token's place in the query */
    private array $told = [];

    /** @var array<string, list<Columns|null>> */
    private array $aliases = [];

    /** @var array<string, bool> whether the columns of a common table can be followed by name */
    private array $derived = [];

    /** @var array<string, list<Columns|null>> */
    private array $knownAliases = [];

    /** The one table the statement reads or writes. */
    private ?string $table = null;

    /**
     * Every placeholder and literal in order. "columns" is null where they cannot be told, which is all of them when "readable" is false. "table" is the one table the whole statement reads or writes. The query was split as far as "end".
     *
     * @return array{values: list<Value>, comments: list<array{at: int, length: int}>, table: string|null, readable: bool, end: int}
     */
    public static function read(string $sql, ?string $driver = null): array
    {
        $split = SqlTokens::read($sql, $driver);
        $reader = new self;
        $told = [];
        $readable = $split['complete'];

        if ($readable) {
            try {
                $told = $reader->columnsByPlace($split['tokens']);
            } catch (UnreadableQuery) {
                $readable = false;
                $reader->table = null;
            }
        }

        $values = [];

        foreach ($split['tokens'] as $token) {
            if (self::isValue($token) && ! $token['keep']) {
                $values[] = [
                    'type' => $token['type'],
                    'name' => $token['value'],
                    'at' => $token['at'],
                    'length' => $token['length'],
                    'columns' => self::isOpaque($token, $sql) ? null : ($told[$token['at']] ?? null),
                ];
            }
        }

        return ['values' => $values, 'comments' => $split['comments'], 'table' => $reader->table, 'readable' => $readable, 'end' => $split['end']];
    }

    /**
     * The columns of each part of a list such as "team_id, lower(email)".
     *
     * @return list<Columns|null>|null
     */
    public static function columnsOfList(string $list, ?string $table = null, ?string $driver = null): ?array
    {
        $split = SqlTokens::read($list, $driver);

        if (! $split['complete']) {
            return null;
        }

        try {
            $scope = self::scope([['name' => $table, 'alias' => null]]);
            $reader = new self;

            return array_map(static fn (array $part) => $reader->columnsIn($part, $scope), self::split(self::tree($split['tokens']), ','));
        } catch (UnreadableQuery) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $tokens
     * @return array<int, Columns>
     */
    private function columnsByPlace(array $tokens): array
    {
        $nodes = self::tree($tokens);

        // A column can be read through an alias that is only named further on.
        $this->statement($nodes, null);
        $this->knownAliases = $this->aliases;
        $this->aliases = [];
        $this->told = [];
        $this->statement($nodes, null);

        return $this->told;
    }

    /**
     * @param  list<array<string, mixed>>  $tokens
     * @return list<Node>
     */
    private static function tree(array $tokens): array
    {
        $stack = [];
        $nodes = [];

        foreach ($tokens as $token) {
            if ($token['type'] === '(' || $token['type'] === '[') {
                $stack[] = [$token['type'], $nodes];
                $nodes = [];

                if (count($stack) > self::MAX_DEPTH) {
                    throw new UnreadableQuery;
                }
            } elseif ($token['type'] === ')' || $token['type'] === ']') {
                [$opened, $outer] = array_pop($stack) ?? ['', []];

                if ($opened !== ($token['type'] === ')' ? '(' : '[')) {
                    throw new UnreadableQuery;
                }

                $outer[] = ['type' => $opened, 'value' => '', 'quoted' => false, 'nodes' => $nodes];
                $nodes = $outer;
            } else {
                $nodes[] = $token;
            }
        }

        if ($stack !== []) {
            throw new UnreadableQuery;
        }

        return $nodes;
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope|null  $parent
     * @return array{outputs: list<Output>|null, followed: bool} what a query gives, and whether each of its columns can be followed by name
     */
    private function statement(array $nodes, ?array $parent): array
    {
        while ($nodes !== [] && end($nodes)['type'] === ';') {
            array_pop($nodes);
        }

        if (array_filter($nodes, static fn (array $node) => $node['type'] === ';') !== []) {
            throw new UnreadableQuery;
        }

        if (self::word($nodes[0] ?? null) === 'with') {
            $nodes = $this->commonTables($nodes);
        }

        if (self::isQuery($nodes[0] ?? null)) {
            return $this->union($nodes, $parent);
        }

        if (self::word($nodes[0] ?? null) === 'select') {
            return $this->union($nodes, $parent);
        }

        match (self::word($nodes[0] ?? null)) {
            'insert', 'replace' => $this->insert(array_slice($nodes, 1)),
            'update' => $this->update(array_slice($nodes, 1)),
            'delete' => $this->delete(array_slice($nodes, 1)),
            'values' => null,
            default => throw new UnreadableQuery,
        };

        return ['outputs' => null, 'followed' => false];
    }

    /**
     * @param  list<Node>  $nodes
     * @return list<Node> the statement that uses the tables
     */
    private function commonTables(array $nodes): array
    {
        $i = self::word($nodes[1] ?? null) === 'recursive' ? 2 : 1;

        while (true) {
            $name = $nodes[$i] ?? null;
            $i++;

            if (($name['type'] ?? null) !== SqlTokens::WORD || self::word($nodes[$i] ?? null) !== 'as') {
                throw new UnreadableQuery;
            }

            $i++;

            while (in_array(self::word($nodes[$i] ?? null), ['not', 'materialized'], true)) {
                $i++;
            }

            if (($nodes[$i]['type'] ?? null) !== '(') {
                throw new UnreadableQuery;
            }

            $name = self::fold($name['value']);
            $this->derived[$name] = true;
            $this->derived[$name] = $this->statement($nodes[$i]['nodes'], self::scope([]))['followed'];
            $i++;

            if (($nodes[$i]['type'] ?? null) !== ',') {
                return array_slice($nodes, $i);
            }

            $i++;
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope|null  $parent
     * @return array{outputs: list<Output>|null, followed: bool}
     */
    private function union(array $nodes, ?array $parent): array
    {
        $parts = [[]];

        foreach ($nodes as $i => $node) {
            if (in_array(self::word($node), self::SET_OPERATORS, true) && ! self::isPartOfName($nodes, $i)) {
                $parts[] = [];
            } elseif (end($parts) !== [] || count($parts) === 1 || ! in_array(self::word($node), ['all', 'distinct'], true)) {
                $parts[count($parts) - 1][] = $node;
            }
        }

        $results = [];

        foreach ($parts as $part) {
            if (self::word($part[0] ?? null) === 'select') {
                $results[] = $this->select($part, $parent, count($parts) > 1);
            } elseif (self::isQuery($part[0] ?? null)) {
                $results[] = $this->statement($part[0]['nodes'], $parent);
                $rest = self::clauses(array_slice($part, 1), ['order', 'limit', 'offset', 'fetch']);
                $this->tell($rest['order'] ?? [], null, self::scope([], $parent));
                $this->tail(array_diff_key($rest, ['order' => 1]), self::scope([], $parent));
            } else {
                throw new UnreadableQuery;
            }
        }

        return count($results) === 1 ? $results[0] : $this->joined($results);
    }

    /**
     * A union takes its names from the first query and its values from all of them.
     *
     * @param  list<array{outputs: list<Output>|null, followed: bool}>  $results
     * @return array{outputs: list<Output>|null, followed: bool}
     */
    private function joined(array $results): array
    {
        $names = $results[0]['outputs'];

        foreach ($results as $result) {
            if ($names === null || $result['outputs'] === null || count($result['outputs']) !== count($names)) {
                return ['outputs' => null, 'followed' => false];
            }
        }

        foreach ($names as $i => $output) {
            foreach ($output['name'] === null ? [] : $results as $result) {
                $this->aliases[$output['name']][] = $result['outputs'][$i]['columns'];
            }
        }

        return ['outputs' => $names, 'followed' => ! in_array(null, array_column($names, 'name'), true)];
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope|null  $parent
     * @return array{outputs: list<Output>|null, followed: bool}
     */
    private function select(array $nodes, ?array $parent, bool $inUnion = false): array
    {
        $clauses = self::clauses($nodes, self::CLAUSES);
        $scope = $this->from($clauses['from'] ?? [], $parent);

        $this->table = $parent === null ? self::onlyTable($scope) : $this->table;
        $outputs = $this->projection($clauses['select'], $scope);

        if ($inUnion) {
            $this->tell($clauses['order'] ?? [], null, $scope);
            unset($clauses['order']);
        }

        $this->tail(array_diff_key($clauses, ['select' => 1, 'from' => 1]), $scope);

        return ['outputs' => $outputs, 'followed' => $outputs !== null || ! in_array(true, array_column($scope['tables'], 'computed'), true)];
    }

    /**
     * @param  array<string, list<Node>>  $clauses
     * @param  Scope  $scope
     */
    private function tail(array $clauses, array $scope): void
    {
        foreach ($clauses as $name => $nodes) {
            match ($name) {
                'where', 'having' => $this->conditions($nodes, $scope),
                'group', 'order' => $this->each(array_slice($nodes, 1), $scope),
                'limit', 'offset', 'fetch' => $this->limit($nodes),
                'set' => $this->assignments($nodes, $scope),
                'returning', 'output' => $this->projection($nodes, $scope),
                'for', 'window', 'into', 'option', 'lock' => null,
                default => throw new UnreadableQuery,
            };
        }
    }

    /**
     * @param  list<Node>  $nodes
     */
    private function insert(array $nodes): void
    {
        $i = 0;

        while (in_array(self::word($nodes[$i] ?? null), ['ignore', 'low_priority', 'high_priority', 'delayed', 'or', 'replace', 'abort', 'rollback', 'fail'], true)) {
            $i++;
        }

        $i += self::word($nodes[$i] ?? null) === 'into' ? 1 : 0;
        [$table, $i] = self::name($nodes, $i);
        $others = ['excluded' => $table, 'inserted' => $table];

        if (self::word($nodes[$i] ?? null) === 'as') {
            $others[self::fold($nodes[$i + 1]['value'] ?? '')] = $table;
            $i += 2;
        }

        $columns = null;

        if (($nodes[$i]['type'] ?? null) === '(' && ! self::isQuery($nodes[$i])) {
            $columns = [];

            foreach (self::split($nodes[$i]['nodes'], ',') as $part) {
                [$column, $end] = self::name($part, 0);

                if ($end !== count($part)) {
                    throw new UnreadableQuery;
                }

                $columns[] = ['table' => $table, 'column' => $column];
            }

            $i++;
        }

        [$rows, $rest] = self::beforeInsertTail(array_slice($nodes, $i));

        while ($rows !== [] && ! in_array(self::word($rows[0]), ['values', 'value', 'select', 'with', 'set', 'default'], true) && ! self::isQuery($rows[0])) {
            if (self::isValue($rows[0])) {
                throw new UnreadableQuery;
            }

            array_shift($rows);
        }

        $scope = self::scope([['name' => $table, 'alias' => null]], null, $others);

        switch (self::word($rows[0] ?? null)) {
            case 'values':
            case 'value':
                $alias = $this->rows(array_slice($rows, 1), $columns, $scope);

                if ($alias !== null) {
                    $scope['others'][$alias] = $table;
                }

                break;
            case 'set':
                $this->assignments(array_slice($rows, 1), $scope);

                break;
            case 'default':
                break;
            default:
                $this->statement($rows, null);
        }

        $this->insertTail($rest, $scope);
        $this->table = $table;
    }

    /**
     * @param  list<Node>  $nodes
     * @return array{list<Node>, list<Node>}
     */
    private static function beforeInsertTail(array $nodes): array
    {
        foreach ($nodes as $i => $node) {
            if (self::word($node) === 'returning'
                || (self::word($node) === 'on' && in_array(self::word($nodes[$i + 1] ?? null), ['duplicate', 'conflict'], true))) {
                return [array_slice($nodes, 0, $i), array_slice($nodes, $i)];
            }
        }

        return [$nodes, []];
    }

    /**
     * @param  list<Node>  $nodes
     * @param  list<Column>|null  $columns
     * @param  Scope  $scope
     * @return string|null the alias given to the rows
     */
    private function rows(array $nodes, ?array $columns, array $scope): ?string
    {
        $alone = array_map(static fn (array $column) => ['columns' => [$column], 'keys' => [], 'json' => false], $columns ?? []);

        foreach ($nodes as $i => $node) {
            if ($node['type'] === ',' || self::word($node) === 'row') {
                continue;
            }

            if (self::word($node) === 'as' && count($nodes) === $i + 2 && $nodes[$i + 1]['type'] === SqlTokens::WORD) {
                return self::fold($nodes[$i + 1]['value']);
            }

            if ($node['type'] !== '(') {
                throw new UnreadableQuery;
            }

            $cells = self::split($node['nodes'], ',');
            $matched = $columns !== null && count($cells) === count($columns);

            foreach ($cells as $n => $cell) {
                $this->tell($cell, match (true) {
                    ! $matched => null,
                    count($cell) === 1 && self::isValue($cell[0]) && ! $cell[0]['mayBeName'] => $alone[$n],
                    default => $this->columnsIn($cell, $scope, [$columns[$n]], true),
                }, $scope);
            }
        }

        return null;
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     */
    private function insertTail(array $nodes, array $scope): void
    {
        $words = array_map(self::word(...), $nodes);

        if ($nodes === [] || $words[0] === 'returning') {
            return;
        }

        if ($words[1] === 'duplicate') {
            if (array_slice($words, 2, 2) !== ['key', 'update']) {
                throw new UnreadableQuery;
            }

            $this->assignments(array_slice($nodes, 4), $scope);

            return;
        }

        $do = array_search('do', $words, true);

        if ($do === false) {
            throw new UnreadableQuery;
        }

        $target = array_search('where', array_slice($words, 0, $do), true);

        if ($target !== false) {
            $this->conditions(array_slice($nodes, $target + 1, $do - $target - 1), $scope);
        }

        if (($words[$do + 1] ?? '') === 'update') {
            $this->tail(self::clauses(array_slice($nodes, $do + 2), ['set', 'where', 'returning']), $scope);
        }
    }

    /**
     * @param  list<Node>  $nodes
     */
    private function update(array $nodes): void
    {
        while (in_array(self::word($nodes[0] ?? null), ['low_priority', 'ignore'], true)) {
            array_shift($nodes);
        }

        $set = array_search('set', array_map(self::word(...), $nodes), true);

        if ($set === false) {
            throw new UnreadableQuery;
        }

        $clauses = self::clauses(array_slice($nodes, $set), ['set', 'output', 'from', 'where', 'order', 'limit', 'returning', 'option']);
        $tables = array_slice($nodes, 0, $set);
        $from = $clauses['from'] ?? [];

        $scope = $this->from($from === [] ? $tables : [...$tables, ['type' => ',', 'value' => ',', 'quoted' => false], ...$from], null);

        $this->table = self::onlyTable($scope);
        $this->tail(array_diff_key($clauses, ['from' => 1]), $scope);
    }

    /**
     * @param  list<Node>  $nodes
     */
    private function delete(array $nodes): void
    {
        $from = array_search('from', array_map(self::word(...), $nodes), true);

        if ($from === false) {
            throw new UnreadableQuery;
        }

        $clauses = self::clauses(array_slice($nodes, $from), ['from', 'output', 'using', 'where', 'order', 'limit', 'returning', 'option']);
        $tables = $clauses['from'];

        if (isset($clauses['using'])) {
            $tables = [...$tables, ['type' => ',', 'value' => ',', 'quoted' => false], ...$clauses['using']];
        }

        $scope = $this->from($tables, null);
        $this->table = self::onlyTable($scope);
        $this->tail(array_diff_key($clauses, ['from' => 1, 'using' => 1]), $scope);
    }

    /**
     * @param  list<Node>  $nodes  beginning with a clause
     * @param  list<string>  $known
     * @return array<string, list<Node>>
     */
    private static function clauses(array $nodes, array $known): array
    {
        $clauses = [];
        $open = null;

        foreach ($nodes as $i => $node) {
            $word = self::word($node);

            if (in_array($word, $known, true) && ! self::isPartOfName($nodes, $i) && self::opensClause($word, $nodes, $i)) {
                if (isset($clauses[$word])) {
                    throw new UnreadableQuery;
                }

                $open = $word;
                $clauses[$open] = [];
            } elseif ($open === null) {
                throw new UnreadableQuery;
            } else {
                $clauses[$open][] = $node;
            }
        }

        return $clauses;
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function opensClause(string $word, array $nodes, int $i): bool
    {
        $next = $nodes[$i + 1] ?? null;

        return match ($word) {
            'from' => self::word($nodes[$i - 1] ?? null) !== 'distinct',
            'group', 'order' => self::word($next) === 'by',
            'window' => self::word($nodes[$i + 2] ?? null) === 'as',
            'lock' => self::word($next) === 'in',
            'option' => ($next['type'] ?? null) === '(',
            'using' => ($next['type'] ?? null) === SqlTokens::WORD,
            default => true,
        };
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope|null  $parent
     * @return Scope
     */
    private function from(array $nodes, ?array $parent): array
    {
        $tables = [];
        $queries = [];
        $conditions = [];
        $this->tables($nodes, $tables, $queries, $conditions);
        $scope = self::scope($tables, $parent);

        foreach ($queries as $i => $query) {
            $scope['tables'][$i]['computed'] = ! $this->statement($query, $scope)['followed'];
        }

        foreach ($conditions as $condition) {
            $this->conditions($condition, $scope);
        }

        return $scope;
    }

    /**
     * @param  list<Node>  $nodes
     * @param  list<array{name: string|null, alias: string|null, computed?: bool}>  $tables
     * @param  array<int, list<Node>>  $queries  by the place of the table they make
     * @param  list<list<Node>>  $conditions
     */
    private function tables(array $nodes, array &$tables, array &$queries, array &$conditions): void
    {
        $count = count($nodes);
        $i = 0;

        while ($i < $count) {
            while (in_array(self::word($nodes[$i] ?? null), ['lateral', 'only', ...self::JOIN_WORDS], true) || ($nodes[$i]['type'] ?? null) === ',') {
                $i++;
            }

            $node = $nodes[$i] ?? null;

            if ($node === null) {
                throw new UnreadableQuery;
            }

            if ($node['type'] === '(' && ! self::isQuery($node)) {
                $this->tables($node['nodes'], $tables, $queries, $conditions);
                $i++;
            } else {
                $name = null;
                $computed = false;

                if ($node['type'] === '(') {
                    $queries[count($tables)] = $node['nodes'];
                    $i++;
                } else {
                    [$name, $i] = self::name($nodes, $i);

                    if (($nodes[$i]['type'] ?? null) === '(') {
                        $name = null;
                        $computed = true;
                        $i++;
                    }
                }

                $as = self::word($nodes[$i] ?? null) === 'as';
                $i += $as ? 1 : 0;
                $alias = null;

                if (($nodes[$i]['type'] ?? null) === SqlTokens::WORD
                    && ($as || ! in_array(self::word($nodes[$i]), ['on', 'using', 'use', 'force', 'ignore', 'with', ...self::JOIN_WORDS], true))) {
                    $alias = self::fold($nodes[$i]['value']);
                    $i++;
                }

                $tables[] = isset($this->derived[$name ?? ''])
                    ? ['name' => null, 'alias' => $alias ?? $name, 'computed' => ! $this->derived[$name]]
                    : ['name' => $name, 'alias' => $alias, 'computed' => $computed];
            }

            $i = self::afterHints($nodes, $i);

            if (self::word($nodes[$i] ?? null) === 'using' && ($nodes[$i + 1]['type'] ?? null) === '(') {
                $i += 2;
            } elseif (self::word($nodes[$i] ?? null) === 'on') {
                $start = ++$i;

                while ($i < $count && ! self::startsTable($nodes, $i)) {
                    $i++;
                }

                $conditions[] = array_slice($nodes, $start, $i - $start);
            }

            if ($i < $count && ! self::startsTable($nodes, $i)) {
                throw new UnreadableQuery;
            }
        }
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function afterHints(array $nodes, int $i): int
    {
        while (in_array(self::word($nodes[$i] ?? null), ['use', 'force', 'ignore', 'with'], true)) {
            $i++;

            while (in_array(self::word($nodes[$i] ?? null), ['index', 'key', 'for', 'join', 'order', 'group', 'by'], true)) {
                $i++;
            }

            if (($nodes[$i]['type'] ?? null) !== '(') {
                throw new UnreadableQuery;
            }

            $i++;
        }

        return $i;
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function startsTable(array $nodes, int $i): bool
    {
        // left() and right() are functions as well.
        return $nodes[$i]['type'] === ','
            || (in_array(self::word($nodes[$i]), self::JOIN_WORDS, true)
                && ! self::isPartOfName($nodes, $i)
                && (($nodes[$i + 1]['type'] ?? null) !== '(' || ! in_array(self::word($nodes[$i]), ['left', 'right'], true)));
    }

    /**
     * Notes what each selected name stands for. What a query selects is not tied to a column, so its own values are left untold.
     *
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     * @return list<Output>|null null when the columns are not all named, as with an asterisk
     */
    private function projection(array $nodes, array $scope): ?array
    {
        $outputs = [];
        $named = true;

        foreach (self::split($nodes, ',') as $part) {
            [$alias, $expression] = self::alias($part);

            while (in_array(self::word($expression[0] ?? null), ['distinct', 'all'], true)) {
                array_shift($expression);
            }

            $columns = $this->columnsIn($expression, $scope);
            $isName = self::isName($expression);
            $last = end($expression) ?: null;
            $named = $named && ($last['value'] ?? '') !== '*';

            // An expression with no alias may take the name of its function.
            $name = $alias ?? ($isName ? $last['value'] : (self::functionOf($expression) ?: null));

            if ($name !== null && ($alias !== null || ! $isName || $columns === null)) {
                $this->aliases[self::fold($name)][] = $columns;
            }

            $outputs[] = ['name' => $alias !== null || $isName ? self::fold($name) : null, 'columns' => $columns];
            $this->tell($part, null, $scope);
        }

        return $named ? $outputs : null;
    }

    /**
     * @param  list<Node>  $part
     * @return array{string|null, list<Node>} the alias of a selected expression, and the expression
     */
    private static function alias(array $part): array
    {
        $last = end($part);
        $before = $part[count($part) - 2] ?? null;

        if (count($part) > 2 && $part[0]['type'] === SqlTokens::WORD && $part[1]['type'] === SqlTokens::OPERATOR && $part[1]['value'] === '=') {
            return [$part[0]['value'], array_slice($part, 2)];
        }

        $isWord = $last['type'] === SqlTokens::WORD;
        $isString = $last['type'] === SqlTokens::LITERAL && $last['quoted'];

        if ($isString && $before !== null && ! $last['exact']) {
            throw new UnreadableQuery;
        }

        if ($before === null || (! $isWord && ! $isString)) {
            return [null, $part];
        }

        if (self::word($before) === 'as') {
            return [$last['value'], array_slice($part, 0, -2)];
        }

        $isAlias = ! in_array(self::word($last), self::NOT_COLUMNS, true)
            && ! in_array($before['type'], ['.', SqlTokens::OPERATOR], true)
            && (self::word($before) === 'end' || ! in_array(self::word($before), self::NOT_COLUMNS, true));

        return $isAlias ? [$last['value'], array_slice($part, 0, -1)] : [null, $part];
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function isName(array $nodes): bool
    {
        foreach ($nodes as $i => $node) {
            if ($node['type'] !== ($i % 2 === 0 ? SqlTokens::WORD : '.')) {
                return false;
            }
        }

        return count($nodes) % 2 === 1;
    }

    /**
     * @param  list<Node>  $nodes
     */
    private function limit(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node['type'] === '(') {
                $this->limit($node['nodes']);
            } elseif ($node['type'] !== ',' && ! self::isValue($node) && ! in_array(self::word($node), self::LIMIT_WORDS, true)) {
                throw new UnreadableQuery;
            }
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     */
    private function assignments(array $nodes, array $scope): void
    {
        foreach (self::split($nodes, ',') as $part) {
            $assigns = array_filter($part, static fn (array $node) => $node['type'] === SqlTokens::OPERATOR && in_array($node['value'], ['=', ':='], true)) !== [];

            $this->tell($part, $assigns ? $this->columnsIn($part, $scope, [], true) : null, $scope);
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     */
    private function each(array $nodes, array $scope): void
    {
        foreach (self::split($nodes, ',') as $part) {
            $this->conditions($part, $scope);
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     */
    private function conditions(array $nodes, array $scope): void
    {
        $part = [];
        $betweens = 0;
        $cases = 0;

        foreach ($nodes as $i => $node) {
            $word = self::isPartOfName($nodes, $i) ? '' : self::word($node);
            $cases += ['case' => 1, 'end' => -1][$word] ?? 0;
            $cases = max(0, $cases);
            $betweens += $word === 'between' && $cases === 0 ? 1 : 0;

            if ($cases === 0 && $word === 'and' && $betweens > 0) {
                $betweens--;
            } elseif ($cases === 0 && in_array($word, ['and', 'or', 'xor'], true)) {
                $this->condition($part, $scope);
                $part = [];
                $betweens = 0;

                continue;
            }

            $part[] = $node;
        }

        $this->condition($part, $scope);
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     */
    private function condition(array $nodes, array $scope): void
    {
        while (in_array(self::word($nodes[0] ?? null), ['not', 'exists'], true)) {
            array_shift($nodes);
        }

        if (count($nodes) === 1 && $nodes[0]['type'] === '(') {
            self::isQuery($nodes[0])
                ? $this->statement($nodes[0]['nodes'], $scope)
                : $this->conditions($nodes[0]['nodes'], $scope);

            return;
        }

        $this->tell($nodes, $this->columnsIn($nodes, $scope), $scope);
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Columns|null  $columns
     * @param  Scope  $scope
     */
    private function tell(array $nodes, ?array $columns, array $scope): void
    {
        foreach ($nodes as $node) {
            if (self::isQuery($node)) {
                $this->statement($node['nodes'], $scope);
            } elseif (isset($node['nodes'])) {
                $this->tell($node['nodes'], $columns, $scope);
            } elseif ($columns !== null && self::isValue($node)) {
                $this->told[$node['at']] = $columns;
            }
        }
    }

    /**
     * Every column an expression mentions, or null when one of them cannot be told.
     *
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     * @param  list<Column>  $target  the column the expression is written to
     * @return Columns|null
     */
    private function columnsIn(array $nodes, array $scope, array $target = [], bool $assigned = false): ?array
    {
        $columns = $target;
        $keys = [];
        $json = false;

        if (! $this->collect($nodes, $scope, $assigned, $columns, $keys, $json)) {
            return null;
        }

        $seen = [];

        for ($i = count($target); $i < count($columns); $i++) {
            $name = $columns[$i]['column'];

            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;

            foreach ($this->knownAliases[$name] ?? [] as $aliased) {
                if ($aliased === null) {
                    return null;
                }

                array_push($columns, ...$aliased['columns']);
                array_push($keys, ...array_column($aliased['keys'], 'column'));
                $json = $json || $aliased['json'];
            }
        }

        if ($columns === [] || ($target === [] && self::mayBeComputed($columns, $scope))) {
            return null;
        }

        $table = count(array_unique(array_column($columns, 'table'))) === 1 ? $columns[0]['table'] : null;

        return [
            'columns' => array_values(array_unique($columns, SORT_REGULAR)),
            'keys' => array_map(static fn (string $key) => ['table' => $table, 'column' => $key], array_values(array_unique($keys))),
            'json' => $json,
        ];
    }

    /**
     * Whether a column may come from a function in the place of a table, such as json_each(data), which gives it a name of its own.
     *
     * @param  list<Column>  $columns
     * @param  Scope|null  $scope
     */
    private static function mayBeComputed(array $columns, ?array $scope): bool
    {
        if (! in_array(null, array_column($columns, 'table'), true)) {
            return false;
        }

        for (; $scope !== null; $scope = $scope['parent']) {
            if (in_array(true, array_column($scope['tables'], 'computed'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Node>  $nodes
     * @param  Scope  $scope
     * @param  list<Column>  $columns
     * @param  list<string>  $keys
     */
    private function collect(array $nodes, array $scope, bool $assigned, array &$columns, array &$keys, bool &$json): bool
    {
        $count = count($nodes);

        for ($i = 0; $i < $count; $i++) {
            $node = $nodes[$i];

            if (self::isQuery($node) || $node['type'] === SqlTokens::VARIABLE || ($node['mayBeName'] ?? false)) {
                return false;
            }

            if ($node['type'] === '[' && ($nodes[$i - 1]['type'] ?? null) === SqlTokens::WORD && self::word($nodes[$i - 1]) !== 'array' && self::holdsUnreadKey($node['nodes'])) {
                return false;
            }

            if (isset($node['nodes'])) {
                if (! $this->collect($node['nodes'], $scope, $assigned, $columns, $keys, $json)) {
                    return false;
                }

                continue;
            }

            if ($node['type'] === SqlTokens::LITERAL && self::isPartOfDocument($node)) {
                return false;
            }

            if ($node['type'] === SqlTokens::KEY) {
                if (! self::isPlainName($node) || str_contains($node['value'], '*') || in_array($nodes[$i + 1]['type'] ?? null, [SqlTokens::LITERAL, SqlTokens::KEY], true)) {
                    return false;
                }

                array_push($keys, ...self::keysIn($node, $nodes[$i - 1] ?? null));

                continue;
            }

            if ($node['type'] === SqlTokens::OPERATOR && in_array($node['value'], ['->', '->>', '#>', '#>>', '#-'], true)
                && ($nodes[$i + 1]['type'] ?? null) !== SqlTokens::KEY) {
                return false;
            }

            if ($node['value'] === '::' && $node['type'] === SqlTokens::OPERATOR) {
                $i = self::afterType($nodes, $i + 1);

                continue;
            }

            if ($node['type'] !== SqlTokens::WORD) {
                continue;
            }

            $word = self::word($node);
            $next = $nodes[$i + 1] ?? null;

            if (($next['type'] ?? null) === '.') {
                $path = [$node['value']];

                while (($nodes[$i + 1]['type'] ?? null) === '.') {
                    $part = $nodes[$i + 2] ?? null;

                    if (($part['type'] ?? null) !== SqlTokens::WORD) {
                        return false;
                    }

                    $path[] = $part['value'];
                    $i += 2;
                }

                if (($nodes[$i + 1]['type'] ?? null) === '(') {
                    $function = strtolower(array_pop($path));

                    if (! self::isKnownFunction($function) || ! self::readsFunction($function, $nodes[$i + 1]['nodes'], $keys, $json)) {
                        return false;
                    }
                } else {
                    $column = self::fold(array_pop($path));

                    if (str_contains($column, '(')) {
                        return false;
                    }

                    $columns[] = ['table' => $this->tableOf(self::fold(array_pop($path)), $scope), 'column' => $column];
                }

                continue;
            }

            if (self::isReservedColumn($word, $nodes[$i - 1] ?? null, $next)) {
                return false;
            }

            if ($i === 0 && in_array($word, self::DATE_PARTS, true) && self::word($next) === 'from') {
                continue;
            }

            if ($word === 'case' && ! $assigned) {
                return false;
            }

            if ($word === 'against' && ($next['type'] ?? null) === '(') {
                $i++;

                if (array_filter($next['nodes'], static fn (array $inner) => $inner['quoted'] && $inner['type'] === SqlTokens::WORD) !== []) {
                    return false;
                }

                continue;
            }

            if (in_array($word, ['as', 'using', 'collate'], true)) {
                $i = self::afterType($nodes, $i + 1);

                continue;
            }

            if ($word === 'interval' && self::isValue($next)) {
                $i += ($nodes[$i + 2]['type'] ?? null) === SqlTokens::WORD ? 2 : 1;

                continue;
            }

            if ($word === 'at' && self::word($next) === 'time') {
                $i += 2;

                continue;
            }

            if (($next['type'] ?? null) === '(') {
                $function = strtolower($node['value']);
                $isKeyword = $word !== '' && in_array($word, self::NOT_COLUMNS, true);

                if ((! $isKeyword && ! self::isKnownFunction($function)) || ! self::readsFunction($function, $next['nodes'], $keys, $json)) {
                    return false;
                }

                continue;
            }

            if ($word !== '' && in_array($word, self::NOT_COLUMNS, true)) {
                continue;
            }

            $name = self::fold($node['value']);

            if (self::isTable($name, $scope) || str_contains($name, '(')) {
                return false;
            }

            $columns[] = ['table' => self::onlyTable($scope), 'column' => $name];
        }

        return true;
    }

    /**
     * Whether the columns and keys a function is given can be told. Notes the keys.
     *
     * @param  list<Node>  $arguments
     * @param  list<string>  $keys
     */
    private static function readsFunction(string $function, array $arguments, array &$keys, bool &$json): bool
    {
        return self::hasPlainPaths($function, $arguments) && self::readsJson($function, $arguments, $keys, $json);
    }

    /** Whether a function is one of the database's own whose result comes from its arguments alone. */
    private static function isKnownFunction(string $function): bool
    {
        return SqlTokens::takesPath($function, 0) !== null
            || in_array($function, [...self::JSON_OBJECTS, ...self::JSON_DOCUMENTS, ...self::FUNCTIONS], true)
            || preg_match('/\Ajsonb?_/', $function) === 1;
    }

    /**
     * The function an expression begins with, without its schema, or the word it begins with.
     *
     * @param  list<Node>  $nodes
     */
    private static function functionOf(array $nodes): string
    {
        $i = 0;

        while (($nodes[$i]['type'] ?? null) === SqlTokens::WORD && ($nodes[$i + 1]['type'] ?? null) === '.') {
            $i += 2;
        }

        return ($nodes[$i]['type'] ?? null) === SqlTokens::WORD && ($nodes[$i + 1]['type'] ?? null) === '('
            ? $nodes[$i]['value']
            : self::word($nodes[0] ?? null);
    }

    /**
     * Whether the paths a JSON function reads are written in the query and not bound to it.
     *
     * @param  list<Node>  $arguments
     */
    private static function hasPlainPaths(string $function, array $arguments): bool
    {
        $arguments = self::split($arguments, ',');

        foreach ($arguments as $i => $argument) {
            if (SqlTokens::takesPath($function, $i, count($arguments)) === true && (count($argument) !== 1 || $argument[0]['type'] !== SqlTokens::KEY)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Notes the keys a JSON function pairs with its values. False when it is given a value and the key cannot be told.
     *
     * @param  list<Node>  $arguments
     * @param  list<string>  $keys
     */
    private static function readsJson(string $function, array $arguments, array &$keys, bool &$json): bool
    {
        if (! self::holdsValue($arguments) || SqlTokens::takesPath($function, 0) !== null) {
            return true;
        }

        if (in_array($function, self::JSON_DOCUMENTS, true)) {
            return $json = true;
        }

        if (! in_array($function, self::JSON_OBJECTS, true)) {
            return preg_match('/\Ajsonb?_/', $function) !== 1;
        }

        $arguments = self::split($arguments, ',');

        foreach ($arguments as $i => $argument) {
            if ($i % 2 === 1) {
                continue;
            }

            if (! isset($arguments[$i + 1]) || count($argument) !== 1 || $argument[0]['type'] !== SqlTokens::LITERAL || ! $argument[0]['quoted'] || ! self::isPlainName($argument[0])) {
                return false;
            }

            $keys[] = self::fold($argument[0]['value']);
        }

        return true;
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function holdsUnreadKey(array $nodes): bool
    {
        return array_filter($nodes, static fn (array $node) => self::isValue($node) && ($node['type'] !== SqlTokens::LITERAL || $node['quoted'] || ! $node['exact'])) !== [];
    }

    /**
     * Whether a string can be compared with the lists as it is written. Anything a database may read as another name is not.
     *
     * @param  array<string, mixed>  $token
     */
    private static function isPlainName(array $token): bool
    {
        $marks = preg_match('/\A(?:(?:lax|strict) +)?\$|\A\{/', $token['value']) === 1 ? '",{}' : '';

        return $token['exact'] && ! str_contains($token['value'], '""')
            && preg_match('/\A[\p{L}\p{M}\p{N}_.$\[\]* '.$marks.'-]*\z/u', $token['value']) === 1;
    }

    /**
     * Whether a string is a piece of a JSON document, to be joined with others.
     *
     * @param  array<string, mixed>  $token
     */
    private static function isPartOfDocument(array $token): bool
    {
        return $token['quoted']
            && preg_match('/\A\s*[{\[]\s*(?:\z|.*[":])|"\s*:/s', $token['value']) === 1
            && json_decode($token['value']) === null;
    }

    /**
     * Whether what a literal holds cannot be read: hexadecimal and bits, escapes, and JSON whose keys are not plain.
     *
     * @param  array<string, mixed>  $token
     */
    private static function isOpaque(array $token, string $sql): bool
    {
        if ($token['type'] !== SqlTokens::LITERAL) {
            return false;
        }

        if (preg_match('/(?:0x|[xb]\')/Ai', $sql, $match, 0, $token['at']) === 1) {
            return true;
        }

        if (str_contains($token['value'], '\\') && preg_match('/(?:e|u&)\'/Ai', $sql, $match, 0, $token['at']) === 1) {
            return true;
        }

        $text = str_replace("''", "'", $token['value']);

        if (! $token['quoted'] || ! str_contains('{["', ltrim(stripslashes($text))[0] ?? ' ')) {
            return false;
        }

        $isWritten = $token['length'] === strlen($token['value']) + 2 && ! str_contains($text, '\\');

        if (! $isWritten || self::isPartOfDocument(['value' => $text] + $token)) {
            return true;
        }

        return array_filter(JsonKeys::in($text) ?? [], static fn (string $key) => ! self::isPlainName(['value' => $key, 'exact' => true])) !== [];
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function holdsValue(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (self::isValue($node) || self::holdsValue($node['nodes'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a word that is no column name in most databases stands where a column would.
     *
     * @param  Node|null  $before
     * @param  Node|null  $next
     */
    private static function isReservedColumn(string $word, ?array $before, ?array $next): bool
    {
        if (! in_array($word, self::NOT_COLUMNS, true) || in_array($word, self::VALUE_WORDS, true)) {
            return false;
        }

        return ($next === null || in_array($next['type'], [SqlTokens::OPERATOR, ','], true) || in_array(self::word($next), self::PREDICATES, true))
            && ($before === null || in_array($before['type'], [SqlTokens::OPERATOR, ','], true) || in_array(self::word($before), self::BEFORE_OPERANDS, true));
    }

    /**
     * @param  Node  $key
     * @param  Node|null  $before
     * @return list<string>
     */
    private static function keysIn(array $key, ?array $before): array
    {
        $isPath = str_starts_with($key['value'], '$') || in_array($before['value'] ?? '', ['#>', '#>>', '#-', ','], true);

        if (! $isPath) {
            return $key['quoted'] ? [self::fold($key['value'])] : [];
        }

        // A number in square brackets is a position in a list.
        preg_match_all('/\[\s*\d+\s*\](*SKIP)(*FAIL)|"((?:[^"\\\\]|\\\\.)*)"|([^\s.,"$\[\]{}]+)/', $key['value'], $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match) => self::fold(stripslashes($match[2] ?? $match[1])), $matches);
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function afterType(array $nodes, int $i): int
    {
        while (($nodes[$i + 1]['type'] ?? null) === '.') {
            $i += 2;
        }

        while (in_array(self::word($nodes[$i + 1] ?? null), self::TYPE_WORDS, true) || in_array($nodes[$i + 1]['type'] ?? null, ['(', '['], true)) {
            $i++;
        }

        return $i;
    }

    /**
     * @param  Scope  $scope
     */
    private function tableOf(string $qualifier, array $scope): ?string
    {
        for (; $scope !== null; $scope = $scope['parent']) {
            if (array_key_exists($qualifier, $scope['others'])) {
                return $scope['others'][$qualifier];
            }

            $aliased = array_filter($scope['tables'], static fn (array $table) => $table['alias'] === $qualifier);
            $matches = $aliased !== [] ? $aliased : array_filter($scope['tables'], static fn (array $table) => $table['alias'] === null && $table['name'] === $qualifier);
            $names = array_unique(array_column($matches, 'name'));

            if ($matches !== []) {
                return count($names) === 1 ? reset($names) : null;
            }
        }

        return null;
    }

    /**
     * @param  Scope  $scope
     */
    private static function onlyTable(array $scope): ?string
    {
        return $scope['parent'] === null && count($scope['tables']) === 1 ? $scope['tables'][0]['name'] : null;
    }

    /**
     * @param  Scope|null  $scope
     */
    private static function isTable(string $name, ?array $scope): bool
    {
        for (; $scope !== null; $scope = $scope['parent']) {
            foreach ($scope['tables'] as $table) {
                if (($table['alias'] ?? $table['name']) === $name) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<Node>  $nodes
     * @return array{string, int} the last part of a name with dots in it, and the place after it
     */
    private static function name(array $nodes, int $i): array
    {
        while (true) {
            if (($nodes[$i]['type'] ?? null) !== SqlTokens::WORD && ! ($nodes[$i]['mayBeName'] ?? false)) {
                throw new UnreadableQuery;
            }

            if (($nodes[$i + 1]['type'] ?? null) !== '.') {
                return [self::fold($nodes[$i]['value']), $i + 1];
            }

            $i += 2;
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @return list<list<Node>>
     */
    private static function split(array $nodes, string $separator): array
    {
        $parts = [[]];

        foreach ($nodes as $node) {
            if ($node['type'] === $separator) {
                $parts[] = [];
            } else {
                $parts[count($parts) - 1][] = $node;
            }
        }

        return array_values(array_filter($parts, static fn (array $part) => $part !== []));
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function isPartOfName(array $nodes, int $i): bool
    {
        return ($nodes[$i - 1]['type'] ?? null) === '.' || ($nodes[$i + 1]['type'] ?? null) === '.';
    }

    /**
     * @param  Node|null  $node
     */
    private static function isQuery(?array $node): bool
    {
        if (($node['type'] ?? null) !== '(') {
            return false;
        }

        $first = $node['nodes'][0] ?? null;
        $next = $node['nodes'][1] ?? null;

        return match (self::word($first)) {
            'select' => ($next['type'] ?? null) !== '.',
            'with', 'insert', 'update', 'delete' => ($next['type'] ?? null) === SqlTokens::WORD,
            'values' => ($next['type'] ?? null) === '(' && self::holdsRows(array_slice($node['nodes'], 1)),
            default => self::isQuery($first) && ($next === null || in_array(self::word($next), ['order', 'limit', 'offset', 'fetch', ...self::SET_OPERATORS], true)),
        };
    }

    /**
     * @param  list<Node>  $nodes
     */
    private static function holdsRows(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node['type'] !== ',' && ($node['type'] !== '(' || array_filter($node['nodes'], self::isValue(...)) === [])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $node
     */
    private static function isValue(?array $node): bool
    {
        return in_array($node['type'] ?? null, [SqlTokens::POSITIONAL, SqlTokens::NAMED, SqlTokens::LITERAL], true);
    }

    /**
     * @param  Node|null  $node
     */
    private static function word(?array $node): string
    {
        return $node !== null && $node['type'] === SqlTokens::WORD && ! $node['quoted'] ? strtolower($node['value']) : '';
    }

    /**
     * @param  list<array{name: string|null, alias: string|null, computed?: bool}>  $tables
     * @param  Scope|null  $parent
     * @param  array<string, string|null>  $others  further names for a table, such as "excluded"
     * @return Scope
     */
    private static function scope(array $tables, ?array $parent = null, array $others = []): array
    {
        return ['tables' => $tables, 'others' => $others, 'parent' => $parent];
    }

    private static function fold(string $name): string
    {
        return strtr(strtolower($name), '-', '_');
    }
}
