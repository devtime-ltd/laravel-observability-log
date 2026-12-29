<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use Illuminate\Console\Command;

class ExportCommand extends Command
{
    use SendsExportSpools;

    protected $signature = 'observability-log:export
                            {channel? : The log channel to send for, instead of every export channel that uses the spool}';

    protected $description = 'Send the lines waiting in the export spool once';

    public function handle(): int
    {
        $shippers = $this->shippers();

        if ($shippers === null) {
            return self::FAILURE;
        }

        if ($shippers === []) {
            $this->warn('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport.');
        }

        foreach ($shippers as $name => $shipper) {
            $this->report($name, $shipper->ship(), 'the next run tries again.');
        }

        return self::SUCCESS;
    }
}
