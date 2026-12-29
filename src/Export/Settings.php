<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use InvalidArgumentException;

final class Settings
{
    public const COMPRESSIONS = ['gzip', 'none'];

    public const TRANSPORTS = ['http', 'spool'];

    public const TIMEOUT = 10_000;

    public const INLINE_TIMEOUT = 2_000;

    public const SPOOL_MAX_BYTES = 64 * 1024 * 1024;

    public const SPOOL_FILE_MODE = 0600;

    public const MAX_RECORDS = 1_000;

    public const MAX_REQUEST_BYTES = 4 * 1024 * 1024;

    /**
     * @param  array<string, string>  $headers
     * @param  array<array-key, mixed>  $resourceAttributes  names and values as configured
     */
    private function __construct(
        public readonly ?string $endpoint,
        public readonly array $headers,
        public readonly string $compression,
        public readonly int $timeout,
        public readonly int $inlineTimeout,
        public readonly string $transport,
        public readonly string $spoolPath,
        public readonly int $spoolMaxBytes,
        public readonly int $spoolFileMode,
        public readonly int $maxRecords,
        public readonly int $maxRequestBytes,
        public readonly array $resourceAttributes,
    ) {}

    /**
     * @param  array<string, mixed>  $channel  the channel's own configuration, which wins key by key
     */
    public static function resolve(array $channel = []): self
    {
        $package = self::section('observability-log.export');

        $own = static fn (string $key): array => [$channel[$key] ?? null, $package[$key] ?? null];

        $channelEndpoint = self::text([$channel['endpoint'] ?? null]);

        if ($channelEndpoint === null && self::isSet($channel['headers'] ?? null)) {
            $name = self::channelName($channel);

            throw new InvalidArgumentException(sprintf(
                '%s has headers of its own, but its endpoint is not set.',
                $name === null ? 'A log channel with the "'.ExportHandler::DRIVER.'" driver' : "The log channel [{$name}]",
            ));
        }

        return new self(
            endpoint: $channelEndpoint ?? self::text([$package['endpoint'] ?? null]),
            headers: self::headers([$channel['headers'] ?? null, $channelEndpoint === null ? $package['headers'] ?? null : null]),
            compression: self::compression($own('compression')),
            timeout: self::positive($own('timeout'), self::TIMEOUT),
            inlineTimeout: self::positive($own('inline_timeout'), self::INLINE_TIMEOUT),
            transport: self::transport($own('transport')),
            spoolPath: self::text($own('spool_path')) ?? storage_path('logs/observability-spool'),
            spoolMaxBytes: self::positive($own('spool_max_bytes'), self::SPOOL_MAX_BYTES),
            spoolFileMode: self::fileMode($channel['spool_file_mode'] ?? $package['spool_file_mode'] ?? self::SPOOL_FILE_MODE),
            maxRecords: self::positive($own('max_records'), self::MAX_RECORDS),
            maxRequestBytes: self::positive($own('max_request_bytes'), self::MAX_REQUEST_BYTES),
            resourceAttributes: self::firstArray($own('resource_attributes')),
        );
    }

    /**
     * @param  array<string, mixed>  $channel  the channel's own configuration
     */
    public static function channelName(array $channel): ?string
    {
        $channels = config('logging.channels');
        $name = array_search($channel, is_array($channels) ? $channels : [], true);

        return $name === false ? null : (string) $name;
    }

    /**
     * Percent-decoded key=value,key=value pairs. A malformed pair is skipped.
     *
     * @return array<string, string>
     */
    private static function pairs(string $list): array
    {
        $pairs = [];

        foreach (explode(',', $list) as $pair) {
            [$key, $value] = explode('=', $pair, 2) + [1 => null];
            $key = rawurldecode(trim($key));

            if ($key !== '' && $value !== null) {
                $pairs[$key] = rawurldecode(trim($value));
            }
        }

        return $pairs;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function section(string $key): array
    {
        $section = config($key);

        return is_array($section) ? $section : [];
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function text(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function positive(array $values, int $default): int
    {
        foreach ($values as $value) {
            $number = is_string($value) ? trim($value) : $value;
            $number = is_int($number) || is_string($number)
                ? filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])
                : false;

            if ($number !== false) {
                return $number === 0 ? $default : $number;
            }
        }

        return $default;
    }

    private static function isSet(mixed $headers): bool
    {
        return is_string($headers) ? trim($headers) !== '' : is_array($headers) && $headers !== [];
    }

    private static function fileMode(mixed $mode): int
    {
        if (! is_int($mode) || $mode < 0 || $mode > 0777 || ($mode & 0600) !== 0600) {
            throw new InvalidArgumentException('The export spool_file_mode must be an octal number that lets the owner read and write, such as 0600 or 0660.');
        }

        return $mode;
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function compression(array $values): string
    {
        foreach ($values as $value) {
            $value = is_string($value) ? strtolower(trim($value)) : null;

            if (in_array($value, self::COMPRESSIONS, true)) {
                return $value;
            }
        }

        return 'gzip';
    }

    /**
     * @param  list<mixed>  $values
     */
    private static function transport(array $values): string
    {
        $transport = strtolower(self::text($values) ?? 'http');

        if (! in_array($transport, self::TRANSPORTS, true)) {
            throw new InvalidArgumentException(sprintf('The export transport must be "http" or "spool", "%s" given.', $transport));
        }

        return $transport;
    }

    /**
     * @param  list<mixed>  $values
     * @return array<string, string>
     */
    private static function headers(array $values): array
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return self::sendable(self::pairs($value));
            }

            if (is_array($value)) {
                return self::sendable($value);
            }
        }

        return [];
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    private static function sendable(array $headers): array
    {
        return array_filter(
            $headers,
            static fn (mixed $value, int|string $name) => is_string($value)
                && preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', (string) $name) === 1
                && preg_match('/[\r\n\0]/', $value) === 0,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param  list<mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function firstArray(array $values): array
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                return $value;
            }
        }

        return [];
    }
}
