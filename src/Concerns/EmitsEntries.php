<?php

namespace DevtimeLtd\LaravelObservabilityLog\Concerns;

use Closure;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\UnguardedHandler;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Testing\ObservabilityLogFake;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

trait EmitsEntries
{
    /**
     * Resolve the PSR-3 level for an entry given its status. Sensors
     * with a binary success/failure shape (jobs, commands, scheduled
     * tasks) use "failed_level" for status === "failed" entries and
     * "level" for everything else.
     */
    protected static function levelForStatus(string $status): string
    {
        if ($status === 'failed') {
            $value = self::sensorConfig('failed_level', 'error');

            return is_string($value) && $value !== '' ? $value : 'error';
        }

        $value = self::sensorConfig('level', 'info');

        return is_string($value) && $value !== '' ? $value : 'info';
    }

    /**
     * Read a sensor-section config key, falling back to the same key at
     * the package's top level. Sensor-level wins when present even if
     * set to null or false (so an explicit override beats a top-level
     * default). The using class must declare a `CONFIG_PATH` constant
     * pointing at its config section, e.g. `'observability-log.requests'`.
     */
    protected static function sensorConfig(string $key, mixed $default = null): mixed
    {
        $sensorConfig = config(static::CONFIG_PATH);

        if (is_array($sensorConfig) && array_key_exists($key, $sensorConfig)) {
            return $sensorConfig[$key];
        }

        return config('observability-log.'.$key, $default);
    }

    /**
     * Resolve the client IP via the configured `resolve_ip` callable
     * (falling back to `$request->ip()` when it returns null, an empty
     * string, a non-string, or throws), then apply `obfuscate_ip` to
     * the resolved value if configured. `obfuscate_ip` is fail-closed:
     * a null/non-string return or a throw collapses the logged IP to
     * null rather than the unmasked value, on the principle that a
     * misconfigured obfuscator should not silently leak the IP it was
     * meant to hide. Both keys are read via sensorConfig, so a sensor-
     * level value overrides the top-level default. Returns null when
     * there is no bound request.
     */
    protected static function clientIp(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $ip = $request->ip();

        $resolver = self::sensorConfig('resolve_ip');
        if (is_callable($resolver)) {
            $resolved = self::invokeConfigCallable($resolver, 'resolve_ip', [$request]);
            if (is_string($resolved) && $resolved !== '') {
                $ip = $resolved;
            }
        }

        $obfuscate = self::sensorConfig('obfuscate_ip');
        if (is_callable($obfuscate)) {
            $masked = self::invokeConfigCallable($obfuscate, 'obfuscate_ip', [$ip, $request]);
            $ip = is_string($masked) ? $masked : null;
        }

        return is_string($ip) ? $ip : null;
    }

    /** An `extend` callback may read the id and a `message` closure may pick another list, so either forces the lookup. */
    protected static function userId(
        Request $request,
        string $kind,
        Closure|string|null $messageOverride,
        ?Closure $extendCallback
    ): mixed {
        try {
            $message = $messageOverride ?? self::sensorConfig('message', $kind);

            if ($extendCallback === null && is_string($message) && ! FieldList::couldKeep($message, 'user_id', $kind)) {
                return null;
            }

            return $request->user()?->getAuthIdentifier();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Invoke a callable read from config. The package always passes
     * the documented argument list; user-defined functions, closures,
     * and class methods silently drop any positional args they do not
     * declare, so the documented signature works for every realistic
     * callable form. PHP internal functions with strict signatures
     * (e.g. `strtolower`, `md5`) reject extra args at call time; wrap
     * those in a closure (`fn (?string $ip) => md5($ip)`) rather than
     * passing the bare function string. Logs and returns null on throw.
     *
     * @param  list<mixed>  $args
     */
    protected static function invokeConfigCallable(callable $callable, string $configKey, array $args): mixed
    {
        try {
            return $callable(...$args);
        } catch (Throwable $e) {
            try {
                Log::error(sprintf(
                    '[%s] %s callable threw: %s',
                    class_basename(static::class),
                    $configKey,
                    QueryMessage::for($e)
                ));
            } catch (Throwable) {
            }

            return null;
        }
    }

    /**
     * Accepts a comma-separated string or an array of strings. Non-string
     * entries are dropped; null / scalar / object input resolves to [].
     *
     * @return list<string>
     */
    protected static function normaliseChannels(mixed $raw): array
    {
        if (is_string($raw)) {
            $entries = explode(',', $raw);
        } elseif (is_array($raw)) {
            $entries = $raw;
        } else {
            return [];
        }

        return collect($entries)
            ->map(static fn ($value) => is_string($value) ? trim($value) : '')
            ->filter(static fn (string $value) => $value !== '')
            ->values()
            ->all();
    }

    /**
     * No-op on empty channel list. Logger exceptions propagate to the caller.
     *
     * @param  array<string, mixed>  $entry
     */
    protected static function dispatchEntry(
        mixed $channelConfig,
        string $level,
        string $message,
        array $entry,
        string $kind = ''
    ): void {
        $channels = self::normaliseChannels($channelConfig);

        if ($channels === []) {
            return;
        }

        $entry = Pipeline::process($kind, $message, $entry);

        if (app()->bound(ObservabilityLogFake::class)) {
            app(ObservabilityLogFake::class)->record($message, $entry, $kind);

            return;
        }

        $logger = count($channels) === 1
            ? Log::channel($channels[0])
            : Log::stack($channels);

        FieldList::guard($logger);

        FieldList::writing($message, $kind, static fn () => $logger->log($level, $message, $entry));
    }

    protected static function rethrowFieldViolation(Throwable $e): void
    {
        if ($e instanceof UnlistedField || $e instanceof ForbiddenField || $e instanceof UnguardedHandler) {
            throw $e;
        }
    }

    /** Returns null and logs via Log::error when the callback throws. */
    protected static function safeCallback(Closure $callback, string $role, mixed ...$args): mixed
    {
        try {
            return $callback(...$args);
        } catch (Throwable $e) {
            try {
                Log::error(sprintf(
                    '[%s] %s callback threw: %s',
                    class_basename(static::class),
                    $role,
                    QueryMessage::for($e)
                ));
            } catch (Throwable) {
            }

            return null;
        }
    }
}
