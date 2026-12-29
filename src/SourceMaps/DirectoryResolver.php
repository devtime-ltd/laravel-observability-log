<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use DevtimeLtd\LaravelObservabilityLog\Contracts\SourceMapResolver;

class DirectoryResolver implements SourceMapResolver
{
    private const MAX_PATH = 1024;

    private const MAX_SEGMENTS = 16;

    public function __construct(private readonly string $directory) {}

    public function resolve(string $script, ?string $release): ?string
    {
        $root = realpath($this->directory);

        if ($root === false || ! is_dir($root)) {
            return null;
        }

        $path = preg_replace(['/[?#].*\z/s', '/\A(?:blob:)?[a-z][a-z0-9+.-]*:\/\/[^\/]*/i'], '', $script);
        $path = rawurldecode((string) $path);

        if ($path === '' || strlen($path) > self::MAX_PATH || str_contains($path, "\0")) {
            return null;
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment) => $segment !== ''));

        if (count($segments) > self::MAX_SEGMENTS) {
            return null;
        }

        for (; $segments !== []; array_shift($segments)) {
            $real = realpath($root.'/'.implode('/', $segments).'.map');

            if ($real !== false && self::isInside($real, $root) && is_file($real)) {
                return $real;
            }
        }

        return null;
    }

    public static function isInside(string $real, string $root): bool
    {
        return str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }
}
