<?php

use DevtimeLtd\LaravelObservabilityLog\Support\QueryReader;

/** @return list<string|null> */
function columnsPerValue(string $sql, ?string $driver = null): array
{
    $name = static fn (array $column) => ($column['table'] === null ? '' : $column['table'].'.').$column['column'];

    return array_map(static fn (array $value) => $value['columns'] === null ? null : implode(' ', [
        ...array_map($name, $value['columns']['columns']),
        ...array_map(static fn (array $key) => '>'.$key['column'], $value['columns']['keys']),
    ]), QueryReader::read($sql, $driver)['values']);
}

it('finds the column of each value', function (string $sql, array $expected, ?string $driver = null) {
    expect(columnsPerValue($sql, $driver))->toBe($expected)
        ->and(QueryReader::read($sql, $driver)['readable'])->toBeTrue();
})->with([
    'comparisons' => ['select * from t where a = ? and b != ? and c <> ? and d < ? and e > ? and f <= ? or g >= ?', ['t.a', 't.b', 't.c', 't.d', 't.e', 't.f', 't.g']],
    'the value first' => ['select * from t where ? = a', ['t.a']],
    'like' => ['select * from t where a like ? and b not like ? and c ilike ? and d::text ilike ?', ['t.a', 't.b', 't.c', 't.d']],
    'in' => ['select * from t where a in (?, ?) and b not in (?)', ['t.a', 't.a', 't.b']],
    'rows in' => ['select * from t where (a, b) in ((?, ?))', ['t.a t.b', 't.a t.b']],
    'between' => ['select * from t where a between ? and ? and b not between ? and ? and c = ?', ['t.a', 't.a', 't.b', 't.b', 't.c']],
    'is' => ['select * from t where a is ? and b is not ? and c is not distinct from ? and d is null', ['t.a', 't.b', 't.c']],
    'nested conditions' => ['select * from t where (a = ? or (b = ? and not (c = ?))) and d = ?', ['t.a', 't.b', 't.c', 't.d']],
    'insert' => ['insert into t (a, b) values (?, ?)', ['t.a', 't.b']],
    'insert several rows' => ['insert ignore into `t` (`a`, `b`) values (?, ?), (?, now())', ['t.a', 't.b', 't.a']],
    'insert without columns' => ['insert into t values (?, ?)', [null, null]],
    'insert a row of another length' => ['insert into t (a, b) values (?, ?), (?)', ['t.a', 't.b', null]],
    'insert from a query' => ['insert into t (a, b) select ?, c from u where d = ?', [null, 'u.d']],
    'on duplicate key' => ['insert into t (a, b) values (?, ?) on duplicate key update b = ?, c = values(c) + ?', ['t.a', 't.b', 't.b', 't.c']],
    'on duplicate key with an alias' => ['insert into t (a) values (?) as fresh on duplicate key update a = fresh.a, b = ?', ['t.a', 't.b']],
    'on conflict' => ['insert into "t" ("a") values (?) on conflict ("a") do update set "a" = "excluded"."a", "b" = ? where t.c = ? returning "id"', ['t.a', 't.b', 't.c']],
    'on conflict do nothing' => ['insert into t (a) values (?) on conflict do nothing', ['t.a']],
    'update' => ['update t set a = ?, b = b + ? where c = ? limit 1', ['t.a', 't.b', 't.c']],
    'update by case' => ['update t set a = case when id = ? then ? else a end where id in (?)', ['t.a t.id', 't.a t.id', 't.id']],
    'update with a join' => ['update t inner join u on u.t_id = t.id set t.a = ?, b = ?', ['t.a', 'b']],
    'update from' => ['update [u] set [u].[a] = ? from [users] as [u] where [u].[b] = ?', ['users.a', 'users.b'], 'sqlsrv'],
    'delete' => ['delete from t where a = ?', ['t.a']],
    'delete with a join' => ['delete x from t as x inner join u on u.id = x.u_id where x.a = ? and u.b = ?', ['t.a', 'u.b']],
    'limit and offset' => ['select * from t where a = ? limit ? offset ?', ['t.a', null, null]],
    'numbers of a limit' => ['select * from t where a = ? order by b desc limit 10 offset 20', ['t.a']],
    'offset and fetch' => ['select * from [t] where [a] = ? order by [b] asc offset 5 rows fetch next 10 rows only', ['t.a'], 'sqlsrv'],
    'backticks' => ['select * from `t` where `t`.`a b` = ?', ['t.a b']],
    'double quotes' => ['select * from "t" where "t"."a" = ?', ['t.a'], 'pgsql'],
    'square brackets' => ['select * from [t] where [t].[a] = ?', ['t.a']],
    'a schema' => ['select * from app.t where app.t.a = ? and b = ?', ['t.a', 't.b']],
    'aliases' => ['select * from users u join orders as o on o.user_id = u.id and o.kind = ? where u.name = ? and o.ref = ?', ['orders.kind', 'users.name', 'orders.ref']],
    'no table to be told in a join' => ['select * from users u, orders where name = ?', ['name']],
    'a subquery' => ['select * from t where a = ? and exists (select 1 from u where u.b = ? and c = ? and t.d = ?)', ['t.a', null, 'u.b', 'c', 't.d']],
    'a derived table' => ['select * from (select a from t where b = ?) as x where x.a = ?', ['b', 'a']],
    'a renamed column of a derived table' => ['select * from (select lower(email) as e from users) as x where x.e = ?', ['e email']],
    'a renamed column' => ['select email e from users having e = ?', ['users.e users.email']],
    'a computed column' => ['select count(*) as n from t group by a having n > ?', [null]],
    'a common table' => ['with x as (select * from t where a = ?) select * from x where b = ?', ['a', 'b']],
    'a union' => ['(select * from t where a = ?) union all (select * from u where b = ?) order by c limit 5', ['t.a', 'u.b']],
    'a function' => ['select * from t where lower(a) = ? and coalesce(b, ?) = lower(?)', ['t.a', 't.b', 't.b']],
    'an expression of two columns' => ["select * from t where concat_ws(' ', a, b) like ?", ['t.a t.b', 't.a t.b']],
    'full text' => ['select * from t where match (`a`, `b`) against (? in boolean mode)', ['t.a t.b']],
    'an interval' => ['select * from t where a > now() - interval ? day', ['t.a']],
    'a cast' => ['select * from t where cast(a as char(10)) = ? and b::character varying(20) = ?', ['t.a', 't.b']],
    'JSON arrows' => ["select * from t where data->>'email' = ? and data->'a'->>'b' = ?", ['t.data >email', 't.data >a >b']],
    'JSON paths' => ['select * from t where json_unquote(json_extract(`data`, \'$."a"."email"\')) = ?', ['t.data >a >email']],
    'JSON paths with a position in a list' => ['select * from t where json_extract(data, \'$."a[0]"[3].b.4\') = ?', ['t.data >a[0] >b >4']],
    'JSON contains' => ['select * from t where json_contains(`data`, ?, \'$."tags"\')', ['t.data >tags']],
    'a bound JSON path' => ['select * from t where data->>? = ? and json_extract(data, ?) = ?', [null, null, null, null]],
    'placeholders in strings, names and comments' => ["select \"a?\" from t where a = '?' /* ? */ and b = ? -- ?\n and c = ?", [null, 't.a', 't.b', 't.c']],
    'escaped quotes' => ["select * from t where a = 'it''s ?' and b = 'it\\'s ?' and c = ?", ['t.a', 't.b', 't.c'], 'mysql'],
    'an escaped question mark' => ['select * from t where a ?? ? and b = ?', ['t.a', 't.b'], 'pgsql'],
    'dollar quotes' => ['select * from t where a = $x$ ? $x$ and b = ?', ['t.a', 't.b'], 'pgsql'],
    'double quotes that hold a string' => ['select * from t where a = "x" and b = ?', ['t.a', 't.b'], 'mysql'],
    'named' => ['select * from t where a = :a and b = :b', ['t.a', 't.b']],
    'literals' => ["select * from t where a = 'x' and b > 1.5 and c in (1, ?)", ['t.a', 't.b', 't.c', 't.c']],
    'order by' => ['select * from t order by coalesce(a, ?), b desc', ['t.a']],
    'order by a function it does not know' => ['select * from t order by field(a, ?, ?), b desc', [null, null]],
    'selected values' => ["select ?, a, 'x' as b, (select 1 from u where c = ?) from t", [null, null, null, 'c']],
    'a comparison of two values' => ['select * from t where ? = ?', [null, null]],
    'a comparison with a query' => ['select * from t where (select max(b) from u) > ?', [null]],
    'case in a condition' => ['select * from t where case when a = ? then ? end = b', [null, null]],
    'a whole row' => ['select * from users u where u::text like ? and to_jsonb(u.*) @> ?', [null, null], 'pgsql'],
    'a variable' => ['select * from t where a = @b + ?', [null], 'mysql'],
    'a function in the place of a table' => ['select * from t, generate_series(?, ?) as s where s.n = ? and t.a = ?', [null, null, null, 't.a'], 'pgsql'],
    'a JSON list as a table' => ['select * from "t" where exists (select 1 from json_each("data", \'$."tags"\') where "json_each"."value" is ?)', [null, null], 'sqlite'],
    'a part of a date' => ['select * from t where extract(year from a) = ?', ['t.a']],
]);

it('gives up on every value of a query it cannot read', function (string $sql, int $values, ?string $driver = null) {
    $query = QueryReader::read($sql, $driver);

    expect($query['readable'])->toBeFalse()
        ->and($query['table'])->toBeNull()
        ->and(array_column($query['values'], 'columns'))->toBe(array_fill(0, $values, null));
})->with([
    'another statement' => ["alter table t add a varchar(20) default 'x'", 1],
    'merge' => ['merge into t using (values (?)) as s (a) on s.a = t.a when matched then update set a = ?', 2],
    'two statements' => ['select * from t where a = ?; select * from t where b = ?', 2],
    'brackets that do not match' => ['select * from t where (a = ?', 1],
    'a renamed list of columns' => ['with x (e) as (select email from users) select * from x where e = ?', 1],
    'a string with no end' => ["select * from t where a = ? and b = 'x", 1],
    'a backslash that may escape a quote' => ["select * from t where a = ? and b = 'x\\' and c = ?", 1],
    'a column named as a clause' => ['select * from t where a = ? limit = ?', 2],
    'nothing' => ['', 0],
]);

it('says how far it could split a query', function () {
    expect(QueryReader::read("select * from t where a = ? and b = 'x")['end'])->toBe(36);
});

it('names the one table of a statement', function (string $sql, ?string $table) {
    expect(QueryReader::read($sql)['table'])->toBe($table);
})->with([
    ['insert into app.Users (a) values (?)', 'users'],
    ['update users set a = ?', 'users'],
    ['select * from users where id in (select user_id from orders)', 'users'],
    ['select * from users join orders on orders.user_id = users.id', null],
]);

it('reads a long query without a long wait', function (string $sql) {
    $started = microtime(true);
    QueryReader::read($sql);

    expect(microtime(true) - $started)->toBeLessThan(60.0);
})->with([
    'many values' => [fn () => 'insert into t (a, b) values '.implode(', ', array_fill(0, 4_000, '(?, ?)'))],
    'deep' => [fn () => 'select * from t where '.str_repeat('(', 50_000).'a = ?'],
    'many quotes' => [fn () => "select '".str_repeat("''", 100_000)],
]);
