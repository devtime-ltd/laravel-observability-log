<?php

namespace DevtimeLtd\LaravelObservabilityLog\Http;

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The package's only public write endpoint. Everything it accepts is
 * attacker-controlled, so the body is capped before it is decoded, the
 * batch is capped before it is walked, and every field is validated by
 * ClientSensor rather than passed through. Every path through the
 * controller answers 204, so it cannot be used to probe what an app
 * collects; the configured middleware still answers for itself (a
 * throttled request gets the usual 429).
 */
class ClientIngestController
{
    public function __invoke(Request $request): Response
    {
        $accepted = new Response('', 204);

        if (! ClientSensor::enabled()) {
            return $accepted;
        }

        $origin = self::crossOrigin($request, $accepted);

        if ($origin === false) {
            return $accepted;
        }

        if ($origin !== null) {
            $accepted->headers->set('Access-Control-Allow-Origin', $origin);
        }

        $max = self::intConfig('max_body_bytes', 8192);
        $declared = $request->server('CONTENT_LENGTH');

        // Checked before reading, so an oversized body is refused on its
        // header rather than pulled into memory first.
        if (is_numeric($declared) && (int) $declared > $max) {
            return $accepted;
        }

        $body = self::read($request, $max);

        if ($body === null) {
            return $accepted;
        }

        $payload = json_decode($body, true);
        $sentAt = is_array($payload) && ! array_is_list($payload) && isset($payload['entries'])
            ? ($payload['sent_at'] ?? null)
            : null;

        foreach ($this->entries($payload) as $entry) {
            ClientSensor::record($request, $entry, $sentAt);
        }

        return $accepted;
    }

    public function preflight(Request $request): Response
    {
        $response = new Response('', 204);

        if (! ClientSensor::enabled()) {
            return $response;
        }

        $origin = self::crossOrigin($request, $response);

        if (is_string($origin)) {
            $response->headers->add([
                'Access-Control-Allow-Origin' => $origin,
                'Access-Control-Allow-Methods' => 'POST',
                'Access-Control-Allow-Headers' => 'content-type, traceparent',
                'Access-Control-Max-Age' => '600',
            ]);
        }

        return $response;
    }

    /**
     * The rate of the posts' own throttle under another key, so that preflights cannot use up the posts' allowance.
     *
     * @param  array<array-key, mixed>|string  $middleware
     */
    public static function preflightThrottle(array|string $middleware): string
    {
        foreach ((array) $middleware as $name) {
            if (is_string($name) && preg_match('/(?:\Athrottle|\\\\ThrottleRequests(?:WithRedis)?):(\d+(?:\|\d+)?)(?:,(\d+))?(?:,|\z)/', $name, $match) === 1) {
                return 'throttle:'.$match[1].','.(($match[2] ?? '') === '' ? '1' : $match[2]).',observability-preflight:';
            }
        }

        return 'throttle:60,1,observability-preflight:';
    }

    /** @return list<string>|null */
    public static function allowedOrigins(): ?array
    {
        $raw = config('observability-log.client.allowed_origins', []);

        if ($raw === null || $raw === [] || (is_string($raw) && trim($raw, " \t\n\r\0\x0B,") === '')) {
            return null;
        }

        if (! is_string($raw) && ! is_array($raw)) {
            return [];
        }

        $entries = [];

        foreach (is_string($raw) ? explode(',', $raw) : $raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $entries[] = trim($entry);
            }
        }

        return $entries;
    }

    private static function crossOrigin(Request $request, Response $response): string|false|null
    {
        $allowed = self::allowedOrigins();

        if ($allowed === null) {
            return null;
        }

        $response->headers->set('Vary', 'Origin');

        $header = $request->headers->get('Origin');

        if ($header === null || $header === '' || $request->headers->get('Sec-Fetch-Site') === 'same-origin') {
            return null;
        }

        $origin = self::parseOrigin($header);

        if ($origin === null) {
            return false;
        }

        if ($origin[1] === strtolower($request->getHost()) && (! $origin[3] || $origin[2] === (int) $request->getPort())) {
            return null;
        }

        foreach ($allowed as $entry) {
            if (self::originMatches($origin, $entry)) {
                return $header;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: string, 2: int, 3: bool}|null */
    private static function parseOrigin(string $value, bool $wildcard = false): ?array
    {
        $prefix = $wildcard ? '(\*\.)?' : '()';

        if (! preg_match('#\A(https?)://'.$prefix.'([a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?|\[[0-9a-f:.]{2,45}\])(?::(\d{1,5}))?\z#i', $value, $match)) {
            return null;
        }

        $scheme = strtolower($match[1]);
        $default = $scheme === 'https' ? 443 : 80;
        $port = isset($match[4]) && $match[4] !== '' ? (int) $match[4] : $default;

        return [$scheme, strtolower($match[2]).strtolower($match[3]), $port, $port !== $default];
    }

    /** @param array{0: string, 1: string, 2: int, 3: bool} $origin */
    private static function originMatches(array $origin, string $entry): bool
    {
        $pattern = self::parseOrigin(trim($entry), wildcard: true);

        if ($pattern === null || $pattern[0] !== $origin[0] || $pattern[2] !== $origin[2]) {
            return false;
        }

        if (! str_starts_with($pattern[1], '*.')) {
            return $pattern[1] === $origin[1];
        }

        $suffix = substr($pattern[1], 1);
        $label = substr($origin[1], 0, -strlen($suffix));

        return str_ends_with($origin[1], $suffix)
            && $label !== ''
            && preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/', $label) === 1;
    }

    /**
     * Reads at most one byte past the cap, so a body sent without a usable
     * Content-Length (chunked, say) cannot make the endpoint allocate an
     * arbitrary amount before the cap is applied.
     */
    private static function read(Request $request, int $max): ?string
    {
        $stream = $request->getContent(true);

        if (! is_resource($stream)) {
            $body = $request->getContent();

            return is_string($body) && strlen($body) <= $max ? $body : null;
        }

        $body = stream_get_contents($stream, $max + 1);

        return is_string($body) && strlen($body) <= $max ? $body : null;
    }

    /** @return list<mixed> */
    private function entries(mixed $payload): array
    {
        if (! is_array($payload)) {
            return [];
        }

        $entries = array_is_list($payload) ? $payload : ($payload['entries'] ?? [$payload]);

        if (! is_array($entries) || ! array_is_list($entries)) {
            return [];
        }

        return array_slice($entries, 0, self::intConfig('max_entries', 20));
    }

    private static function intConfig(string $key, int $default): int
    {
        $value = config('observability-log.client.'.$key, $default);

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
