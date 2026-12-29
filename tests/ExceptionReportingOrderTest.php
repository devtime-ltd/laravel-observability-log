<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Throwable;

class ExceptionReportingOrderTest extends TestCase
{
    private static int $stops = 0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        self::$stops = 0;

        ExceptionSensor::using(null);
        ExceptionSensor::extend(null);
        ExceptionSensor::message(null);

        $app['config']->set('observability-log.exceptions.report_first', true);
        $app['config']->set('observability-log.exceptions.channel', 'test-observability');
        $app['config']->set('logging.channels.test-observability', [
            'driver' => 'monolog',
            'handler' => TestHandler::class,
        ]);

        $app->afterResolving(ExceptionHandler::class, function ($handler) {
            $handler->reportable(function (Throwable $e) {
                self::$stops++;

                return false;
            });
        });
    }

    public function test_a_reportable_added_through_after_resolving_before_boot_cannot_stop_the_line(): void
    {
        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        $this->assertSame(1, self::$stops);
        $this->assertCount(1, $this->exceptionLines());
        $this->assertSame(RuntimeException::class, $this->exceptionLines()[0]->context['class']);
    }

    public function test_a_reportable_after_the_package_returning_false_leaves_one_line(): void
    {
        $handler = app(ExceptionHandler::class);
        $handler->reportable(fn (Throwable $e) => false);

        $handler->report(new RuntimeException('boom'));

        $this->assertCount(1, $this->exceptionLines());
    }

    public function test_a_rebuilt_handler_is_wired_once(): void
    {
        app(ExceptionHandler::class);
        app()->forgetInstance(ExceptionHandler::class);

        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        $this->assertCount(1, $this->exceptionLines());
    }

    public function test_a_handler_resolved_before_the_package_boots_is_wired(): void
    {
        $handler = $this->handlerResolvedBeforeBoot();

        $handler->report(new RuntimeException('boom'));

        $this->assertCount(1, $this->exceptionLines());
    }

    public function test_a_handler_resolved_before_the_package_boots_gets_the_callback_appended(): void
    {
        $handler = $this->handlerResolvedBeforeBoot(function (Handler $handler) {
            $handler->reportable(fn (Throwable $e) => false);
        });

        $handler->report(new RuntimeException('boom'));

        $this->assertSame([], $this->exceptionLines());
    }

    public function test_an_exception_with_its_own_report_method_is_not_logged(): void
    {
        app(ExceptionHandler::class)->report(new class('boom') extends RuntimeException
        {
            public function report(): void {}
        });

        $this->assertSame([], $this->exceptionLines());
    }

    public function test_a_faked_exception_is_not_logged(): void
    {
        app(ExceptionHandler::class);

        Exceptions::fake();

        report(new RuntimeException('boom'));

        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame([], $this->exceptionLines());
    }

    public function test_the_handler_dont_report_list_is_respected(): void
    {
        $handler = app(ExceptionHandler::class);
        $handler->dontReport(RuntimeException::class);

        $handler->report(new RuntimeException('boom'));

        $this->assertSame([], $this->exceptionLines());
    }

    public function test_exceptions_the_framework_never_reports_are_not_logged(): void
    {
        app(ExceptionHandler::class)->report(ValidationException::withMessages(['email' => 'invalid']));

        $this->assertSame([], $this->exceptionLines());
    }

    private function handlerResolvedBeforeBoot(?\Closure $before = null): Handler
    {
        $handler = new Handler(app());

        if ($before) {
            $before($handler);
        }

        app()->instance(ExceptionHandler::class, $handler);

        $provider = new ObservabilityLogServiceProvider(app());

        (fn () => $this->registerExceptionSensor())->call($provider);

        return $handler;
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
