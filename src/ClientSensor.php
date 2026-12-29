<?php

namespace DevtimeLtd\LaravelObservabilityLog;

use Closure;
use DevtimeLtd\LaravelObservabilityLog\Concerns\EmitsEntries;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\BuildBudget;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\SourceMapSettings;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\StackMapper;
use DevtimeLtd\LaravelObservabilityLog\Support\BrowserStack;
use DevtimeLtd\LaravelObservabilityLog\Support\ClientAction;
use DevtimeLtd\LaravelObservabilityLog\Support\ClientErrorClassifier;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\QueryMessage;
use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;
use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ClientSensor
{
    use EmitsEntries;

    /** @var list<string> */
    public const KINDS = ['error', 'vital', 'action', 'pageview'];

    /** @var list<string> */
    public const VITALS = ['LCP', 'CLS', 'INP', 'TTFB', 'FCP'];

    /** @var list<string> */
    public const RATINGS = ['good', 'needs-improvement', 'poor'];

    /** @var list<string> */
    public const NAV_TYPES = ['load', 'spa'];

    /** @var list<string> */
    public const PLATFORMS = ['web', 'ios', 'android'];

    /** @var array<string, int> */
    private const DEVICE_TEXT = [
        'app_version' => 32,
        'app_build' => 32,
        'update_id' => 64,
        'os_version' => 32,
        'device_model' => 64,
        'screen' => 120,
    ];

    private const CLOCK_WINDOW_MS = 7 * 24 * 60 * 60 * 1000;

    protected const CONFIG_PATH = 'observability-log.client';

    private const TEXT_MAX = 500;

    private const CLASS_NAME = '/\A[A-Za-z_$][A-Za-z0-9_$.]{0,99}\z/';

    private const VIEWPORT = '/\A\d+x\d+\z/';

    private const PAGE_ID = '/\A[A-Za-z0-9_-]{1,64}\z/';

    private const VERSION = '/\A(?:v?\d[0-9A-Za-z.+_-]{0,31}|[0-9a-f]{7,32})\z/';

    private const RELEASE = '/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,63}\z/';

    private const OCCURRED_AT = '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/';

    private const FINGERPRINT = '/\A[0-9a-f]{16}\z/';

    private const TRACE_ID = '/\A[A-Za-z0-9_-]{1,128}\z/';

    private const MINTED_TRACE_ID = '/\A(?!0{32})[0-9a-f]{32}\z/';

    /** @var (Closure(Request, string, array<string, mixed>): array<string, mixed>)|null */
    private static ?Closure $usingCallback = null;

    /** @var (Closure(Request, string, array<string, mixed>): array<string, mixed>)|null */
    private static ?Closure $extendCallback = null;

    /** @var (Closure(string, array<string, mixed>): string)|string|null */
    private static Closure|string|null $messageOverride = null;

    /**
     * Replace the default entry. Receives the raw browser payload, so
     * anything it keeps is unvalidated. Throw or non-array return falls
     * back to default.
     *
     * @param  (Closure(Request, string, array<string, mixed>): array<string, mixed>)|null  $callback
     */
    public static function using(?Closure $callback): void
    {
        self::$usingCallback = $callback;
    }

    /**
     * Add or override fields on the entry. Throw or non-array return keeps the previous entry.
     *
     * @param  (Closure(Request, string, array<string, mixed>): array<string, mixed>)|null  $callback
     */
    public static function extend(?Closure $callback): void
    {
        self::$extendCallback = $callback;
    }

    /**
     * Override the log message. Pass null to revert to the config default.
     *
     * @param  (Closure(string, array<string, mixed>): string)|string|null  $message
     */
    public static function message(Closure|string|null $message): void
    {
        self::$messageOverride = $message;
    }

    public static function enabled(): bool
    {
        return self::normaliseChannels(self::sensorConfig('channel')) !== [];
    }

    /** @return list<string> */
    public static function collecting(): array
    {
        $configured = self::sensorConfig('collect', []);

        $kinds = array_map(ClientAction::currentKind(...), self::normaliseChannels($configured));

        return array_values(array_unique(array_intersect($kinds, self::KINDS)));
    }

    public static function accepts(string $kind): bool
    {
        return in_array($kind, self::collecting(), true);
    }

    /** One browser entry. Anything unrecognised is dropped in silence. */
    public static function record(Request $request, mixed $raw, mixed $sentAt = null): void
    {
        try {
            if (! self::enabled() || ! is_array($raw)) {
                return;
            }

            $kind = ClientAction::currentKind($raw['kind'] ?? null);

            if (! is_string($kind) || ! self::accepts($kind)) {
                return;
            }

            $raw['kind'] = $kind;

            // Only an error counts as a failure here, so the rest go when an
            // app asks for failures only, as they do on every other sensor.
            if ($kind !== 'error' && self::sensorConfig('failures_only', false)) {
                return;
            }

            $entry = self::$usingCallback
                ? self::safeCallback(self::$usingCallback, 'using', $request, $kind, $raw)
                : null;

            if (! is_array($entry)) {
                $entry = self::buildEntry($request, $kind, $raw, $sentAt);
            }

            if ($entry === null) {
                return;
            }

            if (self::$extendCallback) {
                $result = self::safeCallback(self::$extendCallback, 'extend', $request, $kind, $entry);
                if (is_array($result)) {
                    $entry = $result;
                }
            }

            if (FieldList::strict()) {
                $entry = self::withoutFreeText($entry);
            }

            self::dispatchEntry(
                self::sensorConfig('channel'),
                self::levelForStatus($kind === 'error' ? 'failed' : 'success'),
                self::messageFor($kind, $entry),
                $entry,
                'client.'.$kind
            );
        } catch (Throwable $e) {
            self::rethrowFieldViolation($e);

            try {
                Log::error('[ClientSensor] '.QueryMessage::for($e));
            } catch (Throwable) {
            }
        }
    }

    /**
     * What the strict preset keeps of the fields a page can write anything in. A hook may have used the names they are written under.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function withoutFreeText(array $entry): array
    {
        foreach (['stack', 'exception.stacktrace'] as $field) {
            if (isset($entry[$field])) {
                $entry[$field] = is_string($entry[$field]) ? BrowserStack::frames($entry[$field]) : null;
            }
        }

        $forms = [
            'error_type' => self::CLASS_NAME,
            'exception.type' => self::CLASS_NAME,
            'viewport' => self::VIEWPORT,
            'page_id' => self::PAGE_ID,
            'platform' => '/\A(?:'.implode('|', self::PLATFORMS).')\z/',
            'app_version' => self::VERSION,
            'app_build' => self::VERSION,
            'update_id' => self::PAGE_ID,
            'os_version' => self::VERSION,
            'entry_id' => self::PAGE_ID,
            'occurred_at' => self::OCCURRED_AT,
            'error_class' => '/\A(?:'.implode('|', ClientErrorClassifier::CLASSES).')\z/',
            'fingerprint' => self::FINGERPRINT,
            'trace_id' => TraceContext::enabled() ? self::MINTED_TRACE_ID : self::TRACE_ID,
        ];

        if (isset($entry['source_mapped']) && ! is_bool($entry['source_mapped'])) {
            unset($entry['source_mapped']);
        }

        foreach ($forms as $field => $pattern) {
            if (isset($entry[$field]) && ! (is_string($entry[$field]) && preg_match($pattern, $entry[$field]) === 1)) {
                unset($entry[$field]);
            }
        }

        return $entry;
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function buildEntry(Request $request, string $kind, array $raw, mixed $sentAt = null): ?array
    {
        $details = match ($kind) {
            'error' => self::errorFields($request, $raw),
            'vital' => self::vitalFields($raw),
            'action' => self::actionFields($raw),
            'pageview' => self::pageviewFields($raw),
            default => null,
        };

        if ($details === null) {
            return null;
        }

        $url = self::text($raw['url'] ?? null, field: 'url');

        return array_merge([
            'kind' => $kind,
            'page_id' => self::text($raw['page_id'] ?? null, 64),
            // The page's trace id, not the beacon's, so the entry joins to
            // the http.request that rendered it.
            'trace_id' => self::pageTraceId($raw['trace_id'] ?? null) ?? RequestContext::traceId($request),
            'url' => $url,
            'host' => self::urlPart($url, PHP_URL_HOST),
            'path' => self::urlPart($url, PHP_URL_PATH),
            'referrer' => self::text($raw['referrer'] ?? null, field: 'referrer'),
            'viewport' => self::viewport($raw['viewport'] ?? null),
            'user_agent' => $request->userAgent(),
            'ip' => self::clientIp($request),
        ], $details, self::deviceFields($raw, $sentAt));
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, string>
     */
    private static function deviceFields(array $raw, mixed $sentAt): array
    {
        $fields = [];

        $platform = $raw['platform'] ?? null;

        if (is_string($platform) && in_array($platform, self::PLATFORMS, true)) {
            $fields['platform'] = $platform;
        }

        foreach (self::DEVICE_TEXT as $key => $max) {
            $value = self::plainText($raw[$key] ?? null, $max, $key);

            if ($value !== null) {
                $fields[$key] = $value;
            }
        }

        $entryId = $raw['entry_id'] ?? null;

        if (is_string($entryId) && preg_match(self::PAGE_ID, $entryId) === 1) {
            $fields['entry_id'] = $entryId;
        }

        $occurredAt = self::occurredAt($raw['occurred_at'] ?? null, $sentAt);

        if ($occurredAt !== null) {
            $fields['occurred_at'] = $occurredAt;
        }

        return $fields;
    }

    private static function plainText(mixed $value, int $max, string $field): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $stripped = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '', (string) $value);

        return is_string($stripped) ? self::text($stripped, $max, $field) : null;
    }

    private static function occurredAt(mixed $occurred, mixed $sent): ?string
    {
        $occurredMs = self::rfc3339Ms($occurred);

        if ($occurredMs === null) {
            return null;
        }

        $receivedMs = (int) Carbon::now()->getPreciseTimestamp(3);
        $sentMs = self::rfc3339Ms($sent);

        if ($sentMs !== null) {
            $occurredMs = $receivedMs - ($sentMs - $occurredMs);
        }

        if (abs($occurredMs - $receivedMs) > self::CLOCK_WINDOW_MS) {
            return null;
        }

        $seconds = intdiv($occurredMs, 1000);
        $millis = $occurredMs % 1000;

        if ($millis < 0) {
            $seconds--;
            $millis += 1000;
        }

        return gmdate('Y-m-d\TH:i:s', $seconds).sprintf('.%03dZ', $millis);
    }

    private static function rfc3339Ms(mixed $value): ?int
    {
        if (! is_string($value) || strlen($value) > 40) {
            return null;
        }

        $pattern = '/\A(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(?:([Zz])|([+-])(\d{2}):(\d{2}))\z/';

        if (! preg_match($pattern, $value, $m)) {
            return null;
        }

        [, $year, $month, $day, $hour, $minute, $second] = array_map('intval', array_slice($m, 0, 7));

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        $offset = 0;

        if (($m[8] ?? '') === '') {
            $offsetHours = (int) $m[10];
            $offsetMinutes = (int) $m[11];

            if ($offsetHours > 23 || $offsetMinutes > 59) {
                return null;
            }

            $offset = ($m[9] === '-' ? -1 : 1) * ($offsetHours * 3600 + $offsetMinutes * 60);
        }

        $millis = (int) substr(str_pad($m[7] ?? '', 3, '0'), 0, 3);

        return (gmmktime($hour, $minute, $second, $month, $day, $year) - $offset) * 1000 + $millis;
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function errorFields(Request $request, array $raw): ?array
    {
        $message = self::text($raw['message'] ?? null, field: 'error_message');

        if ($message === null) {
            return null;
        }

        $stackCap = self::intConfig('stack_max_bytes', 4096);
        $pageHost = self::urlPart(self::text($raw['url'] ?? null), PHP_URL_HOST);
        $firstPartyHosts = self::normaliseChannels(self::sensorConfig('first_party_hosts', []));
        $stack = self::text($raw['stack'] ?? null, $stackCap);
        $mapped = SourceMapSettings::enabled() ? self::mappedStack($request, $stack, $stackCap, $pageHost, $firstPartyHosts, $raw['release'] ?? null) : null;

        $fields = [
            'error_message' => $message,
            'error_type' => self::text($raw['type'] ?? null, 120),
            'source' => self::text($raw['source'] ?? null, field: 'source'),
            'line' => self::integer($raw['line'] ?? null),
            'col' => self::integer($raw['col'] ?? null),
            'stack' => self::text($mapped ?? $raw['stack'] ?? null, $stackCap, 'stack'),
            'handled' => (bool) ($raw['handled'] ?? false),
        ];

        if (SourceMapSettings::enabled()) {
            $fields['source_mapped'] = $mapped !== null;
        }

        if (! self::sensorConfig('classify_errors', false)) {
            return $fields;
        }

        return $fields + ClientErrorClassifier::classify(
            self::text($raw['message'] ?? null),
            $fields['error_type'],
            self::text($raw['source'] ?? null),
            $mapped === null ? $stack : self::text($mapped, $stackCap),
            $pageHost,
            $firstPartyHosts,
            messageKept: self::lineKeeps('error_message', $message),
            typeKept: $fields['error_type'] !== null && self::lineKeeps('error_type', $fields['error_type']),
            pageAddressKept: ! FieldList::strict(),
        );
    }

    /** Whether a client.error line would carry this value. A message closure can name the line anything, so then no list is known to keep it. */
    private static function lineKeeps(string $field, string $value): bool
    {
        if (self::$messageOverride instanceof Closure && FieldList::active()) {
            return false;
        }

        if ($field === 'error_type' && FieldList::strict() && preg_match(self::CLASS_NAME, $value) !== 1) {
            return false;
        }

        $entry = Naming::otel() ? Naming::rename('client.error', [$field => $value]) : [$field => $value];

        try {
            return FieldList::filter(self::messageFor('error', []), $entry, 'client.error') !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  list<string>  $firstPartyHosts
     */
    private static function mappedStack(Request $request, ?string $stack, int $cap, ?string $pageHost, array $firstPartyHosts, mixed $release): ?string
    {
        // A stack longer than the cap is one the deny list refuses, and stays as it is to be dropped.
        if ($stack === null || strlen($stack) > $cap) {
            return null;
        }

        try {
            $resolver = SourceMapSettings::resolver();

            return $resolver === null ? null : (new StackMapper(
                $resolver,
                static fn (string $file) => ClientErrorClassifier::isOwnScript($file, $pageHost, $firstPartyHosts),
                is_string($release) && preg_match(self::RELEASE, $release) === 1 ? $release : null,
                BuildBudget::of($request),
            ))->map($stack, cutShort: strlen($stack) >= $cap - 3);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function vitalFields(array $raw): ?array
    {
        $name = $raw['name'] ?? null;
        $value = $raw['value'] ?? null;

        if (! is_string($name) || ! in_array($name, self::VITALS, true) || ! is_numeric($value)) {
            return null;
        }

        $rating = $raw['rating'] ?? null;

        return [
            'vital' => $name,
            'value' => round((float) $value, 4),
            'rating' => is_string($rating) && in_array($rating, self::RATINGS, true) ? $rating : null,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function actionFields(array $raw): ?array
    {
        $name = $raw['name'] ?? null;

        if (! is_string($name) || ! in_array($name, self::allowedActions(), true)) {
            return null;
        }

        return [
            'action' => $name,
            'props' => self::props($raw['props'] ?? null),
        ];
    }

    /**
     * @param  array<mixed, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private static function pageviewFields(array $raw): ?array
    {
        $navType = $raw['nav_type'] ?? null;

        return [
            'from' => self::text($raw['from'] ?? null, field: 'from'),
            'to' => self::text($raw['to'] ?? null, field: 'to'),
            'nav_type' => is_string($navType) && in_array($navType, self::NAV_TYPES, true) ? $navType : 'spa',
        ];
    }

    /** @return list<string> */
    private static function allowedActions(): array
    {
        return [
            ...self::normaliseChannels(self::sensorConfig('actions', [])),
            ...self::normaliseChannels(self::sensorConfig('events', [])),
        ];
    }

    /** @return array<string, scalar>|null */
    private static function props(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $max = self::intConfig('max_props', 10);
        $length = self::intConfig('prop_max_length', 200);
        $out = [];

        foreach ($raw as $key => $value) {
            if (count($out) >= $max) {
                break;
            }

            if (! is_string($key) || ! is_scalar($value)) {
                continue;
            }

            $name = self::text($key, 60);
            $clean = is_string($value) ? self::text($value, $length) : $value;

            if ($name === null || $clean === null) {
                continue;
            }

            $out[$name] = $clean;
        }

        return $out === [] ? null : $out;
    }

    /** @param array<string, mixed> $entry */
    private static function messageFor(string $kind, array $entry): string
    {
        if (self::$messageOverride instanceof Closure) {
            $result = self::safeCallback(self::$messageOverride, 'message', $kind, $entry);

            if (is_string($result) && $result !== '') {
                return $result;
            }
        } elseif (is_string(self::$messageOverride) && self::$messageOverride !== '') {
            return self::$messageOverride;
        }

        if ($kind === ClientAction::FIELD) {
            return ClientAction::message();
        }

        $messages = self::sensorConfig('messages', []);

        if (is_array($messages) && isset($messages[$kind]) && is_string($messages[$kind]) && $messages[$kind] !== '') {
            return $messages[$kind];
        }

        return 'client.'.$kind;
    }

    private static function viewport(mixed $raw): ?string
    {
        if (! is_array($raw)) {
            return self::text($raw, 24);
        }

        $width = self::integer($raw['w'] ?? $raw[0] ?? null);
        $height = self::integer($raw['h'] ?? $raw[1] ?? null);

        return $width !== null && $height !== null ? $width.'x'.$height : null;
    }

    private static function urlPart(?string $url, int $component): ?string
    {
        if ($url === null) {
            return null;
        }

        $part = parse_url($url, $component);

        return is_string($part) && $part !== '' ? $part : null;
    }

    private static function pageTraceId(mixed $value): ?string
    {
        if (! TraceContext::enabled()) {
            return self::text($value, 128);
        }

        return TraceContext::isTraceId($value) ? $value : null;
    }

    /** A denied value longer than $max stays whole, so the field list still recognises and drops it. */
    private static function text(mixed $value, ?int $max = null, string $field = ''): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $string = trim((string) $value);

        if ($string === '') {
            return null;
        }

        $max ??= self::TEXT_MAX;

        if ($max <= 0 || strlen($string) <= $max) {
            return $string;
        }

        $string = FieldList::blankField($field, self::cut($string, max($max, self::intConfig('max_body_bytes', 8192))));

        if (strlen($string) <= $max || FieldList::deniesValue($string, $field, 'client.error')) {
            return $string;
        }

        return self::cut($string, $max);
    }

    private static function cut(string $value, int $max): string
    {
        return function_exists('mb_strcut')
            ? mb_strcut($value, 0, $max, 'UTF-8')
            : substr($value, 0, $max);
    }

    private static function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function intConfig(string $key, int $default): int
    {
        $value = self::sensorConfig($key, $default);

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
