<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use Throwable;

final class Warnings
{
    /** @var array<string, true> */
    private static array $given = [];

    /** Writes to PHP's error_log, once per cause per process. */
    public static function once(string $cause, string $message): void
    {
        if (isset(self::$given[$cause])) {
            return;
        }

        self::$given[$cause] = true;

        self::write($message.' Reported once per process.');
    }

    public static function write(string $message): void
    {
        try {
            error_log('[observability-log] '.$message);
        } catch (Throwable) {
        }
    }

    public static function flush(): void
    {
        self::$given = [];
    }
}
