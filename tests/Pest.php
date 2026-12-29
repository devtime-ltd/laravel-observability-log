<?php

use DevtimeLtd\LaravelObservabilityLog\Tests\TestCase;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Queue\Job as JobContract;
use Monolog\Handler\TestHandler;

uses(TestCase::class)->in(__DIR__);

function fakeJob(array $overrides = []): JobContract
{
    $defaults = [
        'resolveName' => 'App\\Jobs\\SendEmail',
        'getName' => 'App\\Jobs\\SendEmail',
        'getJobId' => 'job-1',
        'getQueue' => 'default',
        'attempts' => 1,
        'maxTries' => 3,
    ];

    $values = array_merge($defaults, $overrides);

    $mock = Mockery::mock(JobContract::class);
    foreach ($values as $method => $return) {
        $mock->shouldReceive($method)->andReturn($return);
    }

    return $mock;
}

function reportedExceptionLine(Throwable $e, array $config = []): array
{
    config([
        'observability-log.exceptions.channel' => 'exception-lines',
        'logging.channels.exception-lines' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        ...$config,
    ]);

    app(ExceptionHandler::class)->report($e);

    $records = app('log')->channel('exception-lines')->getLogger()->getHandlers()[0]->getRecords();

    expect($records)->not->toBeEmpty();

    return end($records)->context;
}
