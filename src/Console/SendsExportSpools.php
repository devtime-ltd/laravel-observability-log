<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Pass;
use DevtimeLtd\LaravelObservabilityLog\Export\Settings;
use DevtimeLtd\LaravelObservabilityLog\Export\Spool;
use DevtimeLtd\LaravelObservabilityLog\Export\SpoolShipper;
use InvalidArgumentException;
use Symfony\Component\Console\Formatter\OutputFormatter;

trait SendsExportSpools
{
    /**
     * @return array<string, SpoolShipper>|null keyed by channel; null when a channel cannot be used, once the reason is printed
     */
    protected function shippers(): ?array
    {
        $shippers = [];
        $spools = [];

        try {
            foreach ($this->spoolChannels() as $name => $settings) {
                $spool = Spool::forChannel(config('logging.channels')[$name], $settings);

                if (in_array($spool->live, $spools, true)) {
                    continue;
                }

                $spools[] = $spool->live;
                $shippers[$name] = new SpoolShipper(
                    $spool,
                    $this->client($settings, $settings->timeout),
                    $settings->maxRecords,
                    $settings->maxRequestBytes,
                    ExportHandler::hostOf($settings->endpoint),
                );
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return null;
        }

        return $shippers;
    }

    /**
     * The channel named in the command, or every one that uses the spool.
     *
     * @return array<string, Settings>
     */
    protected function spoolChannels(): array
    {
        $named = $this->argument('channel');
        $channels = $named === null ? $this->exportChannels() : [$named => $this->exportChannel($named)];
        $spooled = array_filter($channels, static fn (Settings $settings) => $settings->transport === 'spool');

        if ($named !== null && $spooled === []) {
            throw new InvalidArgumentException("The log channel [{$named}] does not use the spool transport.");
        }

        return $spooled;
    }

    /**
     * @return array<string, Settings>
     */
    protected function exportChannels(): array
    {
        $channels = array_filter(
            (array) config('logging.channels'),
            static fn (mixed $channel) => is_array($channel) && ($channel['driver'] ?? null) === ExportHandler::DRIVER,
        );

        return array_combine(
            array_keys($channels),
            array_map(fn (int|string $name) => $this->exportChannel((string) $name), array_keys($channels)),
        );
    }

    protected function exportChannel(string $name): Settings
    {
        $channel = ((array) config('logging.channels'))[$name] ?? null;

        if (! is_array($channel) || ($channel['driver'] ?? null) !== ExportHandler::DRIVER) {
            throw new InvalidArgumentException(sprintf('There is no log channel [%s] that uses the "%s" driver.', $name, ExportHandler::DRIVER));
        }

        $settings = Settings::resolve($channel);

        if ($settings->endpoint === null) {
            throw new InvalidArgumentException("The log channel [{$name}] has no export endpoint.");
        }

        if (! Client::accepts($settings->endpoint)) {
            throw new InvalidArgumentException("The export endpoint of the log channel [{$name}] must begin with https:// or http://.");
        }

        return $settings;
    }

    protected function client(Settings $settings, int $timeout): Client
    {
        return new Client($settings->endpoint, $settings->headers, $settings->compression, $timeout);
    }

    protected function report(string $name, Pass $pass, string $next): void
    {
        $done = array_filter([
            'sent' => $pass->sent,
            'rejected' => $pass->rejected,
            'files dropped' => $pass->evicted,
        ]);

        if ($done !== []) {
            $this->line(OutputFormatter::escape("[{$name}] ".implode(', ', array_map(
                static fn (string $what, int $count) => "{$what}: {$count}",
                array_keys($done),
                $done,
            ))));
        }

        if ($pass->kept !== null) {
            $this->warn(OutputFormatter::escape("[{$name}] lines kept after {$pass->kept->summary()}; {$next}"));
        }
    }
}
