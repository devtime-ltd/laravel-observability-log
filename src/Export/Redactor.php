<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use SensitiveParameter;

/** Takes the credentials of one endpoint out of text a server sent back. */
final class Redactor
{
    public const REDACTED = '[redacted]';

    private const MIN_LENGTH = 4;

    private const MARK = "\0";

    /** @var list<string> longest first */
    private readonly array $secrets;

    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(#[SensitiveParameter] string $endpoint, #[SensitiveParameter] array $headers = [])
    {
        $forms = [];

        foreach ([...self::inEndpoint($endpoint), ...self::inHeaders($headers)] as $secret) {
            if (strlen($secret) >= self::MIN_LENGTH) {
                array_push($forms, ...self::forms($secret));
            }
        }

        $forms = array_values(array_unique($forms));
        usort($forms, static fn (string $a, string $b) => strlen($b) <=> strlen($a));

        $this->secrets = $forms;
    }

    public function redact(string $text): string
    {
        $text = str_ireplace($this->secrets, self::MARK, str_replace(self::MARK, ' ', $text));

        return str_replace(self::MARK, self::REDACTED, $text);
    }

    /**
     * @return list<string>
     */
    private static function inEndpoint(string $endpoint): array
    {
        preg_match('/\A[^:\/?#]*:\/\/(?:([^\/?#]*)@)?[^?#]*(?:\?([^#]*))?/', $endpoint, $match);
        [$login, $query] = [$match[1] ?? '', $match[2] ?? ''];
        $secrets = [$login, rawurldecode($login), base64_encode(rawurldecode($login))];

        foreach (explode(':', $login, 2) as $part) {
            array_push($secrets, $part, rawurldecode($part));
        }

        foreach (explode('&', $query) as $parameter) {
            $value = explode('=', $parameter, 2)[1] ?? $parameter;
            array_push($secrets, $value, rawurldecode($value), urldecode($value));
        }

        return $secrets;
    }

    /**
     * @param  array<string, string>  $headers
     * @return list<string>
     */
    private static function inHeaders(array $headers): array
    {
        $secrets = [];

        foreach ($headers as $value) {
            array_push($secrets, trim($value), ...explode(' ', $value), ...preg_split('/[\s,;:="\']+/', $value));

            if (preg_match('/\Abasic +(\S+)/i', trim($value), $match) === 1) {
                $login = (string) base64_decode($match[1]);
                array_push($secrets, $login, ...explode(':', $login, 2));
            }
        }

        return $secrets;
    }

    /**
     * @return list<string>
     */
    private static function forms(string $secret): array
    {
        $json = array_map(static fn (int $flags) => substr((string) json_encode($secret, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1), [
            0,
            JSON_UNESCAPED_SLASHES,
            JSON_UNESCAPED_UNICODE,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        ]);

        return [$secret, ...$json, rawurlencode($secret), urlencode($secret)];
    }
}
