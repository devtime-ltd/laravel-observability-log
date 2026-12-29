<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use Composer\InstalledVersions;
use CurlHandle;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

class Client
{
    public const MAX_WAIT = 300;

    public const MAX_REPLY_BYTES = 4 * 1024 * 1024;

    private const PACKAGE = 'devtime-ltd/laravel-observability-log';

    private const DEFAULT_TIMEOUT = 10000;

    private const CONNECT_TIMEOUT = 2000;

    private const MAX_MESSAGE_LENGTH = 500;

    /** @var list<int> */
    private const RETRY = [408, 429, 430, 500, 502, 503, 504];

    /** @var list<int> */
    private const HOLD = [401, 403];

    /** @var list<string> */
    private const OWN_HEADERS = ['content-type', 'content-encoding', 'content-length', 'transfer-encoding', 'expect', 'user-agent'];

    /** @var list<string> */
    private const DATE_FORMATS = ['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'];

    private ?CurlHandle $handle = null;

    /** @var list<CurlHandle> kept, because freeing one would end the TLS session of the process that opened it */
    private static array $inherited = [];

    /** @var array<string, string> */
    private readonly array $headers;

    private readonly Redactor $redactor;

    /**
     * @param  array<string, string>  $headers
     * @param  string  $compression  gzip or none
     * @param  int  $timeout  milliseconds
     */
    public function __construct(
        private readonly string $endpoint,
        #[SensitiveParameter] array $headers = [],
        private readonly string $compression = 'gzip',
        private readonly int $timeout = self::DEFAULT_TIMEOUT,
    ) {
        if (! extension_loaded('curl')) {
            throw new RuntimeException('Exporting lines needs the curl extension.');
        }

        if (! self::accepts($endpoint)) {
            throw new InvalidArgumentException('An export endpoint must begin with https:// or http://.');
        }

        $this->headers = self::usableHeaders($headers);
        $this->redactor = new Redactor($endpoint, $this->headers);
    }

    public static function accepts(string $endpoint): bool
    {
        return preg_match('/\Ahttps?:\/\/[^\/?#\s]/i', $endpoint) === 1;
    }

    /** Leaves the open connection to the process that opened it. The next send opens another. */
    public function leaveConnection(): void
    {
        if ($this->handle !== null) {
            self::$inherited[] = $this->handle;
            $this->handle = null;
        }
    }

    public function send(string $body): Reply
    {
        $headers = [
            'Content-Type: application/json',
            'User-Agent: '.self::userAgent(),
            'Expect:',
        ];

        foreach ($this->headers as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }

        if ($this->compression === 'gzip' && function_exists('gzencode')) {
            $body = gzencode($body);
            $headers[] = 'Content-Encoding: gzip';
        }

        $reply = '';
        $retryAfter = null;
        $timeout = $this->timeout > 0 ? $this->timeout : self::DEFAULT_TIMEOUT;
        $handle = $this->handle ??= curl_init();

        curl_setopt_array($handle, [
            CURLOPT_URL => $this->endpoint,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_CONNECTTIMEOUT_MS => min(self::CONNECT_TIMEOUT, $timeout),
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = null;
                } elseif (stripos($line, 'retry-after:') === 0) {
                    $retryAfter = trim(substr($line, strlen('retry-after:')));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$reply): int {
                $room = self::MAX_REPLY_BYTES - strlen($reply);
                $reply .= substr($chunk, 0, $room);

                return min(strlen($chunk), $room);
            },
        ]);

        curl_exec($handle);

        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($status < 200) {
            return new Reply(Reply::RETRY, message: $this->clean(curl_error($handle)));
        }

        return $this->interpret($status, $reply, $retryAfter);
    }

    private function interpret(int $status, string $body, ?string $retryAfter): Reply
    {
        $decoded = json_decode($body, true, flags: JSON_BIGINT_AS_STRING);

        if ($status < 300) {
            $partial = is_array($decoded) ? ($decoded['partialSuccess'] ?? null) : null;
            $partial = is_array($partial) ? $partial : [];

            return new Reply(
                Reply::ACCEPTED,
                $status,
                rejected: self::count($partial['rejectedLogRecords'] ?? 0),
                message: $this->clean($partial['errorMessage'] ?? null),
                isJsonObject: trim($body) === '' || (is_array($decoded) && str_starts_with(ltrim($body), '{')),
            );
        }

        $message = $this->clean(is_array($decoded) ? ($decoded['message'] ?? $body) : $body);

        return match (true) {
            in_array($status, self::RETRY, true) => new Reply(Reply::RETRY, $status, self::seconds($retryAfter), message: $message),
            in_array($status, self::HOLD, true) => new Reply(Reply::HOLD, $status, self::MAX_WAIT, message: $message),
            default => new Reply(Reply::FINAL, $status, message: $message),
        };
    }

    private static function count(mixed $value): int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? max(0, (int) $value) : 0;
    }

    private static function seconds(?string $retryAfter): ?int
    {
        if ($retryAfter === null || $retryAfter === '') {
            return null;
        }

        if (ctype_digit($retryAfter)) {
            return min(self::MAX_WAIT, (int) $retryAfter);
        }

        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, preg_replace('/ +/', ' ', $retryAfter), new DateTimeZone('UTC'));

            if ($date !== false) {
                return max(0, min(self::MAX_WAIT, $date->getTimestamp() - time()));
            }
        }

        return null;
    }

    private function clean(mixed $message): ?string
    {
        if (! is_string($message)) {
            return null;
        }

        $message = $this->redactor->redact($message);
        $message = trim(preg_replace('/[\x00-\x20\x7F]+/', ' ', $message));

        return $message === '' ? null : mb_substr(mb_scrub($message, 'UTF-8'), 0, self::MAX_MESSAGE_LENGTH, 'UTF-8');
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function usableHeaders(#[SensitiveParameter] array $headers): array
    {
        $usable = [];

        foreach ($headers as $name => $value) {
            $name = trim((string) $name);
            $value = trim((string) $value);

            if (preg_match('/\A[!#$%&\'*+.^_\x60|~0-9A-Za-z-]+\z/', $name) !== 1) {
                throw new InvalidArgumentException('An export header has an invalid name.');
            }

            if (preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException("The export header [{$name}] has a line break or null byte in its value.");
            }

            if (! in_array(strtolower($name), self::OWN_HEADERS, true)) {
                $usable[$name] = $value;
            }
        }

        return $usable;
    }

    private static function userAgent(): string
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE) ? InstalledVersions::getPrettyVersion(self::PACKAGE) : null;

        return 'devtime-ltd-laravel-observability-log/'.preg_replace('/[^\w.+-]/', '-', $version ?? 'unknown');
    }
}
