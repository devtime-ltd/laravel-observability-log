<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support\Presets;

class Standard
{
    /** @var list<string> */
    public const MEASUREMENTS = ['duration_ms', 'memory_peak_mb', 'db_query_count', 'db_query_total_ms', 'db_slow_queries'];

    /** @var list<string> */
    public const TRACE = ['trace', 'trace.file', 'trace.line', 'trace.function', 'trace.class', 'trace.type', 'trace.truncated'];

    /** @var list<string> */
    public const NESTED_EXCEPTION = ['exception.class', 'exception.message', 'exception.file', 'exception.line', 'exception.code'];

    /** @var list<string> */
    public const DEVICE = ['platform', 'app_version', 'app_build', 'update_id', 'os_version', 'device_model', 'screen', 'entry_id', 'occurred_at'];

    /** @var list<string> */
    public const CLIENT = ['kind', 'page_id', 'host', 'referrer', 'viewport', 'user_agent', 'ip', ...self::DEVICE];

    /** @var array<string, list<string>> */
    public const EXCLUDED = [
        'http.request' => ['url', 'path', 'headers', 'route_params'],
        'error.exception' => ['url', 'headers', 'exception_context', 'previous.context', 'trace.args'],
        'http.outgoing' => ['url', 'path', 'headers'],
        'client.error' => ['url', 'path'],
        'client.vital' => ['url', 'path'],
        'client.action' => ['url', 'path'],
        'client.pageview' => ['url', 'path'],
    ];

    /**
     * @return array<string, list<string>>
     */
    public static function emitted(): array
    {
        $lists = self::lists();

        foreach (self::EXCLUDED as $kind => $fields) {
            $lists[$kind] = array_merge($lists[$kind], $fields);
        }

        return $lists;
    }

    /**
     * @return array<string, list<string>>
     */
    public static function lists(): array
    {
        return [
            'http.request' => [
                'method', 'scheme', 'host', 'route', 'route_pattern', 'status', 'content_type',
                'response_size', 'user_id', 'ip', 'user_agent', 'referer', 'redirect_to', 'query_string', 'action',
                ...self::MEASUREMENTS,
            ],
            'error.exception' => [
                'class', 'message', 'file', 'line', 'code', 'fingerprint', ...self::TRACE, 'previous.class', 'previous.message',
                'method', 'route', 'user_id', 'ip', 'command',
            ],
            'job.queued' => ['class', 'queue', 'connection', 'job_id', 'payload_size', 'delay'],
            'job.attempt' => [
                'class', 'queue', 'connection', 'job_id', 'attempt', 'max_tries', 'status',
                ...self::NESTED_EXCEPTION, ...self::MEASUREMENTS,
            ],
            'console.command' => ['command', 'exit_code', 'status', ...self::MEASUREMENTS],
            'schedule.task' => [
                'task', 'expression', 'status', 'run_in_background', 'timezone',
                ...self::NESTED_EXCEPTION, ...self::MEASUREMENTS,
            ],
            'http.outgoing' => [
                'method', 'host', 'query_string', 'status', 'response_size', 'duration_ms',
                ...self::NESTED_EXCEPTION,
            ],
            'client.error' => [...self::CLIENT, 'error_message', 'error_type', 'source', 'line', 'col', 'stack', 'handled', 'source_mapped', 'error_class', 'fingerprint'],
            'client.vital' => [...self::CLIENT, 'vital', 'value', 'rating'],
            'client.action' => [...self::CLIENT, 'action', 'props'],
            'client.pageview' => [...self::CLIENT, 'from', 'to', 'nav_type'],
        ];
    }
}
