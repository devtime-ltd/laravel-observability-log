<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests\Trace;

use DevtimeLtd\LaravelObservabilityLog\Support\TraceContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Context;

class TraceProbeJob implements ShouldQueue
{
    use Queueable;

    /** @var list<array<string, mixed>> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = [
            'trace_id' => TraceContext::traceId(),
            'span_id' => TraceContext::spanId(),
        ];

        Context::add('added_by_job', true);
    }
}
