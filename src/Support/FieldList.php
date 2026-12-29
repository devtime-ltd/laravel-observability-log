<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Deny\QueryString;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Standard;
use DevtimeLtd\LaravelObservabilityLog\Support\Presets\Strict;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Log\Logger as IlluminateLogger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonSerializable;
use LogicException;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Logger as MonologLogger;
use ReflectionReference;
use Stringable;
use Throwable;
use WeakMap;

class FieldList
{
    /** @var list<string> */
    public const ALWAYS = [
        'trace_id',
        'span_id',
        'parent_span_id',
        'started_at',
        'session_id',
        'pseudonym_id',
        'service.name',
        'service.version',
        'deployment.environment.name',
        'alert',
    ];

    /** @var array<string, array{0: string, 1: string}> */
    private const MESSAGE_KEYS = [
        'http.request' => ['requests', 'message'],
        'error.exception' => ['exceptions', 'message'],
        'job.queued' => ['jobs', 'queued_message'],
        'job.attempt' => ['jobs', 'attempt_message'],
        'console.command' => ['commands', 'message'],
        'schedule.task' => ['schedule', 'message'],
        'http.outgoing' => ['outgoing_http', 'message'],
        'client.error' => ['client', 'messages.error'],
        'client.vital' => ['client', 'messages.vital'],
        'client.event' => ['client', 'messages.event'],
        'client.pageview' => ['client', 'messages.pageview'],
    ];

    /** @var list<string> */
    public const INTERNAL_PREFIXES = [
        '[RequestSensor] ',
        '[ExceptionSensor] ',
        '[JobSensor] ',
        '[CommandSensor] ',
        '[ScheduledTaskSensor] ',
        '[OutgoingHttpSensor] ',
        '[ClientSensor] ',
        '[RequestContext] ',
        '[ObservabilityLog] ',
    ];

    /** @var list<string> */
    private const URL_FIELDS = ['url', 'url.full', 'referer', 'referrer', 'redirect_to', 'from', 'to', 'source'];

    /** @var list<string> */
    private const QUERY_FIELDS = ['query_string', 'url.query'];

    /** @var list<string> */
    private const TEXT_FIELDS = ['message', 'error_message', 'stack'];

    private const NORMALISE_DEPTH = 16;

    private const TOO_DEEP = '[nested too deeply]';

    /** @var WeakMap<object, true>|null */
    private static ?WeakMap $guarded = null;

    /** @var array{message: string, kind: string}|null */
    private static ?array $writing = null;

    public static function writing(string $message, string $kind, Closure $write): void
    {
        $outer = self::$writing;
        self::$writing = $kind === '' ? null : ['message' => $message, 'kind' => $kind];

        try {
            $write();
        } finally {
            self::$writing = $outer;
        }
    }

    public static function writingKind(string $message): ?string
    {
        return self::$writing !== null && self::$writing['message'] === $message ? self::$writing['kind'] : null;
    }

    public static function enforcing(): bool
    {
        return (bool) config('observability-log.fields.enforce', false);
    }

    public static function isInternal(string $message): bool
    {
        foreach (self::INTERNAL_PREFIXES as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function active(): bool
    {
        return self::enforcing()
            || self::shapes() !== []
            || DenyRules::any();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function filter(string $message, array $entry, ?string $kind = null): array
    {
        if (! self::active()) {
            return $entry;
        }

        return self::apply($message, $entry, kind: $kind);
    }

    private static function guards(): bool
    {
        return self::active() || Identity::anyEnabled();
    }

    public static function guard(mixed $logger, ?string $channel = null): void
    {
        if (! self::guards()) {
            return;
        }

        self::install($logger, $channel);
    }

    public static function guardChannels(): void
    {
        DenyRules::assertValid();

        if (! self::guards()) {
            return;
        }

        foreach (self::packageChannels() as $channel) {
            try {
                self::install(Log::channel($channel), $channel);
            } catch (UnguardedHandler $e) {
                throw $e;
            } catch (Throwable) {
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function packageChannels(): array
    {
        $configured = [config('observability-log.channel')];

        foreach (['requests', 'exceptions', 'jobs', 'commands', 'schedule', 'outgoing_http', 'client'] as $section) {
            $configured[] = config('observability-log.'.$section.'.channel');
        }

        $channels = [];

        foreach ($configured as $value) {
            foreach (is_string($value) ? explode(',', $value) : (is_array($value) ? $value : []) as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $channels[trim($name)] = true;
                }
            }
        }

        return array_keys($channels);
    }

    public static function install(mixed $logger, ?string $channel = null): void
    {
        try {
            if ($logger instanceof IlluminateLogger) {
                $logger = $logger->getLogger();
            }

            if (! $logger instanceof MonologLogger) {
                return;
            }

            $handlers = $logger->getHandlers();
            $channel ??= $logger->getName();
        } catch (Throwable) {
            return;
        }

        self::$guarded ??= new WeakMap;

        foreach ($handlers as $handler) {
            if (isset(self::$guarded[$handler])) {
                continue;
            }

            try {
                if (! $handler instanceof ProcessableHandlerInterface) {
                    throw new LogicException('not processable');
                }

                self::pushLast($handler);
                self::$guarded[$handler] = true;
            } catch (Throwable) {
                if (config('observability-log.fields.unlisted') === 'throw' && self::active()) {
                    throw new UnguardedHandler(sprintf(
                        'The field list cannot guard handler %s on channel "%s": it does not accept processors.',
                        get_class($handler),
                        $channel
                    ));
                }
            }
        }
    }

    private static function pushLast(ProcessableHandlerInterface $handler): void
    {
        $existing = [];

        for ($i = 0; $i < 1000; $i++) {
            try {
                $existing[] = $handler->popProcessor();
            } catch (LogicException) {
                break;
            }
        }

        $handler->pushProcessor(new FieldListProcessor);

        foreach (array_reverse($existing) as $processor) {
            $handler->pushProcessor($processor);
        }
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    public static function apply(string $message, array $fields, bool $internal = false, ?string $kind = null): array
    {
        $throw = ! $internal && config('observability-log.fields.unlisted') === 'throw';
        $enforcing = self::enforcing();
        $own = $enforcing && ! $internal ? self::ownList($message) : null;
        $untouched = $enforcing && ! $internal && $own === null && config('observability-log.fields.scope') === 'package';

        if ($untouched && ! self::checksValues()) {
            return Identity::scrub($fields);
        }

        // Where the list applies in full, dropThrowables() removes them below.
        $fields = self::normalise($fields, 0, (! $enforcing || $untouched) && DenyRules::any());

        $parameters = DenyRules::queryParameters();

        if ($parameters !== []) {
            $fields = self::blankParameters($fields, '', $parameters);
        }

        $forbidden = [];
        $names = DenyRules::fields() + DenyRules::fieldsFor($message, $kind);
        $fields = self::deny($fields, '', $names, DenyRules::values(), $forbidden);

        if ($forbidden !== [] && $throw) {
            throw new ForbiddenField($message, array_values(array_unique($forbidden)));
        }

        $fields = Identity::scrub($fields);

        $unlisted = [];

        if ($enforcing && ! $untouched) {
            $fields = self::dropThrowables($fields, '', $unlisted);
        }

        $shapes = self::shapes();

        if ($shapes !== []) {
            $fields = self::checkShapes($fields, '', $shapes, $unlisted);
        }

        if ($enforcing && ! $untouched) {
            $tree = self::treeFor($own);
            $dropped = [];
            $fields = self::checkAlwaysValues(self::allowTop($fields, $tree, $dropped));
            $unlisted = array_merge($unlisted, self::unexpected($message, $dropped));
        }

        if ($unlisted !== [] && $throw) {
            throw new UnlistedField($message, array_values(array_unique($unlisted)));
        }

        return $fields;
    }

    /** False only when no value of this top-level field could be written on the line. */
    public static function couldKeep(string $message, string $field, string $kind): bool
    {
        $field = Naming::otel() ? Naming::translate($kind, $field) : $field;

        if (self::denied('', $field, DenyRules::fields() + DenyRules::fieldsFor($message, $kind))) {
            return false;
        }

        if (! self::enforcing()) {
            return true;
        }

        $own = self::ownList($message);

        return ($own === null && config('observability-log.fields.scope') === 'package')
            || self::nodeFor(self::treeFor($own), $field) !== null;
    }

    /**
     * @return list<string>
     */
    public static function listFor(string $message): array
    {
        return array_values(array_unique(array_merge(self::baseList(), self::ownList($message) ?? [])));
    }

    /**
     * @return list<string>|null
     */
    public static function ownList(string $message): ?array
    {
        $kind = self::kindFor($message);
        $patterns = $kind === null;

        $list = self::lookup(config('observability-log.fields.lines'), $message, $patterns);

        if ($list === null && $kind !== null) {
            $preset = self::presetList($kind);
            $list = $preset !== [] ? $preset : null;
        } elseif ($list === null) {
            $alerts = ObservabilityLog::alertNames();
            $list = array_key_exists($message, $alerts) ? $alerts[$message] : null;
        }

        $added = self::lookup(config('observability-log.fields.add'), $message, $patterns);

        if ($list === null && $added === null) {
            return null;
        }

        $list = array_values(array_filter(array_merge($list ?? [], $added ?? []), static fn ($field) => is_string($field) && $field !== ''));

        if ($kind !== null && Naming::otel()) {
            $list = array_merge($list, array_map(static fn (string $field) => Naming::translate($kind, $field), $list));
        }

        return array_values(array_unique($list));
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function lookup(mixed $map, string $message, bool $patterns): ?array
    {
        if (! is_array($map)) {
            return null;
        }

        if (isset($map[$message]) && is_array($map[$message])) {
            return $map[$message];
        }

        if (! $patterns) {
            return null;
        }

        $best = null;

        foreach ($map as $key => $list) {
            if (is_string($key) && str_contains($key, '*') && is_array($list)
                && ($best === null || strlen($key) > strlen($best)) && Str::is($key, $message)) {
                $best = $key;
            }
        }

        return $best === null ? null : $map[$best];
    }

    private static function checksValues(): bool
    {
        return self::shapes() !== []
            || DenyRules::any();
    }

    /**
     * @param  list<string>  $dropped
     * @return list<string>
     */
    private static function unexpected(string $message, array $dropped): array
    {
        $kind = self::kindFor($message);

        if ($kind === null || $dropped === []) {
            return $dropped;
        }

        $known = Standard::emitted()[$kind] ?? [];

        if (Naming::otel()) {
            $known = array_merge($known, array_map(static fn (string $field) => Naming::translate($kind, $field), $known));
        }

        $parents = [];
        foreach ($known as $field) {
            $segments = explode('.', $field);
            while (array_pop($segments) !== null && $segments !== []) {
                $parents[implode('.', $segments)] = true;
            }
        }

        $known = array_flip($known) + $parents;

        return array_values(array_filter($dropped, static function (string $path) use ($known) {
            $prefix = '';

            foreach (explode('.', $path) as $segment) {
                $prefix = $prefix === '' ? $segment : $prefix.'.'.$segment;

                if (isset($known[$prefix])) {
                    return false;
                }
            }

            return ! isset($known[$path]);
        }));
    }

    public static function kindFor(string $message): ?string
    {
        foreach (self::MESSAGE_KEYS as $kind => [$section, $key]) {
            $configured = config('observability-log.'.$section.'.'.$key);

            if ((is_string($configured) && $configured !== '' ? $configured : $kind) === $message) {
                return $kind;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function presetList(string $kind): array
    {
        $lists = match (config('observability-log.fields.preset')) {
            'standard' => Standard::lists(),
            'strict' => Strict::lists(),
            default => [],
        };

        return $lists[$kind] ?? [];
    }

    /**
     * @return list<string>
     */
    private static function baseList(): array
    {
        $always = config('observability-log.fields.always');

        $base = array_values(array_filter(self::ALWAYS, static fn (string $field) => ! in_array($field, Identity::SLOTS, true) || Identity::enabled($field)));

        return array_merge($base, is_array($always) ? array_values(array_filter($always, 'is_string')) : []);
    }

    /**
     * @param  list<string>|null  $own
     * @return array<string, mixed>
     */
    private static function treeFor(?array $own): array
    {
        return self::compile(array_values(array_unique(array_merge(self::baseList(), $own ?? []))));
    }

    /**
     * @param  list<string>  $list
     * @return array<string, mixed>
     */
    private static function compile(array $list): array
    {
        $tree = [];

        foreach ($list as $field) {
            $node = &$tree;
            foreach (explode('.', $field) as $segment) {
                $node[$segment] ??= ['whole' => false, 'keys' => []];
                $last = &$node[$segment];
                $node = &$last['keys'];
            }
            $last['whole'] = true;
            unset($node, $last);
        }

        return $tree;
    }

    /**
     * @param  array<string, mixed>  $tree
     * @return array{whole: bool, keys: array<string, mixed>}|null
     */
    private static function nodeFor(array $tree, string $key): ?array
    {
        $node = null;

        foreach (explode('.', $key) as $segment) {
            $node = $tree[$segment] ?? null;

            if ($node === null) {
                return null;
            }

            $tree = $node['keys'];
        }

        return $node;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<string, mixed>  $tree
     * @param  list<string>  $unlisted
     * @return array<array-key, mixed>
     */
    private static function allowTop(array $fields, array $tree, array &$unlisted): array
    {
        $out = [];

        foreach ($fields as $key => $value) {
            $key = (string) $key;
            $node = self::nodeFor($tree, $key);

            if (is_array($value) && $value !== [] && $node !== null && $node['keys'] !== []) {
                $filtered = self::allowNode($value, $node, $key, $unlisted);
                if ($filtered !== []) {
                    $out[$key] = $filtered;
                }
            } elseif ($node !== null && $node['whole']) {
                $out[$key] = $value;
            } else {
                $unlisted[] = $key;
            }
        }

        return $out;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array{whole: bool, keys: array<string, mixed>}  $node
     * @param  list<string>  $unlisted
     * @return array<array-key, mixed>
     */
    private static function allowNode(array $value, array $node, string $path, array &$unlisted): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            if (is_int($key)) {
                if (is_array($item)) {
                    $filtered = self::allowNode($item, $node, $path, $unlisted);
                    if ($filtered !== []) {
                        $out[$key] = $filtered;
                    }
                } elseif ($node['whole']) {
                    $out[$key] = $item;
                } else {
                    $unlisted[] = $path;
                }

                continue;
            }

            $child = self::nodeFor($node['keys'], $key);
            $childPath = $path.'.'.$key;

            if (is_array($item) && $item !== [] && $child !== null && $child['keys'] !== []) {
                $filtered = self::allowNode($item, $child, $childPath, $unlisted);
                if ($filtered !== []) {
                    $out[$key] = $filtered;
                }
            } elseif ($child !== null && $child['whole']) {
                $out[$key] = $item;
            } else {
                $unlisted[] = $childPath;
            }
        }

        return array_is_list($value) ? array_values($out) : $out;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<string, string>  $shapes
     * @param  list<string>  $unlisted
     * @return array<array-key, mixed>
     */
    private static function checkShapes(array $fields, string $path, array $shapes, array &$unlisted): array
    {
        foreach ($fields as $key => $value) {
            $fullPath = self::pathTo($path, $key);

            if (is_string($key) && isset($shapes[$fullPath])) {
                if (! self::shapeMatches($value, $shapes[$fullPath])) {
                    unset($fields[$key]);
                    $unlisted[] = $fullPath;
                }
            } elseif (is_array($value)) {
                $fields[$key] = self::checkShapes($value, $fullPath, $shapes, $unlisted);
            }
        }

        return $fields;
    }

    /** An integer key is an index and adds nothing to the path, in a list or not. */
    private static function pathTo(string $path, int|string $key): string
    {
        return match (true) {
            is_int($key) => $path,
            $path === '' => $key,
            default => $path.'.'.$key,
        };
    }

    private static function shapeMatches(mixed $value, string $pattern): bool
    {
        return is_string($value) && @preg_match($pattern, $value) === 1;
    }

    /** Blanks the listed query parameters when the field holds a URL, a query string or message text. */
    public static function blankField(string $path, string $value): string
    {
        return self::blankValue($path, $value, DenyRules::queryParameters());
    }

    /**
     * @param  array<string, true>  $parameters
     */
    private static function blankValue(string $path, string $value, array $parameters): string
    {
        $segments = explode('.', $path);
        $name = end($segments);
        $pair = implode('.', array_slice($segments, -2));

        return match (true) {
            in_array($pair, self::URL_FIELDS, true), in_array($name, self::URL_FIELDS, true) => QueryString::blankUrl($value, $parameters),
            in_array($pair, self::QUERY_FIELDS, true), in_array($name, self::QUERY_FIELDS, true) => QueryString::blank($value, $parameters),
            in_array($name, self::TEXT_FIELDS, true) => QueryString::blankText($value, $parameters),
            default => $value,
        };
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<string, true>  $parameters
     * @return array<array-key, mixed>
     */
    private static function blankParameters(array $fields, string $path, array $parameters): array
    {
        foreach ($fields as $key => $value) {
            $fullPath = self::pathTo($path, $key);

            if (is_string($value)) {
                $fields[$key] = self::blankValue($fullPath, $value, $parameters);
            } elseif (is_array($value)) {
                $fields[$key] = self::blankParameters($value, $fullPath, $parameters);
            }
        }

        return $fields;
    }

    public static function deniesValue(string $value): bool
    {
        return self::hitsAny(DenyRules::values(), $value);
    }

    /**
     * @param  list<string>  $patterns
     */
    private static function hitsAny(array $patterns, string $value): bool
    {
        foreach ($patterns as $pattern) {
            // preg_match returns false when it cannot answer; that counts as a hit.
            if (@preg_match($pattern, $value) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $names
     */
    private static function denied(string $path, string $key, array $names): bool
    {
        if ($names === []) {
            return false;
        }

        $key = DenyRules::fold($key);
        $prefix = $path === '' ? '' : DenyRules::fold($path).'.';

        if (self::named($prefix.$key, $names)) {
            return true;
        }

        for ($dot = strpos($key, '.'); $dot !== false; $dot = strpos($key, '.', $dot + 1)) {
            $parent = $prefix.substr($key, 0, $dot);

            if (self::named($parent, $names) && ! Naming::sharesPrefix($key, $parent)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $names
     */
    private static function named(string $path, array $names): bool
    {
        $dot = strrpos($path, '.');

        return isset($names[$path]) || ($dot !== false && isset($names[substr($path, $dot + 1)]));
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  array<string, true>  $names
     * @param  list<string>  $patterns
     * @param  list<string>  $forbidden
     * @return array<array-key, mixed>
     */
    private static function deny(array $fields, string $path, array $names, array $patterns, array &$forbidden): array
    {
        if ($names === [] && $patterns === []) {
            return $fields;
        }

        $list = array_is_list($fields);

        foreach ($fields as $key => $value) {
            $fullPath = self::pathTo($path, $key);

            if (is_string($key) && self::hitsAny($patterns, $key)) {
                unset($fields[$key]);
                $forbidden[] = $path === '' ? '(key)' : $path.'.(key)';

                continue;
            }

            if (is_string($key) && $value !== RequestContext::REDACTED && self::denied($path, $key, $names)) {
                unset($fields[$key]);
                $forbidden[] = $fullPath;

                continue;
            }

            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                if (self::hitsAny($patterns, (string) $value)) {
                    unset($fields[$key]);
                    $forbidden[] = $fullPath === '' ? '(value)' : $fullPath;
                }
            } elseif (is_array($value)) {
                $fields[$key] = self::deny($value, $fullPath, $names, $patterns, $forbidden);
            }
        }

        return $list ? array_values($fields) : $fields;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  list<string>  $open  the references being read above this one
     * @return array<array-key, mixed>
     */
    private static function normalise(array $fields, int $depth, bool $throwables, array $open = []): array
    {
        $out = [];

        foreach ($fields as $key => $value) {
            $reference = is_array($value) ? ReflectionReference::fromArrayElement($fields, $key)?->getId() : null;

            if ($reference !== null && in_array($reference, $open, true)) {
                $out[$key] = self::TOO_DEEP;

                continue;
            }

            $out[$key] = self::normaliseValue($value, $depth, $throwables, $reference === null ? $open : [...$open, $reference]);
        }

        return $out;
    }

    /**
     * @param  list<string>  $open
     */
    private static function normaliseValue(mixed $value, int $depth, bool $throwables, array $open): mixed
    {
        if (is_array($value)) {
            return $depth >= self::NORMALISE_DEPTH
                ? self::TOO_DEEP
                : self::normalise($value, $depth + 1, $throwables, $open);
        }

        if (! is_object($value)) {
            return $value;
        }

        if ($depth >= self::NORMALISE_DEPTH) {
            return get_class($value);
        }

        if ($value instanceof Throwable) {
            return $throwables ? ThrowableFields::for($value) : $value;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::RFC3339);
        }

        if (class_exists(Model::class) && $value instanceof Model) {
            return ['model' => get_class($value), 'id' => self::normaliseValue($value->getKey(), $depth + 1, $throwables, $open)];
        }

        if ($value instanceof Arrayable) {
            return self::normaliseValue($value->toArray(), $depth + 1, $throwables, $open);
        }

        if ($value instanceof JsonSerializable) {
            return self::normaliseValue($value->jsonSerialize(), $depth + 1, $throwables, $open);
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        return get_class($value);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @param  list<string>  $unlisted
     * @return array<array-key, mixed>
     */
    private static function dropThrowables(array $fields, string $path, array &$unlisted): array
    {
        $list = array_is_list($fields);

        foreach ($fields as $key => $value) {
            $fullPath = self::pathTo($path, $key);

            if ($value instanceof Throwable) {
                unset($fields[$key]);
                $unlisted[] = $fullPath;
            } elseif (is_array($value)) {
                $fields[$key] = self::dropThrowables($value, $fullPath, $unlisted);
            }
        }

        return $list ? array_values($fields) : $fields;
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    private static function checkAlwaysValues(array $fields): array
    {
        if (array_key_exists('alert', $fields) && $fields['alert'] !== true) {
            unset($fields['alert']);
        }

        if (! TraceContext::enabled()) {
            return $fields;
        }

        foreach (['trace_id' => 32, 'span_id' => 16, 'parent_span_id' => 16] as $field => $length) {
            if (array_key_exists($field, $fields)
                && ! (is_string($fields[$field]) && preg_match('/\A[0-9a-f]{'.$length.'}\z/', $fields[$field]) === 1)) {
                unset($fields[$field]);
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private static function shapes(): array
    {
        $shapes = config('observability-log.fields.shapes');

        if (! is_array($shapes)) {
            return [];
        }

        $valid = array_filter($shapes, static fn ($pattern, $field) => is_string($field) && $field !== '' && is_string($pattern) && $pattern !== '', ARRAY_FILTER_USE_BOTH);
        $expanded = $valid;

        foreach ($valid as $field => $pattern) {
            foreach (Naming::aliases($field) as $alias) {
                $expanded[$alias] ??= $pattern;
            }
        }

        return $expanded;
    }
}
