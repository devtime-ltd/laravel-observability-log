<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\JobSensor;
use DevtimeLtd\LaravelObservabilityLog\ScheduledTaskSensor;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\TestHandler;

const MASKED = ['observability-log.exceptions.mask_query_bindings' => true];

const MYSQL_DETAILS = ['driver' => 'mysql', 'host' => 'db.internal', 'port' => 3306, 'database' => 'app', 'unix_socket' => null];

function failedInsert(): QueryException
{
    config([
        'database.default' => 'bindings',
        'database.connections.bindings' => ['driver' => 'sqlite', 'database' => ':memory:'],
    ]);

    try {
        DB::insert('insert into members (name, email) values (?, ?)', ['Ann Example', 'ann@example.com']);
    } catch (QueryException $e) {
        return $e;
    }

    throw new LogicException('the insert did not fail');
}

function mysqlFailure(array $bindings, string $driverMessage = 'SQLSTATE[HY000]: gone away'): QueryException
{
    return new QueryException('mysql', 'select * from members where email = ?', $bindings, new PDOException($driverMessage), MYSQL_DETAILS);
}

function failedUnitLine(string $unit, Throwable $e, array $config = []): array
{
    config([
        'observability-log.jobs.channel' => 'unit-lines',
        'observability-log.schedule.channel' => 'unit-lines',
        'logging.channels.unit-lines' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ...$config,
    ]);

    $job = fakeJob();
    $task = new ScheduledEvent(new CacheEventMutex(app('cache')), 'php artisan inspire');

    match ($unit) {
        'job exception' => [
            JobSensor::recordProcessing(new JobProcessing('redis', $job)),
            JobSensor::recordExceptionOccurred(new JobExceptionOccurred('redis', $job, $e)),
        ],
        'job failed' => [
            JobSensor::recordProcessing(new JobProcessing('redis', $job)),
            JobSensor::recordFailed(new JobFailed('redis', $job, $e)),
        ],
        'task' => [
            ScheduledTaskSensor::recordStarting(new ScheduledTaskStarting($task)),
            ScheduledTaskSensor::recordFailed(new ScheduledTaskFailed($task, $e)),
        ],
    };

    $records = app('log')->channel('unit-lines')->getLogger()->getHandlers()[0]->getRecords();

    expect($records)->toHaveCount(1)
        ->and($records[0]->message)->toBe($unit === 'task' ? 'schedule.task' : 'job.attempt');

    return $records[0]->context;
}

beforeEach(function () {
    foreach ([JobSensor::class, ScheduledTaskSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
        app()->forgetInstance($sensor);
    }

    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);
    ExceptionSensor::message(null);
});

it('writes the message as thrown by default', function () {
    $e = failedInsert();

    expect(reportedExceptionLine($e)['message'])->toBe($e->getMessage())->toContain('ann@example.com');
});

it('leaves the placeholders in when masking', function () {
    $line = reportedExceptionLine(failedInsert(), MASKED);

    expect($line['message'])->toContain('no such table: members')
        ->toContain('Connection: bindings')
        ->toContain('SQL: insert into members (name, email) values (?, ?)')
        ->and(serialize($line))->not->toContain('ann@example.com')->not->toContain('Ann Example');
});

it('matches the framework\'s own format', function () {
    expect(reportedExceptionLine(mysqlFailure(['ann@example.com']), MASKED)['message'])
        ->toBe(mysqlFailure([])->getMessage());
});

it('masks whenever the field list is enforced', function (?string $preset) {
    $line = reportedExceptionLine(new RuntimeException('wrapped', 0, failedInsert()), [
        'observability-log.fields.enforce' => true,
        'observability-log.fields.preset' => $preset,
        'observability-log.fields.add' => ['error.exception' => ['message', 'previous.message']],
    ]);

    expect($line['previous'][0]['message'])->toContain('values (?, ?)')
        ->and(serialize($line))->not->toContain('ann@example.com');
})->with(['standard', 'strict']);

it('masks a query exception in the previous chain and the exceptions that copy its message', function () {
    $query = failedInsert();
    $deadlock = new DeadlockException($query->getMessage(), 0, $query);

    $line = reportedExceptionLine(new RuntimeException($deadlock->getMessage().' (View: members.blade.php)', 0, $deadlock), MASKED);

    expect($line['message'])->toEndWith('values (?, ?)) (View: members.blade.php)')
        ->and($line['previous'][0]['message'])->toContain('values (?, ?)')
        ->and($line['previous'][1]['message'])->toContain('values (?, ?)')
        ->and(serialize($line))->not->toContain('ann@example.com');
});

it('leaves other messages alone', function () {
    expect(reportedExceptionLine(new RuntimeException('is it ? yes'), MASKED)['message'])->toBe('is it ? yes');
});

it('masks a value the driver quotes in its own message', function () {
    $e = mysqlFailure(['ann@example.com'], "Duplicate entry 'ann@example.com' for key 'members_email'");

    expect(reportedExceptionLine($e, MASKED)['message'])->toStartWith("Duplicate entry ? for key 'members_email' (Connection: mysql");
});

describe('a query that fails inside a job or a scheduled task', function () {
    it('keeps the message as thrown by default', function (string $unit) {
        $e = failedInsert();

        expect(failedUnitLine($unit, $e)['exception']['message'])->toBe($e->getMessage())->toContain('ann@example.com');
    })->with(['job exception', 'job failed', 'task']);

    it('leaves the placeholders in when masking', function (string $unit) {
        $line = failedUnitLine($unit, failedInsert(), MASKED);

        expect($line['exception']['message'])->toContain('no such table: members')->toContain('values (?, ?)')
            ->and(serialize($line))->not->toContain('ann@example.com')->not->toContain('Ann Example');
    })->with(['job exception', 'job failed', 'task']);

    it('masks whenever the field list is enforced', function (string $unit) {
        $line = failedUnitLine($unit, failedInsert(), [
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'standard',
        ]);

        expect($line['exception']['message'])->toContain('values (?, ?)')
            ->and(serialize($line))->not->toContain('ann@example.com');
    })->with(['job exception', 'job failed', 'task']);
});
