<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldListProcessor;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Naming;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use InvalidArgumentException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;
use WeakMap;

class ExportHandler extends AbstractProcessingHandler implements GuardsItself
{
    public const DRIVER = 'observability-log';

    public const REQUEST_START = '{"resourceLogs":[';

    public const REQUEST_END = ']}';

    private const NO_LINES = '"logRecords":[]';

    public const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @var WeakMap<self, true>|null */
    private static ?WeakMap $handlers = null;

    private static bool $flushesAtShutdown = false;

    /** @var array<string, list<string>> encoded lines, keyed by the encoded entry they belong in */
    private array $lines = [];

    private int $count = 0;

    private int $bytes = 0;

    /** The process that wrote the lines held here. A fork inherits them, and its parent still sends them. */
    private ?int $process = null;

    private bool $destructed = false;

    /**
     * @param  string  $destination  names the endpoint in warnings
     */
    public function __construct(
        private readonly Client|Spool $transport,
        private readonly ResourceAttributes $resources = new ResourceAttributes,
        private readonly int $maxRecords = Settings::MAX_RECORDS,
        private readonly int $maxRequestBytes = Settings::MAX_REQUEST_BYTES,
        private readonly string $destination = 'the endpoint',
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);

        self::$handlers ??= new WeakMap;
        self::$handlers[$this] = true;

        if (! self::$flushesAtShutdown) {
            // PHP runs no destructors after a fatal error, but it does run shutdown functions.
            register_shutdown_function(self::flushAll(...));
            self::$flushesAtShutdown = true;
        }
    }

    /**
     * @param  array<string, mixed>  $channel  the channel's own configuration
     */
    public static function forChannel(array $channel): self
    {
        $settings = Settings::resolve($channel);

        if ($settings->endpoint === null) {
            throw new InvalidArgumentException('The "'.self::DRIVER.'" log driver has no endpoint. Set OBSERVABILITY_LOG_EXPORT_ENDPOINT, or "endpoint" on the channel.');
        }

        if (! Client::accepts($settings->endpoint)) {
            throw new InvalidArgumentException('The endpoint of the "'.self::DRIVER.'" log driver must begin with https:// or http://.');
        }

        return new self(
            $settings->transport === 'spool'
                ? Spool::forChannel($channel, $settings)
                : new Client($settings->endpoint, $settings->headers, $settings->compression, $settings->inlineTimeout),
            new ResourceAttributes($settings->resourceAttributes),
            $settings->maxRecords,
            $settings->maxRequestBytes,
            self::hostOf($settings->endpoint),
            $channel['level'] ?? Level::Debug,
            $channel['bubble'] ?? true,
        );
    }

    public static function flushAll(): void
    {
        $handlers = [];

        foreach (self::$handlers ?? [] as $handler => $true) {
            $handlers[] = $handler;
        }

        foreach ($handlers as $handler) {
            $handler->flush();
        }
    }

    public function handle(LogRecord $record): bool
    {
        if (! $this->isHandling($record)) {
            return false;
        }

        $this->write($this->processors === [] ? $record : $this->processRecord($record));

        return ! $this->bubble;
    }

    protected function write(LogRecord $record): void
    {
        try {
            $this->buffer((new FieldListProcessor)($record));
        } catch (ForbiddenField|UnlistedField $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->warn('encode:'.$e::class, sprintf('a line was dropped, because encoding it failed with %s.', $e::class));
        }

        if ($this->destructed) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->discardInherited();

        if ($this->lines === []) {
            return;
        }

        $entries = [];

        foreach ($this->lines as $entry => $lines) {
            $entries[] = str_replace(self::NO_LINES, '"logRecords":['.implode(',', $lines).']', $entry);
        }

        $count = $this->count;
        $counts = array_values(array_map(count(...), $this->lines));
        $this->empty();

        $this->transport instanceof Spool
            ? $this->transport->append($entries, $counts)
            : $this->sendOnceOrDrop($this->transport, self::REQUEST_START.implode(',', $entries).self::REQUEST_END, $count);
    }

    public function close(): void
    {
        $this->flush();

        parent::close();
    }

    public function __destruct()
    {
        $this->destructed = true;

        parent::__destruct();
    }

    private function discardInherited(): void
    {
        if ($this->process === getmypid()) {
            return;
        }

        $this->empty();
        $this->process = getmypid();

        if ($this->transport instanceof Client) {
            $this->transport->leaveConnection();
        }
    }

    private function empty(): void
    {
        $this->lines = [];
        $this->count = 0;
        $this->bytes = 0;
    }

    private function buffer(LogRecord $record): void
    {
        $this->discardInherited();

        $resource = $this->resources->for(
            $record->message,
            $record->context + $record->extra,
            FieldList::writingKind($record->message),
        );
        $entry = json_encode(LogRecordEncoder::resourceLogs($resource, [], ! Naming::otel()), self::JSON);
        $line = json_encode(LogRecordEncoder::record($record), self::JSON);

        if ($this->bytesWith($entry, $line, 0) > $this->maxRequestBytes) {
            $this->warn('oversized', sprintf('a line was dropped, because it is over the request limit of %d bytes.', $this->maxRequestBytes));

            return;
        }

        if ($this->bytesWith($entry, $line, $this->bytes) > $this->maxRequestBytes) {
            $this->flush();
        }

        $this->bytes = $this->bytesWith($entry, $line, $this->bytes);
        $this->lines[$entry][] = $line;
        $this->count++;

        if ($this->count >= $this->maxRecords) {
            $this->flush();
        }
    }

    private function bytesWith(string $entry, string $line, int $bytes): int
    {
        return match (true) {
            $bytes === 0 => strlen(self::REQUEST_START.self::REQUEST_END) + strlen($entry) + strlen($line),
            isset($this->lines[$entry]) => $bytes + strlen(',') + strlen($line),
            default => $bytes + strlen(',') + strlen($entry) + strlen($line),
        };
    }

    private function sendOnceOrDrop(Client $client, string $body, int $count): void
    {
        try {
            $reply = $client->send($body);
        } catch (Throwable $e) {
            $this->warn('send:'.$e::class, sprintf('%d lines were dropped, because sending failed with %s.', $count, $e::class));

            return;
        }

        $detail = $reply->message === null ? '' : ' ('.$reply->message.')';

        if (! $reply->isAccepted()) {
            $answer = $reply->status === null ? 'there was no reply' : 'the reply was HTTP '.$reply->status;
            $this->warn('reply:'.$reply->status, sprintf('%d lines were dropped, because %s%s.', $count, $answer, $detail));
        } elseif ($reply->rejected > 0) {
            $this->warn('rejected', sprintf('%d of %d lines were rejected%s.', $reply->rejected, $count, $detail));
        } elseif ($reply->message !== null) {
            $this->warn('message', sprintf('the lines were accepted with a warning%s.', $detail));
        }
    }

    private function warn(string $cause, string $message): void
    {
        Warnings::once($this->destination.' '.$cause, sprintf('Export to %s: %s', $this->destination, $message));
    }

    public static function hostOf(string $endpoint): string
    {
        $host = parse_url($endpoint, PHP_URL_HOST);
        $port = parse_url($endpoint, PHP_URL_PORT);

        return is_string($host) ? $host.(is_int($port) ? ':'.$port : '') : 'the endpoint';
    }
}
