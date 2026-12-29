<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use Throwable;

class LookupStore
{
    private const EXTENSION = '.lookup';

    private const MEMORY_MARGIN = 16 * 1024 * 1024;

    private const STRING_BYTES = 96;

    private const KEEP_SECONDS = 30 * 24 * 60 * 60;

    private const TOUCH_SECONDS = 24 * 60 * 60;

    public static function directory(): string
    {
        return storage_path('framework/cache/observability-log/source-maps');
    }

    /**
     * The lookup of a map, built if there is none yet. With a budget it is built only while that lasts, and not when another process is building it.
     */
    public static function for(string $map, int $maxBytes, ?BuildBudget $budget = null): ?Lookup
    {
        $path = self::lookupPath($map, $maxBytes);

        if ($path === null) {
            return null;
        }

        return self::open($path) ?? ($budget?->isSpent() ? null : self::buildOnce($map, $path, $maxBytes, $budget));
    }

    /** Whether a map has its lookup, which then counts as used today. */
    public static function isBuilt(string $map, int $maxBytes): bool
    {
        $path = self::lookupPath($map, $maxBytes);

        return $path !== null && self::open($path, isUsed: true) !== null;
    }

    /** Null when there is no such map, or it is too large to read. */
    public static function lookupPath(string $map, int $maxBytes): ?string
    {
        clearstatcache(true, $map);

        $stat = is_file($map) && is_readable($map) ? @stat($map) : false;

        if ($stat === false || $stat['size'] > $maxBytes) {
            return null;
        }

        $key = [Lookup::MAGIC, $map, $stat['size'], $stat['mtime'], $stat['ino'], ...SourceMapSettings::roots()];

        return self::directory().'/'.hash('sha256', implode("\0", $key)).self::EXTENSION;
    }

    /** A lookup in use is touched once a day, or at once when told, so that prune() leaves it. */
    private static function open(string $path, bool $isUsed = false): ?Lookup
    {
        $lookup = Lookup::open($path);

        $touched = $lookup === null ? false : @filemtime($path);

        // touch() would make an empty file of a lookup removed since it was opened.
        if ($touched !== false && ($isUsed || $touched < time() - self::TOUCH_SECONDS)) {
            @touch($path);
        }

        return $lookup;
    }

    private static function buildOnce(string $map, string $path, int $maxBytes, ?BuildBudget $budget): ?Lookup
    {
        if (! self::hasMemoryFor((int) filesize($map))) {
            return null;
        }

        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            return null;
        }

        $lock = @fopen($path.'.lock', 'c');

        if ($lock === false) {
            return null;
        }

        try {
            if (! flock($lock, $budget === null ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                return null;
            }

            clearstatcache(true, $path);

            if (($lookup = self::open($path)) !== null) {
                return $lookup;
            }

            if (! self::hasMemoryFor((int) filesize($map), strings: self::strings($map))) {
                return null;
            }

            $budget?->spend();
            $built = self::build($map, $path, $maxBytes);
            @unlink($path.'.lock');

            return $built ? self::open($path) : null;
        } finally {
            fclose($lock);
        }
    }

    private static function build(string $map, string $path, int $maxBytes): bool
    {
        $temporary = $path.'.'.bin2hex(random_bytes(8)).'.tmp';
        $out = @fopen($temporary, 'x+b');

        if ($out === false) {
            return false;
        }

        try {
            $size = @filesize($map);

            if ($size === false || $size > $maxBytes) {
                return false;
            }

            $json = @file_get_contents($map, false, null, 0, $size + 1);

            if (! is_string($json) || strlen($json) > $size) {
                return false;
            }

            (new LookupBuilder($out, SourceMapSettings::roots()))->build($json);
            fclose($out);

            return @rename($temporary, $path);
        } catch (Throwable) {
            return false;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }

            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** Running out of memory cannot be caught, so a map that might do it is left alone. */
    public static function hasMemoryFor(int $bytes, ?string $limit = null, int $strings = 0): bool
    {
        $limit = ini_parse_quantity($limit ?? (string) ini_get('memory_limit'));

        return $limit <= 0 || $limit - memory_get_usage() > $bytes * 4 + $strings * self::STRING_BYTES + self::MEMORY_MARGIN;
    }

    /** At most how many strings a map holds. A short one takes many times its length once decoded, and a map can be mostly names. */
    private static function strings(string $map): int
    {
        $file = @fopen($map, 'rb');
        $quotes = 0;

        while ($file !== false && ! feof($file)) {
            $quotes += substr_count((string) fread($file, 1 << 16), '"');
        }

        if ($file !== false) {
            fclose($file);
        }

        return intdiv($quotes, 2);
    }

    /** Removes what nothing has used for 30 days. */
    public static function prune(): int
    {
        $removed = 0;

        // touch() leaves the old time in PHP 8.2's stat cache.
        clearstatcache();

        foreach (glob(self::directory().'/*') ?: [] as $path) {
            if (is_file($path) && filemtime($path) < time() - self::KEEP_SECONDS && @unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }
}
