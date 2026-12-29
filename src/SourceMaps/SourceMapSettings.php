<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use DevtimeLtd\LaravelObservabilityLog\Contracts\SourceMapResolver;

class SourceMapSettings
{
    public const MAX_BYTES = 16 * 1024 * 1024;

    public const MAX_FRAMES = 20;

    public const BUILDS_PER_REQUEST = 2;

    public static function enabled(): bool
    {
        return self::value() !== null;
    }

    public static function resolver(): ?SourceMapResolver
    {
        $class = self::resolverClass();

        if ($class !== null) {
            $resolver = app($class);

            return $resolver instanceof SourceMapResolver ? $resolver : null;
        }

        $directory = self::directory();

        return $directory === null ? null : new DirectoryResolver($directory);
    }

    public static function resolverClass(): ?string
    {
        $value = self::value();

        return $value !== null && preg_match('/\A\\\\?[A-Za-z_]\w*(?:\\\\\w+)*\z/', $value) === 1 && class_exists($value) ? $value : null;
    }

    public static function directory(): ?string
    {
        $value = self::value();

        return $value === null || self::resolverClass() !== null ? null : self::absolute($value);
    }

    public static function absolute(string $path): string
    {
        return preg_match('/\A(?:[\/\\\\]|[A-Za-z]:[\/\\\\])/', $path) === 1 ? $path : base_path($path);
    }

    public static function maxBytes(): int
    {
        return self::positive('source_map_max_bytes', self::MAX_BYTES);
    }

    public static function maxFrames(): int
    {
        return self::positive('source_map_max_frames', self::MAX_FRAMES);
    }

    public static function buildsPerRequest(): int
    {
        $value = config('observability-log.client.source_map_builds_per_request', self::BUILDS_PER_REQUEST);

        return is_int($value) && $value >= 0 ? $value : self::BUILDS_PER_REQUEST;
    }

    /** @return list<string> */
    public static function roots(): array
    {
        $roots = config('observability-log.client.source_map_roots', []);

        return is_array($roots) ? array_values(array_filter($roots, static fn (mixed $root) => is_string($root) && trim($root) !== '')) : [];
    }

    private static function value(): ?string
    {
        $value = config('observability-log.client.source_maps');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function positive(string $key, int $default): int
    {
        $value = config('observability-log.client.'.$key, $default);

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
