<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use ErrorException;
use Throwable;

class Fingerprint
{
    /** @var list<string> */
    private const ENTRY_POINTS = ['public/index.php', 'artisan'];

    /** @var list<string> */
    private const NOT_APPLICATION = ['vendor/', 'storage/framework/views/'];

    public static function for(Throwable $e): string
    {
        [$file, $function] = self::site($e);

        return substr(hash('sha256', implode('|', [self::withoutPath(get_class($e)), $file, $function])), 0, 16);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function site(Throwable $e): array
    {
        $sites = self::sites($e);

        foreach ($sites as [$file, $function]) {
            $relative = self::relative($file);

            if ($relative !== null && self::isApplication($relative)) {
                return [$relative, $function];
            }
        }

        [$file, $function] = $sites[0];

        return [self::relative($file) ?? $file, $function];
    }

    /**
     * @return non-empty-list<array{0: string, 1: string}>
     */
    private static function sites(Throwable $e): array
    {
        $trace = $e->getTrace();
        $sites = [[self::file($e->getFile()), self::functionName($trace[self::throwingFrame($e, $trace)] ?? [])]];

        foreach ($trace as $index => $frame) {
            if (isset($frame['file'])) {
                $sites[] = [self::file($frame['file']), self::functionName($trace[$index + 1] ?? [])];
            }
        }

        return $sites;
    }

    /**
     * @param  list<array<string, mixed>>  $trace
     */
    private static function throwingFrame(Throwable $e, array $trace): int
    {
        // A PHP warning is thrown by the error handler, so the handler's frames come before the code that raised it.
        if ($e instanceof ErrorException) {
            foreach ($trace as $index => $frame) {
                if (($frame['file'] ?? null) === $e->getFile() && ($frame['line'] ?? null) === $e->getLine()) {
                    return $index + 1;
                }
            }
        }

        return 0;
    }

    /**
     * @param  array<string, mixed>  $frame
     */
    private static function functionName(array $frame): string
    {
        $function = $frame['function'] ?? '';

        // From PHP 8.4 a closure's name holds the function it was declared in, and the line, which is left out.
        if (str_contains($function, '{closure')) {
            $function = preg_match('~\{closure:([^{}/\0]+\(\)):\d+\}~', $function, $match) === 1
                ? '{closure:'.$match[1].'}'
                : '{closure}';
        }

        return isset($frame['class']) ? self::withoutPath($frame['class']).'::'.$function : $function;
    }

    private static function withoutPath(string $class): string
    {
        return explode("\0", $class, 2)[0];
    }

    private static function file(string $file): string
    {
        return (string) preg_replace('/\(\d+\) : .*\z/s', '', str_replace('\\', '/', $file));
    }

    private static function relative(string $file): ?string
    {
        $base = base_path();

        foreach ([$base, realpath($base)] as $path) {
            $path = rtrim(str_replace('\\', '/', (string) $path), '/');

            if ($path !== '' && str_starts_with($file, $path.'/')) {
                return substr($file, strlen($path) + 1);
            }
        }

        return null;
    }

    private static function isApplication(string $relative): bool
    {
        if (in_array($relative, self::ENTRY_POINTS, true)) {
            return false;
        }

        foreach (self::NOT_APPLICATION as $prefix) {
            if (str_starts_with($relative, $prefix)) {
                return false;
            }
        }

        return true;
    }
}
