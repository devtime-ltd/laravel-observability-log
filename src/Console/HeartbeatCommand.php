<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\Jobs\Heartbeat;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;

class HeartbeatCommand extends Command
{
    protected $signature = 'observability-log:heartbeat
                            {--queue : Also dispatch a job that writes the queue heartbeat}';

    protected $description = 'Write a heartbeat entry for a monitor that alerts when none arrives';

    public function handle(): int
    {
        ObservabilityLog::emit(ObservabilityLog::heartbeatMessage());

        if ($this->option('queue') && ObservabilityLog::channels() !== []) {
            Bus::dispatch(new Heartbeat(microtime(true)));
        }

        return self::SUCCESS;
    }
}
