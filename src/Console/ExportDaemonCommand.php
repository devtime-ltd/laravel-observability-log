<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\Export\Backoff;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use Illuminate\Console\Command;

class ExportDaemonCommand extends Command
{
    use SendsExportSpools;

    protected $signature = 'observability-log:export-daemon
                            {channel? : The log channel to send for, instead of every export channel that uses the spool}
                            {--interval=5 : Seconds between passes}';

    protected $description = 'Keep sending the lines written to the export spool';

    protected bool $stopping = false;

    public function handle(): int
    {
        $shippers = $this->shippers();

        if ($shippers === null) {
            return self::FAILURE;
        }

        if ($shippers === []) {
            $this->error('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport.');

            return self::FAILURE;
        }

        $this->trap(static fn () => [SIGTERM, SIGINT], function () use ($shippers): void {
            $this->stopping = true;

            foreach ($shippers as $shipper) {
                $shipper->stop();
            }
        });

        $interval = max(1, (int) $this->option('interval'));
        $backoffs = array_map(static fn () => new Backoff($interval), $shippers);
        $due = array_map(static fn () => 0.0, $shippers);

        while (! $this->stopping) {
            foreach ($shippers as $name => $shipper) {
                if ($this->stopping || $due[$name] > $this->now()) {
                    continue;
                }

                $pass = $shipper->ship();
                $wait = $backoffs[$name]->after($pass);
                $due[$name] = $this->now() + $wait;
                $this->report($name, $pass, "trying again in {$wait} seconds.");
            }

            $this->pause(min($due) - $this->now());
        }

        return self::SUCCESS;
    }

    protected function now(): float
    {
        return hrtime(true) / 1e9;
    }

    protected function pause(float $seconds): void
    {
        for ($until = $this->now() + $seconds; ! $this->stopping && ($left = $until - $this->now()) > 0;) {
            usleep((int) ceil(min(1, $left) * 1e6));
        }
    }
}
