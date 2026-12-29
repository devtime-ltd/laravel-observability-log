<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DateTimeImmutable;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\LogRecordEncoder;
use DevtimeLtd\LaravelObservabilityLog\Export\ResourceAttributes;
use DevtimeLtd\LaravelObservabilityLog\Export\Settings;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldListProcessor;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\Console\Formatter\OutputFormatter;

class ExportCheckCommand extends Command
{
    use SendsExportSpools;

    public const LINE = 'observability.check';

    protected $signature = 'observability-log:export-check
                            {channel? : The export channel to check, with either transport, instead of every one that uses the spool}';

    protected $description = 'Send one line straight to the export endpoint and print the reply';

    public function handle(): int
    {
        try {
            $named = $this->argument('channel');
            $channels = $named === null ? $this->spoolChannels() : [$named => $this->exportChannel($named)];
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($channels === []) {
            $this->error('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport. Name a channel to check one that uses http.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($channels as $name => $settings) {
            $timeout = $settings->transport === 'spool' ? $settings->timeout : $settings->inlineTimeout;
            $reply = $this->client($settings, $timeout)->send(self::request($settings));
            $accepted = $reply->isAccepted() && $reply->rejected === 0 && $reply->isJsonObject;
            $failed = $failed || ! $accepted;

            $this->line(OutputFormatter::escape(sprintf(
                '[%s] %s: %s, %s%s',
                $name,
                ExportHandler::hostOf($settings->endpoint),
                $accepted ? 'accepted' : 'not accepted',
                $reply->summary(),
                $reply->isJsonObject ? '' : ', and the reply is not a JSON object',
            )), $accepted ? 'info' : 'error');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private static function request(Settings $settings): string
    {
        $record = (new FieldListProcessor)(new LogRecord(new DateTimeImmutable, 'observability', Level::Info, self::LINE));
        $resource = (new ResourceAttributes($settings->resourceAttributes))->for($record->message, $record->context + $record->extra);

        return ExportHandler::REQUEST_START
            .json_encode(LogRecordEncoder::resourceLogs($resource, [LogRecordEncoder::record($record)], ! Naming::otel()), ExportHandler::JSON)
            .ExportHandler::REQUEST_END;
    }
}
