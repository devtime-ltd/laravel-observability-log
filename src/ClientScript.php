<?php

namespace DevtimeLtd\LaravelObservabilityLog;

use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;
use Throwable;

class ClientScript
{
    private static ?string $source = null;

    private static ?string $version = null;

    /**
     * @param  array<string, mixed>  $options  nonce: CSP nonce for the script tag.
     *                                         trace_id: override the resolved trace id.
     *                                         external: load the agent from its route instead of inlining it.
     *                                         endpoint: absolute URL to post to instead of this app's path.
     */
    public static function render(array $options = []): string
    {
        if (! ClientSensor::enabled()) {
            return '';
        }

        $source = self::source();

        if ($source === null) {
            return '';
        }

        $config = json_encode(
            self::config($options),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
        );

        if ($config === false) {
            return '';
        }

        $nonce = isset($options['nonce']) && is_string($options['nonce'])
            ? ' nonce="'.htmlspecialchars($options['nonce'], ENT_QUOTES, 'UTF-8').'"'
            : '';

        if (($options['external'] ?? false) === true) {
            return '<script'.$nonce.' src="'.self::attribute(self::scriptUrl()).'" defer data-observability="'.self::attribute($config).'"></script>';
        }

        return '<script'.$nonce.'>window.__observability='.$config.';'.$source.'</script>';
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function config(array $options): array
    {
        $traceId = $options['trace_id'] ?? RequestContext::traceId(request());

        return [
            'endpoint' => self::endpoint($options['endpoint'] ?? null),
            'collect' => ClientSensor::collecting(),
            'sample' => self::sampleRate(),
            'max_bytes' => (int) config('observability-log.client.max_body_bytes', 8192),
            'max_errors' => self::maxErrors(),
            'trace_id' => is_string($traceId) && ! FieldList::deniesValue($traceId) ? $traceId : null,
        ];
    }

    private static function endpoint(mixed $override): string
    {
        if (is_string($override) && preg_match('#\Ahttps?://[^\s/?\#]+#i', $override) === 1 && filter_var($override, FILTER_VALIDATE_URL) !== false) {
            return $override;
        }

        // Host-relative, so a multi-domain app posts to whichever host
        // served the page, but prefixed for an app mounted in a
        // subdirectory.
        return self::basePath().'/'.ltrim((string) config('observability-log.client.path', '_observability'), '/');
    }

    private static function scriptUrl(): string
    {
        return rtrim(self::endpoint(null), '/').'/client.js?v='.self::version();
    }

    public static function version(): ?string
    {
        $source = self::source();

        if ($source === null) {
            return null;
        }

        return self::$version ??= substr(hash('sha256', $source), 0, 12);
    }

    private static function basePath(): string
    {
        return rtrim(request()?->getBaseUrl() ?? '', '/');
    }

    private static function attribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function maxErrors(): int
    {
        $value = config('observability-log.client.max_errors', 10);

        return is_int($value) && $value > 0 ? $value : 10;
    }

    private static function sampleRate(): float
    {
        $value = config('observability-log.client.sample_rate', 1.0);

        if (! is_numeric($value)) {
            return 1.0;
        }

        return max(0.0, min(1.0, (float) $value));
    }

    public static function source(): ?string
    {
        if (self::$source !== null) {
            return self::$source;
        }

        try {
            $path = __DIR__.'/../resources/client.min.js';
            $contents = is_file($path) ? file_get_contents($path) : false;
        } catch (Throwable) {
            return null;
        }

        if ($contents === false) {
            return null;
        }

        return self::$source = trim($contents);
    }

    /** Test seam: forget the cached script source. */
    public static function flushSource(): void
    {
        self::$source = null;
        self::$version = null;
    }
}
