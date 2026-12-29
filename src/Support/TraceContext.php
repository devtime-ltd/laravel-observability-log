<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Closure;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use Symfony\Component\HttpFoundation\Response;

class TraceContext
{
    public const CONTEXT_KEY = 'trace_id';

    public const PARENT_KEY = 'observability_log.parent_span_id';

    public const MAX_PENDING = 100;

    private const UNIT_KINDS = ['http.request', 'console.command', 'schedule.task', 'job.attempt', 'http.outgoing'];

    /** @var list<array{key: string, kind: string, trace_id: string, span_id: string, parent_span_id: ?string, started_at: string, previous: mixed, finished: bool}> */
    private array $stack = [];

    /** @var array<string, array{key: string, kind: string, trace_id: string, span_id: string, parent_span_id: ?string, started_at: string, previous: mixed, finished: bool}> */
    private array $leaves = [];

    /** @var array<string, true> */
    private array $propagated = [];

    /** @var array{key: string, kind: string, trace_id: string, span_id: string, parent_span_id: ?string, started_at: string, previous: mixed, finished: bool}|null */
    private ?array $emitting = null;

    public static function enabled(): bool
    {
        return (bool) config('observability-log.trace.mint', false);
    }

    public static function traceId(): ?string
    {
        return self::enabled() ? self::currentTraceId() : null;
    }

    public static function spanId(): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        return self::state()->top()['span_id'] ?? null;
    }

    public static function traceparent(): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $frame = self::state()->top();

        return $frame === null ? null : self::formatTraceparent($frame['trace_id'], $frame['span_id']);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function stamp(string $kind, array $entry): array
    {
        if (! self::enabled()) {
            return $entry;
        }

        $state = self::state();

        if (in_array($kind, self::UNIT_KINDS, true)) {
            $frame = $state->emitting;

            if ($frame === null) {
                $entry['trace_id'] ??= self::ensureTraceId();

                return $entry;
            }

            $entry['trace_id'] ??= $frame['trace_id'];
            $entry['span_id'] ??= $frame['span_id'];

            if ($frame['parent_span_id'] !== null) {
                $entry['parent_span_id'] ??= $frame['parent_span_id'];
            }

            $entry['started_at'] ??= $frame['started_at'];

            return $entry;
        }

        $frame = $state->top();

        if ($frame === null) {
            $entry['trace_id'] ??= self::ensureTraceId();

            return $entry;
        }

        $entry['trace_id'] ??= $frame['trace_id'];

        if ($entry['trace_id'] === $frame['trace_id']) {
            $entry['span_id'] ??= $frame['span_id'];
        }

        return $entry;
    }

    public static function startRequest(Request $request): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $previous = $state->discardFinishedRequest();

        $incoming = self::accepts('traceparent')
            ? self::parseTraceparent($request->headers->get('traceparent'))
            : null;

        $state->push(
            self::key('request', $request),
            'request',
            $incoming['trace_id'] ?? self::newTraceId(),
            $incoming['span_id'] ?? null,
        );

        if ($previous !== false) {
            $state->stack[array_key_last($state->stack)]['previous'] = $previous;
        }
    }

    public static function finishRequest(Request $request): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $key = self::key('request', $request);

        foreach ($state->stack as $index => $frame) {
            if ($frame['key'] === $key) {
                $frame['finished'] = true;
                $state->stack = [...array_slice($state->stack, 0, $index), $frame];

                return;
            }
        }
    }

    public static function startUnit(string $kind, object $subject): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $state->leaveFinishedRequest();

        $key = self::key($kind, $subject);
        $parent = self::pullParent();
        $current = $state->top();

        if ($current !== null) {
            $state->push($key, $kind, $current['trace_id'], $current['span_id']);
        } elseif ($parent !== null && self::isTraceId($traceId = Context::get(self::CONTEXT_KEY))) {
            $state->push($key, $kind, $traceId, $parent);
        } else {
            $state->push($key, $kind, self::newTraceId(), null);
        }
    }

    public static function startJob(object $job, bool $sync = false): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();

        if (! $sync) {
            $state->leaveFinishedRequest();
            $state->truncateAtKind('job');
        }

        $parent = self::pullParent();
        $traceId = Context::get(self::CONTEXT_KEY);
        $kind = $sync ? 'sync-job' : 'job';

        if (self::isTraceId($traceId)) {
            $state->push(self::key('job', $job), $kind, $traceId, $parent);
        } else {
            $state->push(self::key('job', $job), $kind, self::newTraceId(), null);
        }
    }

    public static function startTask(object $task): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $state->leaveFinishedRequest();
        $previous = $state->truncateAtKind('task');

        $state->push(self::key('task', $task), 'task', self::newTraceId(), null);

        if ($previous !== false) {
            $state->stack[array_key_last($state->stack)]['previous'] = $previous;
        }
    }

    public static function clearTask(): void
    {
        if (! self::enabled()) {
            return;
        }

        $previous = self::state()->truncateAtKind('task');

        if ($previous !== false) {
            self::restore($previous);
        }
    }

    public static function startOutgoing(ClientRequest $request): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $traceId = self::ensureTraceId();
        $spanId = null;

        $sent = self::parseTraceparent($request->header('traceparent')[0] ?? null);

        if ($sent !== null && $sent['trace_id'] === $traceId && isset($state->propagated[$sent['span_id']])) {
            $spanId = $sent['span_id'];
            unset($state->propagated[$spanId]);
        }

        $key = self::key('outgoing', $request);
        unset($state->leaves[$key]);

        $state->leaves[$key] = [
            'key' => $key,
            'kind' => 'outgoing',
            'trace_id' => $traceId,
            'span_id' => $spanId ?? self::newSpanId(),
            'parent_span_id' => $state->top()['span_id'] ?? null,
            'started_at' => self::now(),
            'previous' => null,
            'finished' => false,
        ];

        $state->leaves = self::capped($state->leaves);
    }

    public static function within(string $kind, ?object $subject, Closure $emit): mixed
    {
        if (! self::enabled()) {
            return $emit();
        }

        return self::emitAs($subject === null ? null : self::key($kind, $subject), $emit);
    }

    public static function finish(string $kind, ?object $subject, Closure $emit, bool $keep = false): mixed
    {
        if (! self::enabled()) {
            return $emit();
        }

        $key = $subject === null ? null : self::key($kind, $subject);

        try {
            return self::emitAs($key, $emit);
        } finally {
            if (! $keep && $key !== null) {
                self::end($key);
            }
        }
    }

    public static function reset(): void
    {
        if (! self::enabled()) {
            return;
        }

        $state = self::state();
        $state->stack = [];
        $state->leaves = [];
        $state->propagated = [];
        $state->emitting = null;

        Context::forget(self::CONTEXT_KEY);
        Context::forgetHidden(self::PARENT_KEY);
    }

    public static function dehydrating(ContextRepository $context): void
    {
        if (! self::enabled()) {
            return;
        }

        $context->add(self::CONTEXT_KEY, self::ensureTraceId());

        $spanId = self::state()->top()['span_id'] ?? null;

        if ($spanId !== null) {
            $context->addHidden(self::PARENT_KEY, $spanId);
        } else {
            $context->forgetHidden(self::PARENT_KEY);
        }
    }

    public static function propagate(RequestInterface $request): RequestInterface
    {
        if (! self::enabled() || $request->hasHeader('traceparent')) {
            return $request;
        }

        if (! self::hostMatches($request->getUri())) {
            return $request;
        }

        $traceId = self::ensureTraceId();
        $spanId = self::newSpanId();
        $state = self::state();
        $state->propagated[$spanId] = true;
        $state->propagated = self::capped($state->propagated);

        return $request->withHeader('traceparent', self::formatTraceparent($traceId, $spanId));
    }

    public static function addResponseHeader(Response $response): void
    {
        if (! self::enabled()) {
            return;
        }

        $name = config('observability-log.trace.response_header');
        $traceId = self::currentTraceId();

        if (is_string($name) && $name !== '' && $traceId !== null) {
            $response->headers->set($name, $traceId);
        }
    }

    public static function newTraceId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return bin2hex($bytes);
    }

    public static function newSpanId(): string
    {
        do {
            $id = bin2hex(random_bytes(8));
        } while ($id === '0000000000000000');

        return $id;
    }

    public static function isTraceId(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9a-f]{32}\z/', $value) === 1
            && $value !== str_repeat('0', 32);
    }

    public static function isSpanId(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9a-f]{16}\z/', $value) === 1
            && $value !== str_repeat('0', 16);
    }

    /** @return array{trace_id: string, span_id: string}|null */
    public static function parseTraceparent(mixed $header): ?array
    {
        if (! is_string($header)) {
            return null;
        }

        if (! preg_match('/\A([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?\z/', trim($header), $parts)) {
            return null;
        }

        if ($parts[1] === 'ff' || ($parts[1] === '00' && isset($parts[5]))) {
            return null;
        }

        if (! self::isTraceId($parts[2]) || ! self::isSpanId($parts[3])) {
            return null;
        }

        return ['trace_id' => $parts[2], 'span_id' => $parts[3]];
    }

    private static function state(): self
    {
        return app(self::class);
    }

    private static function key(string $kind, object $subject): string
    {
        if ($subject instanceof ClientRequest) {
            $subject = $subject->toPsrRequest();
        }

        return $kind.':'.spl_object_hash($subject);
    }

    private static function currentTraceId(): ?string
    {
        $state = self::state();
        $frame = $state->emitting ?? $state->top();

        if ($frame !== null) {
            return $frame['trace_id'];
        }

        $value = Context::get(self::CONTEXT_KEY);

        return self::isTraceId($value) ? $value : null;
    }

    private static function ensureTraceId(): string
    {
        $traceId = self::currentTraceId();

        if ($traceId === null) {
            $traceId = self::newTraceId();
            Context::add(self::CONTEXT_KEY, $traceId);
        }

        return $traceId;
    }

    private static function emitAs(?string $key, Closure $emit): mixed
    {
        $state = self::state();
        $saved = $state->emitting;
        $state->emitting = $key === null ? null : $state->find($key);

        try {
            return $emit();
        } finally {
            $state->emitting = $saved;
        }
    }

    private static function end(string $key): void
    {
        $state = self::state();

        if (isset($state->leaves[$key])) {
            unset($state->leaves[$key]);

            return;
        }

        foreach ($state->stack as $index => $frame) {
            if ($frame['key'] === $key) {
                $state->stack = array_slice($state->stack, 0, $index);
                self::restore($frame['previous']);

                return;
            }
        }
    }

    private static function pullParent(): ?string
    {
        $parent = Context::getHidden(self::PARENT_KEY);
        Context::forgetHidden(self::PARENT_KEY);

        return self::isSpanId($parent) ? $parent : null;
    }

    private static function restore(mixed $previous): void
    {
        if ($previous === null) {
            Context::forget(self::CONTEXT_KEY);
        } else {
            Context::add(self::CONTEXT_KEY, $previous);
        }
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, mixed>
     */
    private static function capped(array $items): array
    {
        return count($items) > self::MAX_PENDING
            ? array_slice($items, -self::MAX_PENDING, null, true)
            : $items;
    }

    private static function accepts(string $format): bool
    {
        $accept = config('observability-log.trace.accept', []);

        return is_array($accept) && in_array($format, $accept, true);
    }

    private static function hostMatches(UriInterface $uri): bool
    {
        $hosts = config('observability-log.trace.propagate_to', []);
        $host = strtolower($uri->getHost());

        if (! is_array($hosts) || $host === '') {
            return false;
        }

        $port = $uri->getPort() ?? (strtolower($uri->getScheme()) === 'http' ? 80 : 443);

        foreach ($hosts as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            [$pattern, $patternPort] = self::hostPattern($entry);

            if ($pattern === '' || ($patternPort !== null && $patternPort !== $port)) {
                continue;
            }

            if (str_starts_with($pattern, '*.')) {
                if (str_ends_with($host, substr($pattern, 1))) {
                    return true;
                }
            } elseif ($pattern === $host) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: ?int} */
    private static function hostPattern(string $entry): array
    {
        $entry = strtolower(trim($entry));
        $entry = (string) preg_replace('#\A[a-z][a-z0-9+.-]*://#', '', $entry);
        $entry = explode('/', $entry, 2)[0];

        if (preg_match('/\A(.+):(\d+)\z/', $entry, $parts)) {
            return [$parts[1], (int) $parts[2]];
        }

        return [$entry, null];
    }

    private static function formatTraceparent(string $traceId, string $spanId): string
    {
        return '00-'.$traceId.'-'.$spanId.'-01';
    }

    private static function now(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s.v\Z');
    }

    private function push(string $key, string $kind, string $traceId, ?string $parentSpanId): void
    {
        $this->removeKey($key);

        $this->stack[] = [
            'key' => $key,
            'kind' => $kind,
            'trace_id' => $traceId,
            'span_id' => self::newSpanId(),
            'parent_span_id' => $parentSpanId,
            'started_at' => self::now(),
            'previous' => Context::get(self::CONTEXT_KEY),
            'finished' => false,
        ];

        Context::add(self::CONTEXT_KEY, $traceId);
    }

    /** @return array{key: string, kind: string, trace_id: string, span_id: string, parent_span_id: ?string, started_at: string, previous: mixed, finished: bool}|null */
    private function top(): ?array
    {
        return $this->stack === [] ? null : $this->stack[array_key_last($this->stack)];
    }

    /** @return array{key: string, kind: string, trace_id: string, span_id: string, parent_span_id: ?string, started_at: string, previous: mixed, finished: bool}|null */
    private function find(string $key): ?array
    {
        if (isset($this->leaves[$key])) {
            return $this->leaves[$key];
        }

        foreach ($this->stack as $frame) {
            if ($frame['key'] === $key) {
                return $frame;
            }
        }

        return null;
    }

    private function removeKey(string $key): void
    {
        foreach ($this->stack as $index => $frame) {
            if ($frame['key'] === $key) {
                $this->stack = array_slice($this->stack, 0, $index);

                return;
            }
        }
    }

    private function truncateAtKind(string $kind): mixed
    {
        foreach ($this->stack as $index => $frame) {
            if ($frame['kind'] === $kind) {
                $this->stack = array_slice($this->stack, 0, $index);

                return $frame['previous'];
            }
        }

        return false;
    }

    private function discardFinishedRequest(): mixed
    {
        foreach ($this->stack as $index => $frame) {
            if ($frame['kind'] === 'request' && $frame['finished']) {
                $this->stack = array_slice($this->stack, 0, $index);

                return $frame['previous'];
            }
        }

        return false;
    }

    private function leaveFinishedRequest(): void
    {
        $previous = $this->discardFinishedRequest();

        if ($previous !== false) {
            self::restore($previous);
        }
    }
}
