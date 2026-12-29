<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support\Presets;

class Strict
{
    /** @var list<string> */
    public const MEASUREMENTS = [
        'duration_ms', 'memory_peak_mb', 'db_query_count', 'db_query_total_ms',
        'db_slow_queries.duration_ms', 'db_slow_queries.connection', 'db_slow_queries.truncated',
    ];

    /** @var list<string> */
    public const NESTED_EXCEPTION = ['exception.class', 'exception.file', 'exception.line', 'exception.code'];

    /** @var list<string> */
    public const DEVICE = ['platform', 'app_version', 'app_build', 'update_id', 'os_version', 'entry_id', 'occurred_at'];

    /** @var list<string> */
    public const CLIENT = ['kind', 'page_id', 'host', 'viewport', ...self::DEVICE];

    /**
     * @return array<string, list<string>>
     */
    public static function lists(): array
    {
        return [
            'http.request' => [
                'method', 'scheme', 'host', 'route', 'route_pattern', 'status', 'response_size', 'action',
                ...self::MEASUREMENTS,
            ],
            'error.exception' => [
                'class', 'file', 'line', 'code', 'fingerprint', ...Standard::TRACE, 'previous.class', 'method', 'route', 'command',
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
            'http.outgoing' => ['method', 'host', 'status', 'response_size', 'duration_ms'],
            'client.error' => [...self::CLIENT, 'error_type', 'line', 'col', 'stack', 'handled', 'source_mapped', 'error_class', 'fingerprint'],
            'client.vital' => [...self::CLIENT, 'vital', 'value', 'rating'],
            'client.action' => [...self::CLIENT, 'action'],
            'client.pageview' => [...self::CLIENT, 'nav_type'],
        ];
    }
}
