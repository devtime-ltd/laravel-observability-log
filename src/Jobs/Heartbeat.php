<?php

namespace DevtimeLtd\LaravelObservabilityLog\Jobs;

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

class Heartbeat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public float $dispatchedAt) {}

    public function handle(): void
    {
        ObservabilityLog::emit(ObservabilityLog::queueHeartbeatMessage(), [
            'wait_ms' => max(0, (int) round((microtime(true) - $this->dispatchedAt) * 1000)),
        ]);
    }
}
