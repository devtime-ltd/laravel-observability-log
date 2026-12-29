<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\Export\AnyValue;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\ThrowableFields;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

function queryFailure(string $sql, array $bindings = [], string $driver = 'mysql', string $text = 'gone away'): QueryException
{
    config(['database.connections.'.$driver.'-lines' => ['driver' => $driver]]);

    return new QueryException($driver.'-lines', $sql, $bindings, new PDOException($text));
}

function bindingsMode(string $mode, array $never = [], array $safe = []): void
{
    config([
        'observability-log.exceptions.query_bindings' => $mode,
        'observability-log.exceptions.query_bindings_never' => $never,
        'observability-log.exceptions.query_bindings_safe' => $safe,
    ]);
}

/** The query as it is written in the message of its failure. */
function writtenQuery(string $sql, array $bindings = [], string $driver = 'mysql'): string
{
    preg_match('/, SQL: (.*)\)\z/s', QueryMessage::for(queryFailure($sql, $bindings, $driver)), $match);

    return $match[1];
}

function writtenDriverText(string $text, string $sql = 'select 1', string $driver = 'mysql'): string
{
    return explode(' (Connection: ', QueryMessage::for(queryFailure($sql, [], $driver, $text)))[0];
}

beforeEach(function () {
    DenyRules::flush();
    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);
    ExceptionSensor::message(null);
});

describe('the mode', function () {
    it('is decided by the older key and the field list only while it is not set', function (mixed $mode, bool $older, bool $enforce, string $expected) {
        config([
            'observability-log.exceptions.query_bindings' => $mode,
            'observability-log.exceptions.mask_query_bindings' => $older,
            'observability-log.fields.enforce' => $enforce,
        ]);

        expect(writtenQuery('select * from t where a = ? and b = 1', ['x']))->toBe($expected);
    })->with([
        'nothing set' => [null, false, false, 'select * from t where a = x and b = 1'],
        'the older key' => [null, true, false, 'select * from t where a = ? and b = ?'],
        'enforced' => [null, false, true, 'select * from t where a = ? and b = ?'],
        'show' => ['show', true, false, 'select * from t where a = x and b = 1'],
        'show while enforced' => ['show', false, true, 'select * from t where a = x and b = 1'],
        'named while enforced' => ['named', true, true, "select * from t where a = 'x' and b = 1"],
        'mask' => ['mask', false, false, 'select * from t where a = ? and b = ?'],
        'a word it does not know' => ['nmaed', false, false, 'select * from t where a = ? and b = ?'],
    ]);

    it('ships as null with empty lists', function () {
        $config = require __DIR__.'/../config/observability-log.php';

        expect($config['exceptions'])->toMatchArray(['query_bindings' => null, 'query_bindings_never' => [], 'query_bindings_safe' => []]);
    });
});

describe('named', function () {
    it('shows a value unless its column is banned', function () {
        bindingsMode('named', ['email']);

        expect(writtenQuery('insert into users (name, email, age) values (?, ?, ?)', ['Ann', 'ann@example.com', 41]))
            ->toBe("insert into users (name, email, age) values ('Ann', ?, 41)");
    });

    it('matches names without regard to case, hyphens or underscores', function () {
        bindingsMode('named', ['First-Name', 'USERS.Email']);

        expect(writtenQuery('update Users set first_name = ?, EMAIL = ?, age = ?', ['a', 'b', 3]))
            ->toBe('update Users set first_name = ?, EMAIL = ?, age = 3');
    });

    it('writes each kind of value', function (mixed $value, string $expected) {
        bindingsMode('named');

        expect(writtenQuery('update t set a = ?', [$value]))->toBe('update t set a = '.$expected);
    })->with([
        ["O'Brien", "'O''Brien'"], ['a ? b', "'a ? b'"], [5, '5'], [1.5, '1.5'], [null, 'null'], [true, '1'], [false, '0'], ["\xff\x00", '?'],
        [new DateTimeImmutable('2026-12-29 10:00:00'), "'2026-12-29 10:00:00'"], [new stdClass, '?'],
    ]);

    it('cuts a long value, and leaves out one that a deny pattern would have caught whole', function () {
        bindingsMode('named');
        config(['observability-log.exceptions.trace_arg_max_bytes' => 5]);

        expect(writtenQuery('update t set a = ?', ['abcdefgh']))->toBe("update t set a = 'abcde... [truncated at 5 bytes]'");

        config(['observability-log.fields.never.values' => ['/fgh/']]);
        expect(writtenQuery('update t set a = ?', ['abcdefgh']))->toBe('update t set a = ?');

        config(['observability-log.exceptions.trace_arg_max_bytes' => null]);
        expect(writtenQuery('update t set a = ?', ['abcdefgh']))->toBe("update t set a = 'abcdefgh'");
    });

    it('leaves out a value whose column cannot be told', function () {
        bindingsMode('named');

        expect(writtenQuery('select ? from t where a = ? limit ?', ['x', 'y', 5]))->toBe("select ? from t where a = 'y' limit ?");
    });

    it('leaves out every value when the bindings do not match the placeholders', function (string $sql, array $bindings) {
        bindingsMode('named');

        expect(writtenQuery($sql, $bindings))->toBe($sql);
    })->with([
        'too few' => ['select * from t where a = ? and b = ?', ['x']],
        'too many' => ['select * from t where a = ?', ['x', 'y']],
        'the wrong name' => ['select * from t where a = :a', ['b' => 'x']],
        'both sorts' => ['select * from t where a = :a and b = ?', ['a' => 'x', 0 => 'y']],
    ]);

    it('matches named bindings, and leaves one out everywhere when it is also given to a banned column', function () {
        bindingsMode('named', ['email']);

        expect(writtenQuery('select * from t where a = :a and b = :b', [':a' => 'x', 'b' => 2]))->toBe("select * from t where a = 'x' and b = 2")
            ->and(writtenQuery('select * from t where name = :term or email = :term', ['term' => 'x']))->toBe('select * from t where name = :term or email = :term');
    });

    it('checks the keys of a JSON path', function () {
        bindingsMode('named', ['email']);

        expect(writtenQuery("select * from t where data->>'email' = ? and data->>'size' = ?", ['x', 'y'], 'pgsql'))
            ->toBe("select * from t where data->>'email' = ? and data->>'size' = 'y'");
    });

    it('shows nothing when a list is not a list of names', function (array $never, mixed $safe) {
        config([
            'observability-log.exceptions.query_bindings' => 'named',
            'observability-log.exceptions.query_bindings_never' => $never,
            'observability-log.exceptions.query_bindings_safe' => $safe,
        ]);

        expect(writtenQuery('update t set a = ?', ['x']))->toBe('update t set a = ?');
    })->with([[[5], []], [[], 'a'], [[], ['t' => 'a']]]);
});

describe('tables', function () {
    it('bans a bare name in every table and a name with its table only there', function () {
        bindingsMode('named', ['users.name', 'phone']);

        expect(writtenQuery('update users set name = ?, phone = ?', ['a', 'b']))->toBe('update users set name = ?, phone = ?')
            ->and(writtenQuery('update clubs set name = ?, phone = ?', ['a', 'b']))->toBe("update clubs set name = 'a', phone = ?")
            ->and(writtenQuery('select * from clubs c join users as u on u.id = c.user_id where c.name = ? and u.name = ?', ['a', 'b']))
            ->toBe("select * from clubs c join users as u on u.id = c.user_id where c.name = 'a' and u.name = ?");
    });

    it('applies the ban of any table where the table cannot be told', function (string $sql) {
        bindingsMode('named', ['users.name']);

        expect(writtenQuery($sql, ['a']))->toBe($sql);
    })->with([
        'a join' => ['select * from clubs join halls on halls.id = clubs.hall_id where name = ?'],
        'a subquery' => ['select * from clubs where exists (select * from halls where name = ?)'],
        'an alias from nowhere' => ['select * from clubs where x.name = ?'],
        'a derived table' => ['select * from (select * from clubs) as x where x.name = ?'],
    ]);

    it('does not let a safe name with a table make a value safe where the table cannot be told', function () {
        bindingsMode('named', safe: ['clubs.name', 'status']);

        expect(writtenQuery('update clubs set name = ?, status = ?, size = ?', ['a', 'b', 3]))->toBe("update clubs set name = 'a', status = 'b', size = ?")
            ->and(writtenQuery('select * from clubs join halls on halls.id = clubs.hall_id where name = ? and status = ?', ['a', 'b']))
            ->toBe("select * from clubs join halls on halls.id = clubs.hall_id where name = ? and status = 'b'");
    });
});

describe('the safe list by table', function () {
    beforeEach(fn () => bindingsMode('named', safe: ['Flows' => '*', 'app.sends' => ['*'], 'signups' => ['id', 'status'], 'kind', 'orders.ref']));

    it('shows every value of a table with an asterisk', function (string $table) {
        expect(writtenQuery("update {$table} set a = ?, b = 'x'", ['y']))->toBe("update {$table} set a = 'y', b = 'x'");
    })->with(['flows', 'app.FLOWS', '`app`.`flows`', 'sends']);

    it('shows only the listed columns of a table with a list', function () {
        expect(writtenQuery('insert into signups (id, status, email) values (?, ?, ?)', [1, 'new', 'ann@example.com']))
            ->toBe("insert into signups (id, status, email) values (1, 'new', ?)");
    });

    it('shows nothing of a table that is not listed but the columns that are safe everywhere', function () {
        expect(writtenQuery('update users set id = ?, status = ?, kind = ?', [1, 'a', 'b']))->toBe("update users set id = ?, status = ?, kind = 'b'")
            ->and(writtenQuery('update orders set ref = ?, id = ?', ['a', 1]))->toBe("update orders set ref = 'a', id = ?");
    });

    it('shows only the columns that are safe everywhere where the table cannot be told', function () {
        expect(writtenQuery('select * from flows join sends on sends.flow_id = flows.id where status = ? and kind = ? and flows.a = ?', ['a', 'b', 'c']))
            ->toBe("select * from flows join sends on sends.flow_id = flows.id where status = ? and kind = 'b' and flows.a = 'c'");
    });

    it('never wins over the banned columns', function () {
        config(['observability-log.exceptions.query_bindings_never' => ['a', 'flows.b']]);

        expect(writtenQuery('update flows set a = ?, b = ?, c = ?', [1, 2, 3]))->toBe('update flows set a = ?, b = ?, c = 3');
    });

    it('names the tables it classifies', function () {
        expect(ObservabilityLog::safeQueryTables())->toBe(['Flows', 'sends', 'signups', 'orders']);

        config(['observability-log.exceptions.query_bindings_safe' => null]);
        expect(ObservabilityLog::safeQueryTables())->toBe([]);
    });

    it('decides the values in the database\'s own text', function (string $sql, string $expected) {
        expect(writtenDriverText("ERROR:  duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (email)=(ann@example.com) already exists.", $sql, 'pgsql'))
            ->toBe("ERROR:  duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (email)=({$expected}) already exists.");
    })->with([
        'an asterisk' => ['update flows set email = null', 'ann@example.com'],
        'not in the list' => ['insert into signups (id) values (1)', '?'],
        'not a table that can be told' => ['update flows join sends on true set a = 1', '?'],
    ]);
});

describe('literals in the query', function () {
    it('treats one as a value', function () {
        $sql = "select * from t where email = 'ann@example.com' and size > 5 and 1 = 1 and a = 'x' limit 5";
        bindingsMode('named', ['email']);
        expect(writtenQuery($sql))->toBe("select * from t where email = ? and size > 5 and ? = ? and a = 'x' limit 5");

        bindingsMode('mask');
        expect(writtenQuery($sql))->toBe('select * from t where email = ? and size > ? and ? = ? and a = ? limit 5');

        bindingsMode('show');
        expect(writtenQuery($sql))->toBe($sql);
    });

    it('leaves out the rest of a query from where it cannot be split', function (string $mode) {
        bindingsMode($mode);

        expect(writtenQuery("select * from t where a = 'x' and b = 'ann@example.com"))->toBe('select * from t where a = ? and b = ?');
    })->with(['mask', 'named']);

    it('leaves the length of a type alone', function () {
        bindingsMode('mask');

        expect(writtenQuery("alter table t add a varchar(20) default 'x'"))->toBe('alter table t add a varchar(20) default ?');
    });
});

it('bans an expression that mentions a banned column, and needs every column of it to be safe', function () {
    $sql = "select * from users where concat_ws(' ', first_name, last_name) like ? and lower(city) = ?";

    bindingsMode('named', ['last_name']);
    expect(writtenQuery($sql, ['%ann%', 'york']))->toBe("select * from users where concat_ws(?, first_name, last_name) like ? and lower(city) = 'york'");

    bindingsMode('named', safe: ['first_name', 'city']);
    expect(writtenQuery($sql, ['%ann%', 'york']))->toBe("select * from users where concat_ws(?, first_name, last_name) like ? and lower(city) = 'york'");
});

describe('the database\'s own text', function () {
    it('shows a value only when the text ties it to a column that may be shown', function (string $text, string $expected) {
        bindingsMode('named', ['email', 'users.name']);

        expect(writtenDriverText($text))->toBe($expected)
            ->and(QueryMessage::for(new PDOException($text)))->toBe($expected);
    })->with([
        'MySQL duplicate' => ["SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'O'Brien' for key 'users.name_unique'", "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry ? for key 'users.name_unique'"],
        'MySQL value' => ["1366 Incorrect integer value: 'abc' for column 'age' at row 1", "1366 Incorrect integer value: 'abc' for column 'age' at row 1"],
        'MySQL value, banned' => ["1366 Incorrect string value: 'it's' for column 'email' at row 1", "1366 Incorrect string value: ? for column 'email' at row 1"],
        'MariaDB value' => ["Incorrect integer value: 'abc' for column `app`.`clubs`.`name` at row 1", "Incorrect integer value: 'abc' for column `app`.`clubs`.`name` at row 1"],
        'MariaDB value, banned' => ["Incorrect integer value: 'abc' for column `app`.`users`.`name` at row 1", "Incorrect integer value: ? for column `app`.`users`.`name` at row 1"],
        'MySQL value, no column' => ["1292 Truncated incorrect DOUBLE value: 'abc'", '1292 Truncated incorrect DOUBLE value: ?'],
        'MySQL truncated' => ["1265 Data truncated for column 'email' at row 1", "1265 Data truncated for column 'email' at row 1"],
        'MySQL table' => ["1146 Table 'app.users' doesn't exist", "1146 Table 'app.users' doesn't exist"],
        'MySQL syntax' => ["You have an error in your SQL syntax; check near 'jo' and b = 'x'' at line 1", 'You have an error in your SQL syntax; check near ? at line 1'],
        'PostgreSQL key' => ["7 ERROR:  duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (email)=(ann@example.com) already exists.", "7 ERROR:  duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (email)=(?) already exists."],
        'PostgreSQL key of two' => ["duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (club_id, lower(email::text))=(5, ann@example.com) already exists.", "duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (club_id, lower(email::text))=(5, ?) already exists."],
        'PostgreSQL key with a comma' => ["duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (club_id, email)=(5, Ann, Example) already exists.", "duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (club_id, email)=(?) already exists."],
        'PostgreSQL foreign key' => ["insert or update on table \"clubs\" violates foreign key constraint \"k\"\nDETAIL:  Key (name)=(5) is not present in table \"users\".", "insert or update on table \"clubs\" violates foreign key constraint \"k\"\nDETAIL:  Key (name)=(5) is not present in table \"users\"."],
        'PostgreSQL row' => ["null value in column \"a\" of relation \"t\" violates not-null constraint\nDETAIL:  Failing row contains (1, ann@example.com, null).", "null value in column \"a\" of relation \"t\" violates not-null constraint\nDETAIL:  Failing row contains (?)."],
        'PostgreSQL value' => ['invalid input syntax for type integer: "abc"', 'invalid input syntax for type integer: ?'],
        'PostgreSQL excerpt' => ["syntax error at or near \"x\"\nLINE 1: select 5 from t where a = 'jo", 'syntax error at or near ?'],
        'SQLite' => ['UNIQUE constraint failed: users.email', 'UNIQUE constraint failed: users.email'],
        'SQLite syntax' => ['near "jo": syntax error', 'near ?: syntax error'],
        'SQL Server' => ["Cannot insert duplicate key in object 'dbo.t'. The duplicate key value is (ann@example.com).", 'Cannot insert duplicate key in object ?. The duplicate key value is (?).'],
        'a form it does not know' => ["Bad thing 'a' and 'b's' here", 'Bad thing ? here'],
    ]);

    it('masks every value and keeps the names', function (string $text, string $expected) {
        bindingsMode('mask');

        expect(writtenDriverText($text))->toBe($expected);
    })->with([
        ["Incorrect integer value: 'abc' for column 'age' at row 1", "Incorrect integer value: ? for column 'age' at row 1"],
        ["duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (age)=(5) already exists.", "duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (age)=(?) already exists."],
        ['Bad "thing"', 'Bad ?'],
    ]);

    it('changes nothing under show', function () {
        bindingsMode('show');

        expect(writtenDriverText("Duplicate entry 'x' for key 'k'"))->toBe("Duplicate entry 'x' for key 'k'");
    });
});

describe('every line that carries an exception', function () {
    beforeEach(fn () => bindingsMode('named', ['email']));

    $failure = fn () => queryFailure('insert into users (email, age) values (?, ?)', ['ann@example.com', 41], text: "Duplicate entry 'ann@example.com' for key 'k'");

    it('holds for the previous chain', function () use ($failure) {
        $line = reportedExceptionLine(new RuntimeException('Import failed', 0, $failure()));

        expect(array_column($line['previous'], 'message'))->toBe([
            "Duplicate entry ? for key 'k' (Connection: mysql-lines, SQL: insert into users (email, age) values (?, 41))",
            "Duplicate entry ? for key 'k'",
        ])->and(serialize($line))->not->toContain('ann@');
    });

    it('cleans a word for word copy of a message beneath', function (Closure $wrap) use ($failure) {
        $message = QueryMessage::for($wrap($failure()));

        expect($message)->not->toContain('ann@')->toContain('Duplicate entry ?');
    })->with([
        'of the query' => [fn (QueryException $e) => new RuntimeException('Import failed: '.$e->getMessage(), 0, $e)],
        'of the database\'s text' => [fn (QueryException $e) => new RuntimeException('Import failed: '.$e->getPrevious()->getMessage(), 0, $e->getPrevious())],
        'further down' => [fn (QueryException $e) => new RuntimeException($e->getMessage(), 0, new LogicException('x', 0, $e))],
        'in a deadlock' => [fn (QueryException $e) => new DeadlockException($e->getMessage(), 0, $e)],
    ]);

    it('cannot find a copy when the original is not kept', function () use ($failure) {
        expect(QueryMessage::for(new RuntimeException($failure()->getMessage())))->toContain('ann@example.com');
    });

    it('holds for a job and a scheduled task', function (string $unit) use ($failure) {
        $line = failedUnitLine($unit, $failure());

        expect($line['exception.message'] ?? $line['exception']['message'])->toContain('values (?, 41)')->and(serialize($line))->not->toContain('ann@');
    })->with(['job failed', 'task']);

    it('holds for exception objects and the export encoder', function () use ($failure) {
        $wrapped = new RuntimeException('x', 0, $failure());

        expect(json_encode([AnyValue::exception($failure()), ThrowableFields::for($wrapped)]))->toContain('values (?, 41)')->not->toContain('ann@');
    });

    it('holds for the line a sensor writes about its own failure', function () use ($failure) {
        config(['logging.default' => 'own', 'logging.channels.own' => ['driver' => 'monolog', 'handler' => TestHandler::class], 'observability-log.channel' => 'own']);
        $request = Request::create('/u');
        $request->setRouteResolver(fn () => throw $failure());

        (new RequestSensor)->handle($request, fn () => response('ok'));

        expect(Log::channel('own')->getLogger()->getHandlers()[0]->getRecords()[0]->message)
            ->toStartWith('[RequestSensor] Duplicate entry ?')->toContain('values (?, 41)');
    });
});

describe('the banned list by table', function () {
    it('takes the forms of the safe list', function (array $never, string $expected) {
        bindingsMode('named', $never);

        expect(writtenQuery("update users set email = ?, age = 5", ['a']))->toBe($expected);
    })->with([
        [['users.*'], 'update users set email = ?, age = ?'],
        [['users' => '*'], 'update users set email = ?, age = ?'],
        [['*'], 'update users set email = ?, age = ?'],
        [['users' => ['email']], 'update users set email = ?, age = 5'],
        [['EMAIL '], 'update users set email = ?, age = 5'],
        [['clubs' => '*'], "update users set email = 'a', age = 5"],
    ]);

    it('masks everything for a lone asterisk, the database\'s text included', function () {
        bindingsMode('named', ['*'], ['flows' => '*']);

        expect(writtenDriverText("Incorrect integer value: 'abc' for column 'age' at row 1"))->toBe("Incorrect integer value: ? for column 'age' at row 1");
    });

    it('finds a table by its name without the prefix of the connection', function () {
        $failure = function (string $text = 'gone') {
            config(['database.connections.prefixed' => ['driver' => 'pgsql', 'prefix' => 'app_']]);

            return QueryMessage::for(new QueryException('prefixed', 'update "app_users" set "email" = ?, "age" = ?', ['a', 5], new PDOException($text)));
        };
        $text = "insert or update on table \"app_users\" violates foreign key constraint \"k\"\nDETAIL:  Key (email)=(a@b) is not present in table \"x\".";

        bindingsMode('named', ['users.email']);
        expect($failure($text))->toContain('"email" = ?, "age" = 5')->not->toContain('a@b')
            ->and(QueryMessage::for(new PDOException($text)))->not->toContain('a@b');

        bindingsMode('named', safe: ['users' => ['age']]);
        expect($failure())->toContain('"email" = ?, "age" = 5');

        bindingsMode('named', safe: ['app_users' => ['age']]);
        expect($failure())->toContain('"email" = ?, "age" = 5');
    });
});

describe('a value that is left out once', function () {
    it('is left out everywhere it is compared', function (string $sql, array $bindings, string $expected) {
        bindingsMode('named', ['email']);

        expect(writtenQuery($sql, $bindings))->toBe($expected);
    })->with([
        'a search over several columns' => ['select * from t where (a like ? or email like ?) and b = ?', ['%S@x%', '%S@x%', 'ok'], "select * from t where (a like ? or email like ?) and b = 'ok'"],
        'other wildcards and case' => ['select * from t where a = ? or email like ?', ['s@X', '_S@x%'], 'select * from t where a = ? or email like ?'],
        'a literal' => ["select * from t where a = 'S@x' and email = ? and b = 'ok'", ['S@x'], "select * from t where a = ? and email = ? and b = 'ok'"],
        'from a literal' => ["select * from t where a = ? and email = 'it''s'", ["it's"], 'select * from t where a = ? and email = ?'],
        'an insert' => ['insert into t (username, email) values (?, ?)', ['S@x', 'S@x'], 'insert into t (username, email) values (?, ?)'],
        'nothing to compare' => ['insert into t (a, email, b, c) values (?, ?, ?, ?)', [null, null, '', '%'], "insert into t (a, email, b, c) values (null, ?, '', '%')"],
    ]);

    it('is left out of the database\'s text, on every line of the chain', function () {
        bindingsMode('named', ['email']);
        $e = queryFailure('insert into t (email, age) values (?, ?)', ['S@x', 'S@x'], text: "Incorrect integer value: 'S@x' for column 'age' at row 1");
        $line = reportedExceptionLine(new RuntimeException('x', 0, $e));

        expect($line['previous'])->toHaveCount(2)
            ->and(json_encode([$line['previous'], ThrowableFields::for($e), QueryMessage::for($e)]))->not->toContain('S@x');
    });
});

it('cleans a copy of the database\'s text as it is cleaned in the query it came from', function () {
    bindingsMode('named', ['email']);
    $text = "Incorrect integer value: 'S@x' for column 'age' at row 1";
    $query = queryFailure('insert into t (email, age) values (?, ?)', ['S@x', 'S@x'], text: $text);

    expect(QueryMessage::for(new RuntimeException('Import of "clubs" failed: '.$text, 0, $query)))
        ->toBe("Import of \"clubs\" failed: Incorrect integer value: ? for column 'age' at row 1");
});

describe('JSON', function () {
    it('hides a value with a banned key in it', function (string $sql, array $bindings, string $driver = 'mysql') {
        bindingsMode('named', ['email']);

        expect(writtenQuery($sql, $bindings, $driver))->toBe($sql);
    })->with([
        'a column saved whole' => ['update t set data = ?', ['{"a":[{"Email":"S@x"}]}']],
        'JSON inside JSON' => ['update t set data = ?', [json_encode(['a' => json_encode(['email' => 'S@x'])])]],
        'cut short' => ['update t set data = ?', ['{"email":"S@x']],
        'contains' => ['select * from t where data @> ?', ['{"email":"S@x"}'], 'pgsql'],
        'a patch' => ['update "t" set "data" = json_patch(ifnull("data", json(\'{}\')), json(?))', ['{"email":"S@x"}'], 'sqlite'],
        'a merge' => ['update t set data = json_merge_patch(data, ?)', ['{"email":"S@x"}']],
        'an object of scalars' => ['update t set data = json_array(?)', ['S@x']],
        'a key that is bound' => ['update t set data = json_object(?, ?)', ['email', 'S@x']],
        'a scalar in a patch' => ['update t set data = json_merge_patch(data, ?)', ['S@x']],
        'an unknown function' => ['update t set data = jsonb_strip_nulls(?)', ['S@x'], 'pgsql'],
    ]);

    it('hides a value paired with a banned key', function (string $sql, string $driver) {
        bindingsMode('named', ['email']);

        expect(writtenQuery($sql, ['S@x'], $driver))->not->toContain('S@x');
    })->with([
        ["update t set data = data || jsonb_build_object('email', ?::text)", 'pgsql'],
        ["update t set data = json_object('email', ?)", 'mysql'],
        ["update t set data = json_set(data, '$.email', ?)", 'mysql'],
    ]);

    it('shows what holds no banned key', function (string $sql, array $bindings, string $expected) {
        bindingsMode('named', ['email'], ['t' => ['data']]);

        expect(writtenQuery($sql, $bindings))->toBe($expected);
    })->with([
        ['update t set data = ?', ['{"a":1}'], "update t set data = '{\"a\":1}'"],
        ['update t set data = ?', ['[1, 2]'], "update t set data = '[1, 2]'"],
        ['update t set data = json_merge_patch(data, ?)', ['{"a":1}'], "update t set data = json_merge_patch(data, '{\"a\":1}')"],
        ["update t set data = json_object('a', ?)", ['x'], "update t set data = json_object('a', 'x')"],
        ["update t set data = json_set(data, '$.a', ?)", ['x'], "update t set data = json_set(data, '$.a', 'x')"],
    ]);

    it('masks a value that only looks like a path', function () {
        bindingsMode('mask');

        expect(writtenQuery("select jsonb_build_array('x', '{S@x}') from t where tags ?? 'S@x'", [], 'pgsql'))
            ->toBe('select jsonb_build_array(?, ?) from t where tags ?? ?');
    });
});

it('leaves out what may hold a value from text in another language', function (string $text, string $expected) {
    foreach (['mask', 'named'] as $mode) {
        bindingsMode($mode, ['email']);

        expect(writtenDriverText($text))->toBe($expected);
    }
})->with([
    'a German row' => ["7 FEHLER:  NULL-Wert in Spalte »id« von Relation »t« verletzt Not-Null-Constraint\nDETAIL:  Fehlgeschlagene Zeile enthält (null, null, jane@example.com).", "7 FEHLER:  NULL-Wert in Spalte ? verletzt Not-Null-Constraint\nDETAIL:  Fehlgeschlagene Zeile enthält (?)."],
    'a German value' => ['7 FEHLER:  ungültige Eingabesyntax für Typ integer: »jane@example.com«', '7 FEHLER:  ungültige Eingabesyntax für Typ integer: ?'],
    'a German key' => ["7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint »k«\nDETAIL:  Schlüssel »(email)=(jane@example.com)« existiert bereits.", '7 FEHLER:  doppelter Schlüsselwert verletzt Unique-Constraint ? existiert bereits.'],
    'a German excerpt' => ["7 FEHLER:  Syntaxfehler bei »foo«\nZEILE 1: select foo from t where email = S@x and\n               ^", '7 FEHLER:  Syntaxfehler bei ?'],
    'a French excerpt' => ["7 ERREUR:  erreur de syntaxe\nLIGNE 1 : select S@x\n   ^\nASTUCE : autre", "7 ERREUR:  erreur de syntaxe\nASTUCE : autre"],
    'a French row' => ["7 ERREUR:  une valeur NULL viole la contrainte\nDETAIL:  La ligne en échec contient (1, S@x, null).", "7 ERREUR:  une valeur NULL viole la contrainte\nDETAIL:  La ligne en échec contient (?)."],
    'a line of JSON' => ["7 ERROR:  invalid input syntax for type json\nCONTEXT:  JSON data, line 1: {\"email\":S@x...", "7 ERROR:  invalid input syntax for type json\nCONTEXT:  JSON data"],
    'quotes the other way round' => ['Wert «a» und »S@x« und “b” und „S@x“ falsch', 'Wert ? falsch'],
    'backticks' => ['Bad `S@x` here', 'Bad ? here'],
    'Latin-1' => ["Ung\xfcltig: \xbbS@x\xab hier", 'Ungültig: ? hier'],
    'a German SQL Server key' => ['Der doppelte Schlüsselwert ist (S@x).', 'Der doppelte Schlüsselwert ist (?).'],
    'two values' => ["Incorrect integer value: 'S@x' for column 'email' at row 1; value: 'y' for column 'age' at row 2", "Incorrect integer value: ? at row 2"],
]);

it('keeps the names in a MySQL foreign key message', function () {
    bindingsMode('mask');
    $text = '1452 Cannot add or update a child row: a foreign key constraint fails (`app`.`orders`, CONSTRAINT `k` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE)';

    expect(writtenDriverText($text))->toBe($text);
});

it('follows a new name back to its column', function (string $sql, string $driver) {
    bindingsMode('named', ['email']);

    expect(writtenQuery($sql, ['S@x'], $driver))->not->toContain('S@x');
})->with([
    ['select email "e" from users having e = ?', 'mysql'],
    ["select email 'e' from users having e = ?", 'mysql'],
    ['select * from (select e = email from users) x where x.e = ?', 'sqlsrv'],
    ['with x as (select title from clubs union all select email from users) select * from x where title = ?', 'pgsql'],
    ['with x as (select title from clubs union all select * from users) select * from x where title = ?', 'pgsql'],
    ['select * from (select title from clubs union select email from users) x where x.title = ?', 'mysql'],
    ['select title from clubs union select email from users order by title = ?', 'sqlite'],
    ['with x as (select * from a union select * from b), y as (select title from x) select * from y where title = ?', 'pgsql'],
    ['select * from (select lower(email) from users) x where x.lower = ?', 'pgsql'],
    ['select * from (select lower(email) from users) x where x.`lower(email)` = ?', 'mysql'],
]);

it('treats a double-quoted token that is no plain name as a value', function (string $driver) {
    $sql = 'select * from "t" where "t"."a b" = 1 and email = "S@x" and a = "S y"';

    bindingsMode('mask');
    expect(writtenQuery($sql, [], $driver))->toBe('select * from "t" where "t"."a b" = ? and email = ? and a = ?');

    bindingsMode('named', ['email']);
    expect(writtenQuery($sql, [], $driver))->toBe('select * from "t" where "t"."a b" = 1 and email = ? and a = ?');
})->with(['pgsql', 'sqlite', 'sqlsrv', 'other']);

it('hides the value of a reserved word used as a column', function (string $sql, array $bindings, string $expected) {
    bindingsMode('named', safe: ['status']);

    expect(writtenQuery($sql, $bindings))->toBe($expected);
})->with([
    ['select * from t where end = ? and status = ?', ['S@x', 'ok'], "select * from t where end = ? and status = 'ok'"],
    ['select * from t where (filter, status) = (?, ?)', ['S@x', 'ok'], 'select * from t where (filter, status) = (?, ?)'],
    ['select * from t where status = ? or some = ?', ['ok', 'S@x'], "select * from t where status = 'ok' or some = ?"],
]);

it('bans a quoted name with a dot by its last part and as a whole', function (string $banned) {
    bindingsMode('named', [$banned]);

    expect(writtenQuery('insert into t (`user.email`, a) values (?, ?)', ['S@x', 'ok']))->toBe("insert into t (`user.email`, a) values (?, 'ok')");
})->with(['email', 'user.email']);

it('leaves the comments of a query out', function (string $mode) {
    bindingsMode($mode);

    expect(writtenQuery("select/* S@x */a from t /* S@x */ where a is null -- S@x\n and b is null # S@x"))->toBe("select a from t where a is null\n and b is null");
})->with(['mask', 'named']);

it('cleans what is beneath a failed query and leaves the message that wraps it as written', function (string $mode) {
    bindingsMode($mode, ['email']);
    config(['database.connections.mysql-lines' => ['driver' => 'mysql']]);
    $beneath = new RuntimeException('dup key: { email: "S@x" }');
    $query = new QueryException('mysql-lines', 'update t set email = ?', ['S@x'], $beneath);
    $cleaned = 'dup key: { email: ? } (Connection: mysql-lines, SQL: update t set email = ?)';
    $own = 'Import of "clubs" failed (row 3, \'north\')';
    $top = new LogicException($own, 0, new RuntimeException($own.': '.$query->getMessage().' "x" (y)', 0, $query));

    $line = reportedExceptionLine($top);
    $messages = [$own.': '.$cleaned.' "x" (y)', $cleaned, 'dup key: { email: ? }'];

    expect($line['message'] ?? $line['exception.message'])->toBe($own)
        ->and(array_column($line['previous'], 'message'))->toBe($messages)
        ->and(array_column(ThrowableFields::for($top)['previous'], 'message'))->toBe($messages)
        ->and(AnyValue::exception($top)['exception.message'])->toBe($own)
        ->and(QueryMessage::for(new PDOException('Bad "S@x"', 0, $query)))->toBe('Bad ?');
})->with(['mask', 'named']);

describe('an asterisk in the place of a table', function () {
    it('bans in every table', function (array $never, string $expected) {
        bindingsMode('named', $never);

        expect(writtenQuery('update users set email = ?, age = 5', ['a']))->toBe($expected);
    })->with([
        [['*' => ['email']], 'update users set email = ?, age = 5'],
        [['*.email'], 'update users set email = ?, age = 5'],
        [['*' => '*'], 'update users set email = ?, age = ?'],
        [['*.*'], 'update users set email = ?, age = ?'],
    ]);

    it('is safe in every table, still subject to the banned list', function (array $safe, string $expected) {
        bindingsMode('named', ['email'], $safe);

        expect(writtenQuery('update users set email = ?, age = 5, b = 6', ['a']))->toBe($expected)
            ->and(ObservabilityLog::safeQueryTables())->toBe([]);
    })->with([
        [['*' => ['age', 'email']], 'update users set email = ?, age = 5, b = ?'],
        [['*.age'], 'update users set email = ?, age = 5, b = ?'],
        [['*' => '*'], 'update users set email = ?, age = 5, b = 6'],
        [['*.*'], 'update users set email = ?, age = 5, b = 6'],
        [['*', 'age'], 'update users set email = ?, age = 5, b = ?'],
    ]);

    it('needs more than a lone one in the safe list, which is also what PHP makes of a table named in digits', function (array $safe) {
        bindingsMode('named', safe: $safe);

        expect(writtenQuery('update users set email = ?, age = 5', ['a']))->toBe('update users set email = ?, age = ?')
            ->and(writtenQuery('update `2024` set email = ?, age = 5', ['a']))->toBe('update `2024` set email = ?, age = ?');
    })->with([[['*']], [[' * ']], [['2024' => '*']], [['users' => [], '2024' => '*']]]);

    it('reads a table named in digits from a plain entry', function (array $safe, string $expected) {
        bindingsMode('named', safe: $safe);

        expect(writtenQuery('update `2024` set email = ?, age = 5', ['a']))->toBe($expected)
            ->and(writtenQuery('update users set email = ?, age = 5', ['a']))->toBe('update users set email = ?, age = ?')
            ->and(ObservabilityLog::safeQueryTables())->toBe(['2024']);
    })->with([
        [['2024.*'], "update `2024` set email = 'a', age = 5"],
        [['2024.age'], 'update `2024` set email = ?, age = 5'],
    ]);

    it('bans everything on its own in the banned list', function (array $never) {
        bindingsMode('named', $never, ['*' => '*']);

        expect(writtenQuery('update users set email = ?, age = 5', ['a']))->toBe('update users set email = ?, age = ?');
    })->with([[['*']], [['2024' => '*']]]);
});

describe('a double-quoted name with a hyphen or a space', function () {
    it('hides every value of an expression that holds one', function (string $sql, array $bindings, string $driver) {
        bindingsMode('named', ['e-mail', 'first name']);

        expect(writtenQuery($sql, $bindings, $driver))->not->toContain('S@x')->toEndWith("and b = 'ok'");
    })->with([
        ['select * from t where ("e-mail", age) = (?, ?) and b = ?', ['S@x', 3, 'ok']],
        ['select * from t where coalesce("e-mail", phone) = ? and b = ?', ['S@x', 'ok']],
        ['select * from t where "first name" || city = ? and b = ?', ['S@x', 'ok']],
        ["select * from t where concat_ws(' ', \"e-mail\", bio) like ? and b = ?", ['%S@x%', 'ok']],
    ])->with(['pgsql', 'sqlite', 'sqlsrv']);

    it('hides the search term of a full text query the framework builds', function () {
        bindingsMode('named', ['e-mail']);
        config(['database.connections.full-text' => ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'x', 'password' => 'x', 'prefix' => '']]);
        $query = DB::connection('full-text')->table('t')->whereFullText(['e-mail', 'bio'], 'S@x');

        expect(QueryMessage::for(new QueryException('full-text', $query->toSql(), $query->getBindings(), new PDOException('gone'))))->not->toContain('S@x');
    });

    it('is checked as a column name in the columns of an insert', function () {
        $sql = 'insert into t ("e-mail", "first name", age) values (?, ?, ?)';

        bindingsMode('named', ['e-mail']);
        expect(writtenQuery($sql, ['S@x', 'Ann', 3], 'pgsql'))->toBe("insert into t (?, ?, age) values (?, 'Ann', 3)");

        bindingsMode('named', safe: ['t' => ['e-mail', 'age']]);
        expect(writtenQuery($sql, ['S@x', 'Ann', 3], 'pgsql'))->toBe("insert into t (?, ?, age) values ('S@x', ?, 3)");
    });
});

describe('a copy in the message that wraps a query', function () {
    it('is cleaned when it is only the driver\'s part of the text', function (string $mode) {
        bindingsMode($mode, ['email']);
        $pdo = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'S@x' for key 'users.k'");
        $pdo->errorInfo = ['23000', 1062, "Duplicate entry 'S@x' for key 'users.k'"];
        config(['database.connections.mysql-lines' => ['driver' => 'mysql']]);
        $query = new QueryException('mysql-lines', 'insert into users (email) values (?)', ['S@x'], $pdo);

        expect(QueryMessage::for(new RuntimeException('Import of "x" failed: '.$query->errorInfo[2], 0, $query)))
            ->toBe("Import of \"x\" failed: Duplicate entry ? for key 'users.k'")
            ->and(QueryMessage::for(new RuntimeException('Import of "x" failed: '.$pdo->errorInfo[2], 0, $pdo)))
            ->toBe("Import of \"x\" failed: Duplicate entry ? for key 'users.k'");
    })->with(['mask', 'named']);

    it('is cleaned when it is the query', function (string $mode, string $shown) {
        bindingsMode($mode, ['email']);
        config(['database.connections.raw' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $query = new QueryException('raw', "update t set email = ?, age = ? where b = 'S@x'", ['S@x', 5], new PDOException('gone'));

        expect(QueryMessage::for(new RuntimeException('Failed "x": '.$query->getRawSql().' (y)', 0, $query)))
            ->toBe('Failed "x": update t set email = ?, age = '.$shown.' where b = ? (y)')
            ->and(QueryMessage::for(new RuntimeException('Failed "x": '.$query->getSql(), 0, $query)))->not->toContain('S@x');
    })->with([['mask', '?'], ['named', '5']]);

    it('does not ask for the raw query when the message does not hold it', function () {
        bindingsMode('mask');
        $query = new class('mysql', 'update t set a = ?', ['S@x'], new PDOException('gone')) extends QueryException
        {
            public function getRawSql(): string
            {
                throw new LogicException('asked');
            }
        };

        expect(QueryMessage::for(new RuntimeException('Failed: '.$query->getMessage(), 0, $query)))->toContain('set a = ?')
            ->and(QueryMessage::for(new RuntimeException('Failed: update t set a = 1', 0, $query)))->toBe('Failed: update t set a = 1');
    });

    it('is cleaned when it is of any exception beneath the query', function (string $mode) {
        bindingsMode($mode, ['email']);
        $beneath = new RuntimeException('dup key { email: "S@x" }');
        $query = new QueryException('mysql', 'insert into users (email) values (?)', ['S@x'], $beneath);

        expect(QueryMessage::for(new RuntimeException('Import of "x" failed: '.$beneath->getMessage(), 0, $query)))
            ->toBe('Import of "x" failed: dup key { email: ? }');
    })->with(['mask', 'named']);
});

it('finds a hidden value in a near copy and inside JSON', function (string $copy) {
    bindingsMode('named', ['email']);

    expect(writtenQuery('insert into t (a, email, b) values (?, ?, ?)', [$copy, 'S@x', 'ok']))->toBe("insert into t (a, email, b) values (?, ?, 'ok')")
        ->and(writtenQuery('insert into t (a, email, b) values (?, ?, ?)', ['s@x', $copy, 'ok']))->toBe("insert into t (a, email, b) values (?, ?, 'ok')");
})->with(["S@x \n", '+S@x*', '"S@x"', '{"user":"S@x"}', '["y", {"a":["%s@X%"]}]', '{"user":"S@x","bro', '{S@x,y}']);

it('reads a subscript as a key of the column', function () {
    bindingsMode('named', ['email']);

    expect(writtenQuery("update t set data['email'] = ?, data['a']['b'] = ? where data['a']['email'] = ? and data[?] = ? and tags[1] = ?", ['S@x', 'ok', 'S@x', 'email', 'S@x', 'fine'], 'pgsql'))
        ->toBe("update t set data['email'] = ?, data['a']['b'] = 'ok' where data['a']['email'] = ? and data[?] = ? and tags[1] = 'fine'");
});

describe('a function with a schema in front of it, or in quotes', function () {
    it('hides what the plain function hides', function (string $sql, string $driver) {
        bindingsMode('named', ['email']);

        expect(writtenQuery($sql.' where b = ?', ['S@x', 'ok'], $driver))->not->toContain('S@x')->toEndWith("where b = 'ok'");
    })->with([
        ["update t set data = pg_catalog.jsonb_build_object('email', ?)", 'pgsql'],
        ["update t set data = \"pg_catalog\".\"jsonb_build_object\"('email', ?)", 'pgsql'],
        ["update t set data = \"jsonb_build_object\"('email', ?)", 'pgsql'],
        ["update t set data = db.pg_catalog.jsonb_build_object('email', ?)", 'pgsql'],
        ['update t set data = pg_catalog.jsonb_build_array(?)', 'pgsql'],
        ['update t set data = pg_catalog.to_jsonb(?)', 'pgsql'],
        ["update t set data = pg_catalog.jsonb_set(data, '{email}', ?)", 'pgsql'],
        ["update t set data = \"jsonb_set\"(data, '{email}', ?)", 'pgsql'],
        ["update t set data = `json_set`(data, '$.email', ?)", 'mysql'],
        ["update t set data = [dbo].[json_modify](data, '$.email', ?)", 'sqlsrv'],
        ['update t set a = pg_catalog.lower(email) || ?', 'pgsql'],
        ["update t set a = pg_catalog.concat_ws(' ', name, email, ?)", 'pgsql'],
        ["update t set a = \"pg_catalog\".\"coalesce\"(email, ?)", 'pgsql'],
        ['update t set a = public.my_function(?)', 'pgsql'],
        ['update t set a = [dbo].[my_function](b, ?)', 'sqlsrv'],
        ["update t set a = t.data.value('(/email)[1]', 'varchar') + ?", 'sqlsrv'],
    ]);

    it('hides a comparison with one around a banned column', function (string $expression) {
        bindingsMode('named', ['email']);

        expect(writtenQuery('select * from t where '.$expression.' = ? and b = ?', ['S@x', 'ok'], 'pgsql'))->not->toContain('S@x')->toEndWith("and b = 'ok'");
    })->with(['pg_catalog.lower(email)', '"pg_catalog"."upper"("email")', "pg_catalog.concat_ws(' ', name, email)", 'public.my_function(a)', "pg_catalog.jsonb_extract_path_text(data, 'email')"]);

    it('shows what the plain function shows', function (string $expression, string $driver = 'pgsql') {
        bindingsMode('named', ['email'], ['t' => ['a', 'b', 'data']]);

        expect(writtenQuery('select * from t where '.$expression.' = ?', ['ok'], $driver))->toEndWith(" = 'ok'");
    })->with([
        ['pg_catalog.lower(a)'], ['"pg_catalog"."lower"("a")'], ['"lower"(a)'], ['pg_catalog.concat_ws(b, a)'], ['public.coalesce(a, b)'], ['[dbo].[upper]([a])', 'sqlsrv'],
        ["pg_catalog.jsonb_extract_path_text(data, 'size')"], ['a::pg_catalog.text'], ['cast(a as pg_catalog.text)'],
    ]);

    it('gives its name to a column selected without an alias', function (string $function) {
        bindingsMode('named', ['email']);

        expect(writtenQuery('select * from (select '.$function.'(email) from users) x where x.lower = ?', ['S@x'], 'pgsql'))->not->toContain('S@x');
    })->with(['lower', 'pg_catalog.lower', '"lower"', '"pg_catalog"."lower"']);
});

it('hides a value given to or compared with a function it does not know', function (string $expression, array $bindings, string $driver = 'pgsql') {
    bindingsMode('named', ['email']);

    expect(writtenQuery('update t set c = 1 where '.$expression.' and b = ?', [...$bindings, 'ok'], $driver))->not->toContain('S@x')->toEndWith("and b = 'ok'");
})->with([
    'given' => ['my_function(a, ?)', ['S@x']],
    'compared' => ['my_function(a) = ?', ['S@x']],
    'around a known one' => ['my_function(lower(a)) = ?', ['S@x']],
    'inside a known one' => ['lower(my_function(a)) = ?', ['S@x']],
    'in quotes' => ['"my_function"(a, ?)', ['S@x']],
    'with a schema' => ['public.my_function(a, ?)', ['S@x']],
    'a literal' => ["my_function(a, 'S@x')", []],
    'MySQL' => ['MY_FUNCTION(a, ?)', ['S@x'], 'mysql'],
]);

it('knows the functions the query builder writes', function (string $driver, Closure $where) {
    bindingsMode('named', ['email']);
    config(['database.connections.builder' => ['driver' => $driver, 'host' => 'x', 'database' => ':memory:', 'prefix' => '']]);
    $query = $where(DB::connection('builder')->table('t'));

    expect(QueryMessage::for(new QueryException('builder', $query->toSql(), $query->getBindings(), new PDOException('gone'))))->toContain("'shown'");
})->with(['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'])->with([
    'date' => [fn ($query) => $query->whereDate('a', 'shown')],
    'time' => [fn ($query) => $query->whereTime('a', 'shown')],
    'year' => [fn ($query) => $query->whereYear('a', 'shown')],
]);

it('knows the full text functions the query builder writes', function (string $driver) {
    bindingsMode('named', ['email']);
    config(['database.connections.builder' => ['driver' => $driver, 'host' => 'x', 'database' => 'x', 'prefix' => '']]);
    $query = DB::connection('builder')->table('t')->whereFullText(['a', 'b'], 'shown');

    expect(QueryMessage::for(new QueryException('builder', $query->toSql(), $query->getBindings(), new PDOException('gone'))))->toContain("'shown'");
})->with(['mysql', 'mariadb', 'pgsql']);

it('does not take a word before a bracket for a function', function (string $condition) {
    bindingsMode('named', ['email']);

    expect(writtenQuery('select * from t where '.$condition, ['ok'], 'pgsql'))->toContain("'ok'");
})->with(['a in (?)', 'a = any (array[?])', 'not (a = ?)', 'a not in (?)', 'a = (?)', 'a like (?)', 'a is not null and (a = ?)', 'a between (?) and (b)']);

describe('a name written in a string', function () {
    it('is only trusted when it is plain', function (string $expression, string $driver) {
        bindingsMode('named', ['email']);

        expect(writtenQuery('update t set data = '.$expression.', b = ?', ['S@x', 'ok'], $driver))->not->toContain('S@x')->toEndWith("b = 'ok'");
    })->with([
        'a backslash' => ["json_object('e\\mail', ?)", 'mysql'],
        'a backslash in double quotes' => ['json_object("e\\mail", ?)', 'mysql'],
        'a doubled quote' => ["json_object('e''mail', ?)", 'mysql'],
        'a hex string' => ["json_object(x'656d61696c', ?)", 'mysql'],
        'a hex number' => ['json_object(0x656d61696c, ?)', 'mysql'],
        'a character set' => ["json_object(_utf8mb4'e-mail', ?)", 'mysql'],
        'a character set apart' => ["json_object(_utf8mb4 'email', ?)", 'mysql'],
        'a national string' => ["json_object(N'e-mail', ?)", 'mysql'],
        'concat' => ["json_object(concat('e', 'mail'), ?)", 'mysql'],
        'two strings' => ["json_object('e' 'mail', ?)", 'mysql'],
        'a percent sign' => ["json_object('e%6dail', ?)", 'mysql'],
        'an escape string' => ["jsonb_build_object(E'\\x65mail', ?)", 'pgsql'],
        'a Unicode string' => ["jsonb_build_object(U&'\\0065mail', ?)", 'pgsql'],
        'dollar quotes' => ['jsonb_build_object($$e-mail$$, ?)', 'pgsql'],
        'a path' => ["json_set(data, '$.e\\mail', ?)", 'mysql'],
        'a Unicode escape in a path' => ["json_set(data, '$.\"\\u0065mail\"', ?)", 'mysql'],
        'a path with a character set' => ["json_set(data, _utf8mb4'$.e-mail', ?)", 'mysql'],
        'a path built with concat' => ["json_set(data, concat('$.', 'email'), ?)", 'mysql'],
        'a hex path' => ["json_set(data, x'242e656d61696c', ?)", 'mysql'],
        'a PostgreSQL path' => ["jsonb_set(data, '{\"\\u0065mail\"}', ?)", 'pgsql'],
        'an arrow path' => ["data->>'$.e\\mail' + ?", 'mysql'],
        'an arrow path in hex' => ["data->>x'242e656d61696c' + ?", 'mysql'],
        'an arrow key' => ["(data->>E'\\x65mail') || ?", 'pgsql'],
        'an arrow key in two parts' => ["(data->>'e'\n'mail') || ?", 'pgsql'],
        'an arrow key built with a function' => ["(data->>concat('e', 'mail')) || ?", 'pgsql'],
        'a subscript' => ["data[E'\\x65mail'] || ?", 'pgsql'],
        'a subscript that is built' => ["data['e' || 'mail'] || ?", 'pgsql'],
        'a document built with concat' => ["concat('{\"email\":\"', ?, '\"}')", 'mysql'],
        'a document with escaped quotes built with concat' => ["concat('{\\\"email\\\":\\\"', ?, '\\\"}')", 'mysql'],
    ]);

    it('is only trusted when it is plain in a document', function (string $literal, string $driver) {
        bindingsMode('named', ['email']);

        expect(writtenQuery('update t set data = '.$literal.', b = ?', ['ok'], $driver))->toBe("update t set data = ?, b = 'ok'");
    })->with([
        ["'{\"e\\mail\":\"S@x\"}'", 'mysql'],
        ["'{\\\"e\\mail\\\":\\\"S@x\\\"}'", 'mysql'],
        ["'\\{\"e\\mail\":\"S@x\"}'", 'mysql'],
        ["'{\"e%6dail\":\"S@x\"}'", 'mysql'],
        ["'{\"\\u0065mail\":\"S@x\"}'", 'pgsql'],
        ["E'\\x7b\"email\":\"S@x\"}'", 'pgsql'],
        ["x'7b22656d61696c223a22534078227d'", 'mysql'],
        ['0x7b22656d61696c223a22534078227d', 'mysql'],
        ["_utf8mb4'{\"a\":\"S@x\"}'", 'mysql'],
    ]);

    it('hides everything when a new name for a column is not plain', function () {
        bindingsMode('named', ['email']);

        expect(writtenQuery("select email as 'e\\x' from users having ex = ?", ['S@x']))->not->toContain('S@x');
    });

    it('is read as before when it is plain', function (string $expression, string $driver) {
        bindingsMode('named', ['email']);

        expect(writtenQuery('update t set data = '.$expression, str_contains($expression, '?') ? ['ok'] : [], $driver))
            ->toBe('update t set data = '.str_replace('?', "'ok'", $expression));
    })->with([
        ["json_object('a-b c', ?)", 'mysql'],
        ['json_object("a", ?)', 'mysql'],
        ["json_set(data, '$.a[0].\"b c\"', ?)", 'mysql'],
        ["jsonb_set(data, '{\"a\",b}', ?)", 'pgsql'],
        ["(data->'a'->>'b') || ?", 'pgsql'],
        ["(data->0->>'b') || ?", 'pgsql'],
        ["data['a'] || ?", 'pgsql'],
        ["'{\"a\": \"it''s 5%\"}'", 'mysql'],
        ["'{a,b}'", 'pgsql'],
        ["'it\\'s'", 'mysql'],
    ]);
});

it('hides what goes with a path that covers every key', function (string $expression, string $driver) {
    bindingsMode('named', ['email']);

    expect(writtenQuery('select * from t where '.$expression.' = ? and b = ?', ['S@x', 'ok'], $driver))->not->toContain('S@x')->toEndWith("and b = 'ok'");
})->with([
    ["json_extract(data, '$.*')", 'mysql'],
    ["json_unquote(json_extract(data, '$**.a'))", 'mysql'],
    ["json_extract(data, '$.a[*]')", 'mysql'],
    ["json_extract(data, '$.a', '$.b.*')", 'mysql'],
    ["json_value(data, 'lax $.*')", 'sqlsrv'],
    ["data->'$.*'", 'mysql'],
    ["data->>'$**.a'", 'mysql'],
    ["data->>'*'", 'pgsql'],
    ["data#>>'{*}'", 'pgsql'],
    ["data['*']", 'pgsql'],
]);

describe('a numeric key', function () {
    it('is checked as a name in a JSON object, at any depth', function (string $document) {
        bindingsMode('named', ['123']);

        expect(writtenQuery('update t set data = ?, b = ?', [$document, 'ok']))->toBe("update t set data = ?, b = 'ok'")
            ->and(writtenQuery("update t set data = '".$document."', b = ?", ['ok'], 'pgsql'))->toBe("update t set data = ?, b = 'ok'");
    })->with([
        '{"123":"SECRET"}',
        '{"a":{"b":{"123":"SECRET"}}}',
        '[{"a":1},{"123":"SECRET"}]',
        '{"0":"a","1":"b","123":"SECRET"}',
        '{"a":"{\"123\":\"SECRET\"}"}',
    ]);

    it('counts from nought in an object and not in a list', function () {
        bindingsMode('named', ['0', '1']);

        expect(writtenQuery('update t set data = ?', ['{"0":"a","1":"b"}']))->toBe('update t set data = ?')
            ->and(writtenQuery('update t set data = ?', ['["a","b"]']))->toBe("update t set data = '[\"a\",\"b\"]'")
            ->and(writtenQuery('update t set data = ?', ['{"a":[["b"],"c"]}']))->toBe("update t set data = '{\"a\":[[\"b\"],\"c\"]}'");
    });

    it('is checked in a path, where a position in a list is not', function (string $path, string $driver, bool $isName) {
        bindingsMode('named', ['123']);

        expect(writtenQuery('select * from t where '.$path.' = ?', ['x'], $driver))->toBe('select * from t where '.$path.' = '.($isName ? '?' : "'x'"));
    })->with([
        ["json_extract(data, '$.\"123\"')", 'mysql', true],
        ["json_extract(data, '$.123')", 'mysql', true],
        ["json_extract(data, '$.a.123.b')", 'mysql', true],
        ["data->>'123'", 'pgsql', true],
        ["data['123']", 'pgsql', true],
        ["data#>>'{a,123}'", 'pgsql', true],
        ["json_extract(data, '$.\"a[123]\"')", 'mysql', false],
        ["json_extract(data, '$[123]')", 'mysql', false],
        ["json_extract(data, '$.a[123].b')", 'mysql', false],
        ['data->>123', 'pgsql', false],
        ['data[123]', 'pgsql', false],
    ]);

    it('is checked where it is given to a function', function () {
        bindingsMode('named', ['123']);

        expect(writtenQuery("update t set data = json_object('123', ?)", ['x']))->not->toContain("'x'");
    });
});
