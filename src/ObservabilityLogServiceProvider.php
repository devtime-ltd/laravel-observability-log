<?php

namespace DevtimeLtd\LaravelObservabilityLog;

use DevtimeLtd\LaravelObservabilityLog\Console\ExportCheckCommand;
use DevtimeLtd\LaravelObservabilityLog\Console\ExportCommand;
use DevtimeLtd\LaravelObservabilityLog\Console\ExportDaemonCommand;
use DevtimeLtd\LaravelObservabilityLog\Console\HeartbeatCommand;
use DevtimeLtd\LaravelObservabilityLog\Console\SourceMapsCommand;
use DevtimeLtd\LaravelObservabilityLog\Console\TestAlertCommand;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Identity;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Log\Context\Events\ContextDehydrating;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickTerminated;
use Monolog\Logger as MonologLogger;
use Psr\Http\Message\RequestInterface;
use Throwable;

class ObservabilityLogServiceProvider extends ServiceProvider
{
    public const QUERY_LISTENER_BINDING = 'devtime-ltd.observability-log.query-listener';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/observability-log.php', 'observability-log');

        $this->app->singleton(JobSensor::class);
        $this->app->singleton(CommandSensor::class);
        $this->app->singleton(ScheduledTaskSensor::class);
        $this->app->singleton(OutgoingHttpSensor::class);
        $this->app->scoped(TraceContext::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/observability-log.php' => config_path('observability-log.php'),
        ], 'observability-log');

        $this->registerExportDriver();

        $this->registerClientSensor();

        $this->registerExceptionSensor();

        if ($this->app->runningInConsole()) {
            $this->commands([
                HeartbeatCommand::class,
                TestAlertCommand::class,
                ExportDaemonCommand::class,
                ExportCommand::class,
                ExportCheckCommand::class,
                SourceMapsCommand::class,
            ]);
        }

        Event::listen(JobQueued::class, [JobSensor::class, 'recordQueued']);
        Event::listen(JobProcessing::class, [JobSensor::class, 'recordProcessing']);
        Event::listen(JobProcessed::class, [JobSensor::class, 'recordProcessed']);
        Event::listen(JobExceptionOccurred::class, [JobSensor::class, 'recordExceptionOccurred']);
        Event::listen(JobFailed::class, [JobSensor::class, 'recordFailed']);

        Event::listen(CommandStarting::class, [CommandSensor::class, 'recordStarting']);
        Event::listen(CommandFinished::class, [CommandSensor::class, 'recordFinished']);

        Event::listen(ScheduledTaskStarting::class, [ScheduledTaskSensor::class, 'recordStarting']);
        Event::listen(ScheduledTaskFinished::class, [ScheduledTaskSensor::class, 'recordFinished']);
        Event::listen(ScheduledBackgroundTaskFinished::class, [ScheduledTaskSensor::class, 'recordBackgroundFinished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduledTaskSensor::class, 'recordFailed']);
        Event::listen(ScheduledTaskSkipped::class, [ScheduledTaskSensor::class, 'recordSkipped']);

        Event::listen(RequestSending::class, [OutgoingHttpSensor::class, 'recordSending']);
        Event::listen(ResponseReceived::class, [OutgoingHttpSensor::class, 'recordReceived']);
        Event::listen(ConnectionFailed::class, [OutgoingHttpSensor::class, 'recordConnectionFailed']);

        Event::listen(ContextDehydrating::class, function (ContextDehydrating $event): void {
            TraceContext::dehydrating($event->context);
            Identity::dehydrating($event->context);
        });
        Event::listen(Looping::class, function (): void {
            TraceContext::reset();
        });
        $this->callAfterResolving(HttpFactory::class, function (HttpFactory $http): void {
            $http->globalRequestMiddleware(fn (RequestInterface $request) => TraceContext::propagate($request));
        });

        $this->registerSharedQueryListener();

        $this->app->booted(static fn () => FieldList::guardChannels());
    }

    private function registerExportDriver(): void
    {
        Log::extend(ExportHandler::DRIVER, fn ($app, array $config) => new MonologLogger(
            $config['name'] ?? $app->environment(),
            [ExportHandler::forChannel($config)],
        ));

        $flush = static function (): void {
            ExportHandler::flushAll();
        };

        // Looping stops at the first listener to return a value, so this one is not deferred.
        Event::listen(Looping::class, $flush);

        $this->app->booted(static function () use ($flush): void {
            Event::listen([
                JobProcessed::class,
                JobExceptionOccurred::class,
                WorkerStopping::class,
                RequestTerminated::class,
                TaskTerminated::class,
                TickTerminated::class,
            ], $flush);
        });
    }

    /**
     * The directive is always available so a view that uses it does not
     * render a raw @observabilityClient when the sensor is off; the route only
     * exists while it is on, which is why enabling it needs a route:clear
     * on an app that caches routes.
     */
    private function registerClientSensor(): void
    {
        Blade::directive('observabilityClient', function (string $expression) {
            $expression = trim($expression);

            return "<?php echo \DevtimeLtd\LaravelObservabilityLog\ClientScript::render(".($expression === '' ? '[]' : $expression).'); ?>';
        });

        if (ClientSensor::enabled()) {
            $this->loadRoutesFrom(__DIR__.'/../routes/client.php');
        }
    }

    private function registerExceptionSensor(): void
    {
        $wire = function ($handler): void {
            if (method_exists($handler, 'reportable')) {
                $handler->reportable(function (Throwable $e) {
                    ExceptionSensor::report($e);
                });
            }
        };

        if ($this->app->resolved(ExceptionHandler::class)) {
            $wire($this->app->make(ExceptionHandler::class));
        }

        // resolving() callbacks fire before every afterResolving() one.
        config('observability-log.exceptions.report_first')
            ? $this->app->resolving(ExceptionHandler::class, $wire)
            : $this->app->afterResolving(ExceptionHandler::class, $wire);
    }

    private function registerSharedQueryListener(): void
    {
        if ($this->app->bound(self::QUERY_LISTENER_BINDING)) {
            return;
        }

        DB::listen(function (QueryExecuted $query) {
            RequestSensor::recordQuery($query);
            JobSensor::recordQuery($query);
            CommandSensor::recordQuery($query);
            ScheduledTaskSensor::recordQuery($query);
        });

        $this->app->instance(self::QUERY_LISTENER_BINDING, true);
    }
}
