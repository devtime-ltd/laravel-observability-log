<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Monolog\Handler\TestHandler;

function throwWithSecret(string $secret): never
{
    throw new RuntimeException('boom');
}

function reportedTrace(): string
{
    config([
        'observability-log.exceptions.channel' => 'trace-args',
        'logging.channels.trace-args' => ['driver' => 'monolog', 'handler' => TestHandler::class],
    ]);

    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);

    try {
        throwWithSecret('person@example.com');
    } catch (RuntimeException $e) {
        app(ExceptionHandler::class)->report($e);
    }

    $records = app('log')->channel('trace-args')->getLogger()->getHandlers()[0]->getRecords();

    return end($records)->context['trace'];
}

describe('the string form of the trace', function () {
    it('carries no argument values when php keeps them', function () {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $trace = reportedTrace();
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        expect($trace)->not->toContain('person@')
            ->and($trace)->toContain('throwWithSecret()')
            ->and($trace)->toEndWith('{main}');
    });

    it('matches php\'s own string when php strips arguments itself, bar the path php keeps on an include', function () {
        $previous = ini_set('zend.exception_ignore_args', '1');

        try {
            try {
                throwWithSecret('person@example.com');
            } catch (RuntimeException $e) {
                $own = (fn () => self::traceWithoutArguments($e))->bindTo(null, ExceptionSensor::class)();
                $php = $e->getTraceAsString();
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }

        expect($own)->toBe(preg_replace('/\b((?:include|require)(?:_once)?)\(\'[^\']*\'\)/', '$1()', $php));
    });
});
