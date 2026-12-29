<?php

namespace DevtimeLtd\LaravelObservabilityLog;

use Closure;
use DevtimeLtd\LaravelObservabilityLog\Concerns\EmitsEntries;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Fingerprint;
use DevtimeLtd\LaravelObservabilityLog\Support\ParameterNames;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceArguments;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExceptionSensor
{
    use EmitsEntries;

    public const REPORTING_BINDING = 'devtime-ltd.observability-log.exception-reporting';

    protected const CONFIG_PATH = 'observability-log.exceptions';

    /** @var (Closure(Throwable): array<string, mixed>)|null */
    private static ?Closure $usingCallback = null;

    /** @var (Closure(Throwable, array<string, mixed>): array<string, mixed>)|null */
    private static ?Closure $extendCallback = null;

    /** @var (Closure(Throwable): string)|string|null */
    private static Closure|string|null $messageOverride = null;

    /**
     * Replace the default entry. Throw or non-array return falls back to default.
     *
     * @param  (Closure(Throwable): array<string, mixed>)|null  $callback
     */
    public static function using(?Closure $callback): void
    {
        self::$usingCallback = $callback;
    }

    /**
     * Add or override fields on the entry. Throw or non-array return keeps the previous entry.
     *
     * @param  (Closure(Throwable, array<string, mixed>): array<string, mixed>)|null  $callback
     */
    public static function extend(?Closure $callback): void
    {
        self::$extendCallback = $callback;
    }

    /**
     * Override the log message. Pass null to revert to the config default.
     *
     * @param  (Closure(Throwable): string)|string|null  $message
     */
    public static function message(Closure|string|null $message): void
    {
        self::$messageOverride = $message;
    }

    public static function report(Throwable $e): void
    {
        if (self::normaliseChannels(self::sensorConfig('channel')) === []) {
            return;
        }

        $app = app();

        if ($app->bound(self::REPORTING_BINDING)) {
            return;
        }

        $ignored = collect(self::sensorConfig('ignore', []))
            ->contains(static fn ($class) => is_string($class) && is_a($e, $class));

        if ($ignored) {
            return;
        }

        $app->instance(self::REPORTING_BINDING, true);

        try {
            self::write($e);
        } catch (Throwable $logError) {
            self::rethrowFieldViolation($logError);

            try {
                Log::error('[ExceptionSensor] '.QueryMessage::for($logError));
            } catch (Throwable) {
            }
        } finally {
            $app->forgetInstance(self::REPORTING_BINDING);
        }
    }

    private static function write(Throwable $e): void
    {
        $level = self::levelForStatus('failed');

        if (self::$usingCallback) {
            $result = self::safeCallback(self::$usingCallback, 'using', $e);
            $entry = is_array($result) ? $result : self::buildEntry($e);
        } else {
            $entry = self::buildEntry($e);
        }

        if (self::$extendCallback) {
            $result = self::safeCallback(self::$extendCallback, 'extend', $e, $entry);
            if (is_array($result)) {
                $entry = $result;
            }
        }

        $message = self::sensorConfig('message', 'error.exception');

        if (self::$messageOverride instanceof Closure) {
            $result = self::safeCallback(self::$messageOverride, 'message', $e);
            if (is_string($result)) {
                $message = $result;
            }
        } elseif (self::$messageOverride !== null) {
            $message = self::$messageOverride;
        }

        self::dispatchEntry(
            self::sensorConfig('channel'),
            $level,
            $message,
            $entry,
            'error.exception'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildEntry(Throwable $e): array
    {
        $entry = [
            'class' => get_class($e),
            'message' => QueryMessage::for($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'code' => $e->getCode(),
        ];

        if (self::sensorConfig('fingerprint', false)) {
            $entry['fingerprint'] = Fingerprint::for($e);
        }

        $context = self::extractExceptionContext($e);
        if ($context !== null) {
            $entry['exception_context'] = $context;
        }

        if (self::sensorConfig('trace', true)) {
            if (self::sensorConfig('trace_args', false)) {
                $entry['trace'] = self::structuredTrace($e);
            } else {
                $entry['trace'] = self::truncateTrace(self::traceWithoutArguments($e));
            }
        }

        $previous = self::buildPrevious($e);
        if ($previous) {
            $entry['previous'] = $previous;
        }

        $app = app();
        $inHttp = $app->resolved(HttpKernelContract::class);
        $request = $inHttp ? self::resolveRequest($app) : null;

        if ($request) {
            $entry['method'] = $request->method();
            $entry['url'] = $request->fullUrl();
            $entry['route'] = $request->route()?->getName();
            $entry['user_id'] = self::userId($request, 'error.exception', self::$messageOverride, self::$extendCallback);
            $entry['ip'] = self::clientIp($request);

            if (self::sensorConfig('capture_headers')) {
                $headers = RequestContext::headers($request);
                if ($headers !== null) {
                    $entry['headers'] = $headers;
                }
            }
        } elseif ($app->runningInConsole()) {
            $command = self::resolveCommand();
            if ($command !== null) {
                $entry['command'] = $command;
            }
        }

        $traceId = RequestContext::traceId($request);
        if ($traceId !== null) {
            $entry['trace_id'] = $traceId;
        }

        return $entry;
    }

    private static function traceWithoutArguments(Throwable $e): string
    {
        $lines = [];

        foreach ($e->getTrace() as $index => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $index,
                isset($frame['file']) ? $frame['file'].'('.($frame['line'] ?? 0).')' : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'] ?? '',
            );
        }

        $lines[] = '#'.count($lines).' {main}';

        return implode("\n", $lines);
    }

    private static function truncateTrace(string $trace): string
    {
        $max = self::sensorConfig('trace_string_max_bytes', 16384);

        if (! is_numeric($max)) {
            return $trace;
        }

        $max = (int) $max;

        if ($max <= 0 || strlen($trace) <= $max) {
            return $trace;
        }

        $cut = function_exists('mb_strcut')
            ? mb_strcut($trace, 0, $max, 'UTF-8')
            : substr($trace, 0, $max);

        $lastNewline = strrpos($cut, "\n");

        if ($lastNewline !== false && $lastNewline > 0) {
            $cut = substr($cut, 0, $lastNewline);
        }

        return $cut.sprintf("\n... [truncated at %d bytes]", $max);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function structuredTrace(Throwable $e): array
    {
        $max = self::positiveLimit('trace_args_max_frames', 50);
        $refused = self::refusesArguments();

        $frames = ! $refused && self::sensorConfig('trace_arg_names', false)
            ? ParameterNames::apply($e, $max)
            : array_slice($e->getTrace(), 0, $max);

        $frames = $refused
            ? TraceArguments::remove($frames)
            : TraceArguments::reduce($frames, self::positiveLimit('trace_arg_max_bytes', 200));

        if ($max !== null && count($e->getTrace()) > $max) {
            $frames[] = ['truncated' => sprintf('after %d frames', $max)];
        }

        return $frames;
    }

    private static function refusesArguments(): bool
    {
        return FieldList::enforcing() && config('observability-log.fields.preset') === 'strict';
    }

    private static function positiveLimit(string $key, int $default): ?int
    {
        $limit = self::sensorConfig($key, $default);

        return is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null;
    }

    /**
     * previous_max_depth: null unbounded, 0 or negative omits, positive caps.
     *
     * @return list<array{class: string, message: string, context?: array<string, mixed>}>
     */
    private static function buildPrevious(Throwable $e): array
    {
        $max = self::sensorConfig('previous_max_depth', 3);

        $max = is_numeric($max) ? (int) $max : null;

        if ($max !== null && $max <= 0) {
            return [];
        }

        $hasLimit = $max !== null && $max > 0;

        $out = [];
        $previous = $e->getPrevious();
        $depth = 0;

        while ($previous !== null) {
            if ($hasLimit && $depth >= $max) {
                break;
            }

            $frame = [
                'class' => get_class($previous),
                'message' => QueryMessage::for($previous),
            ];

            $context = self::extractExceptionContext($previous);
            if ($context !== null) {
                $frame['context'] = $context;
            }

            $out[] = $frame;
            $previous = $previous->getPrevious();
            $depth++;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function extractExceptionContext(Throwable $e): ?array
    {
        if (! method_exists($e, 'context')) {
            return null;
        }

        try {
            $context = $e->context();
        } catch (Throwable) {
            return null;
        }

        if (! is_array($context) || $context === []) {
            return null;
        }

        return $context;
    }

    private static function resolveRequest(Application $app): ?Request
    {
        try {
            if (! $app->bound('request')) {
                return null;
            }

            $request = $app['request'];

            return $request instanceof Request ? $request : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function resolveCommand(): ?string
    {
        if (! isset($_SERVER['argv'][1])) {
            return null;
        }

        $candidate = $_SERVER['argv'][1];

        if (! is_string($candidate) || $candidate === '' || str_starts_with($candidate, '-')) {
            return null;
        }

        return $candidate;
    }
}
