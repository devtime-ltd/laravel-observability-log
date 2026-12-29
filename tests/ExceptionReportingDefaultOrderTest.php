<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Throwable;

class ExceptionReportingDefaultOrderTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        ExceptionSensor::using(null);
        ExceptionSensor::extend(null);
        ExceptionSensor::message(null);

        $app['config']->set('observability-log.exceptions.channel', 'test-observability');
        $app['config']->set('logging.channels.test-observability', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);

        $app->afterResolving(ExceptionHandler::class, function ($handler) {
            $handler->reportable(fn (Throwable $e) => ! $e instanceof RuntimeException);
        });
    }

    public function test_a_report_callback_registered_before_boot_still_stops_the_line(): void
    {
        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        $this->assertSame([], $this->exceptionLines());
    }

    public function test_an_exception_no_callback_stops_is_logged(): void
    {
        app(ExceptionHandler::class)->report(new \LogicException('boom'));

        $this->assertCount(1, $this->exceptionLines());
    }

    private function exceptionLines(): array
    {
        $handler = app('log')->channel('test-observability')->getLogger()->getHandlers()[0];

        return array_values(array_filter(
            $handler->getRecords(),
            fn ($record) => $record->message === 'error.exception',
        ));
    }
}
