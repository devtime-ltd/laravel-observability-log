<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use Illuminate\Console\Command;

class TestAlertCommand extends Command
{
    protected $signature = 'observability-log:test-alert';

    protected $description = 'Write the alert.test alert, to check a monitor end to end';

    public function handle(): int
    {
        $channels = ObservabilityLog::channels();

        if ($channels === []) {
            $this->error('No observability log channel is configured, so no alert was written.');

            return self::FAILURE;
        }

        ObservabilityLog::alert(ObservabilityLog::TEST_ALERT);

        $this->info(sprintf(
            'Wrote %s to the %s %s.',
            ObservabilityLog::TEST_ALERT,
            count($channels) === 1 ? 'channel' : 'channels',
            implode(', ', $channels),
        ));

        return self::SUCCESS;
    }
}
