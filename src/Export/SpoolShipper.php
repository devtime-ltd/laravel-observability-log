<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use Throwable;

class SpoolShipper
{
    private const PROGRESS = '.offset';

    private const PROGRESS_DRAFT = '.offset.tmp';

    /** Bytes for the numbers before an entry and the end of its line. */
    private const PREFIX_ROOM = 64;

    private const READ_BYTES = 65536;

    private bool $stopping = false;

    /**
     * @param  string  $destination  names the endpoint in warnings
     */
    public function __construct(
        private readonly Spool $spool,
        private readonly Client $client,
        private readonly int $maxRecords = Settings::MAX_RECORDS,
        private readonly int $maxRequestBytes = Settings::MAX_REQUEST_BYTES,
        private readonly string $destination = 'the endpoint',
    ) {}

    /**
     * Ends the pass after the batch in flight.
     */
    public function stop(): void
    {
        $this->stopping = true;
    }

    public function ship(): Pass
    {
        $pass = new Pass;

        if ($this->stopping || ! is_dir($this->spool->directory)) {
            return $pass;
        }

        $this->spool->create($this->spool->lockPath());
        $lock = @fopen($this->spool->lockPath(), 'c');

        if ($lock === false) {
            $this->warnOnce('lock', 'nothing was sent, because the spool directory cannot be written.');

            return $pass;
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                $this->warnOnce('busy', 'another process is sending this spool, so this one left it alone.');

                return $pass;
            }

            $this->shipClaimed($pass);
        } finally {
            fclose($lock);
        }

        return $pass;
    }

    private function shipClaimed(Pass $pass): void
    {
        $this->spool->claim();
        $this->evict($pass);
        $this->removeStrayProgress();

        foreach ($this->spool->claimed() as $file) {
            if ($this->stopping || $pass->kept !== null) {
                return;
            }

            if ($this->shipFile($file, $pass)) {
                $this->delete($file);
            }
        }
    }

    /**
     * @return bool whether the file is finished with
     */
    private function shipFile(string $file, Pass $pass): bool
    {
        $handle = @fopen($file, 'r');

        if ($handle === false) {
            $this->warnOnce('unreadable', 'a spool file was left alone, because it cannot be read.');

            return false;
        }

        try {
            // Waits for a writer that locked the file before it was claimed.
            if (! flock($handle, LOCK_EX)) {
                return false;
            }

            flock($handle, LOCK_UN);

            return $this->shipLines($file, $handle, $pass);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     */
    private function shipLines(string $file, $handle, Pass $pass): bool
    {
        $end = $this->progress($file, fstat($handle)['size']);
        fseek($handle, $end);

        $entries = [];
        $records = 0;
        $bytes = 0;

        do {
            $line = $this->readLine($handle);
            [$entry, $count] = $line === false || $line === '' ? ['', 0] : (Spool::decode($line) ?? [null, 0]);
            $isLast = $line === false;
            unset($line);

            $isFull = $records + $count > $this->maxRecords
                || strlen(ExportHandler::REQUEST_START.ExportHandler::REQUEST_END) + $bytes + count($entries) + strlen((string) $entry) > $this->maxRequestBytes;

            if ($entries !== [] && ($isLast || ($count > 0 && $isFull))) {
                if ($this->stopping || ! $this->send($entries, $records, $pass)) {
                    return false;
                }

                $this->saveProgress($file, $end);
                $entries = [];
                $records = 0;
                $bytes = 0;

                if ($this->stopping && ! $isLast) {
                    return false;
                }
            }

            if ($count > 0) {
                $entries[] = $entry;
                $records += $count;
                $bytes += strlen($entry);
            } elseif ($entry === null) {
                $this->warnOnce('corrupt', 'a spool entry was skipped, because it is not complete.');
            }

            $end = ftell($handle);
        } while (! $isLast);

        return true;
    }

    /**
     * @param  resource  $handle
     * @return string|false the next line without its end, '' for one that is blank or too long, or false when there are no more
     */
    private function readLine($handle): string|false
    {
        $limit = max($this->maxRequestBytes, Settings::MAX_REQUEST_BYTES);
        $line = false;
        $isTooLong = false;

        while (($part = fgets($handle, self::READ_BYTES)) !== false) {
            $line = $isTooLong ? '' : $line.$part;
            $isTooLong = $isTooLong || strlen($line) > $limit + self::PREFIX_ROOM;

            if (str_ends_with($part, "\n")) {
                break;
            }
        }

        if ($isTooLong) {
            $this->warnOnce('oversized', "a spool entry was skipped, because it is over the limit of {$limit} bytes.");

            return '';
        }

        return $line === false ? false : rtrim($line, "\r\n");
    }

    /**
     * @param  list<string>  $entries
     * @return bool whether the batch is finished with
     */
    private function send(array $entries, int $records, Pass $pass): bool
    {
        try {
            $reply = $this->client->send(ExportHandler::REQUEST_START.implode(',', $entries).ExportHandler::REQUEST_END);
        } catch (Throwable $e) {
            $reply = new Reply(Reply::RETRY, message: $e::class);
        }

        if ($reply->shouldRetry() || $reply->shouldHold()) {
            $pass->kept = $reply;

            return false;
        }

        if ($reply->isFinal()) {
            $pass->rejected += $records;
            $this->warn(sprintf('%d lines were dropped, because the reply was %s.', $records, $reply->summary()));

            return true;
        }

        $rejected = min($reply->rejected, $records);
        $pass->batches++;
        $pass->sent += $records - $rejected;
        $pass->rejected += $rejected;

        if ($rejected > 0) {
            $this->warn(sprintf('%d of %d lines were rejected. The reply was %s.', $rejected, $records, $reply->summary()));
        } elseif ($reply->message !== null) {
            $this->warnOnce('message', sprintf('the lines were accepted with a warning. The reply was %s.', $reply->summary()));
        }

        return true;
    }

    private function evict(Pass $pass): void
    {
        $files = $this->spool->claimed();
        $sizes = array_map(static fn (string $file) => (int) @filesize($file), $files);
        $total = array_sum($sizes);

        foreach ($files as $index => $file) {
            if ($total <= $this->spool->maxBytes) {
                break;
            }

            $this->delete($file);
            $total -= $sizes[$index];
            $pass->evicted++;
        }

        if ($pass->evicted > 0) {
            $this->warn(sprintf('the oldest spool files were dropped (%d), because the spool was over its limit of %d bytes.', $pass->evicted, $this->spool->maxBytes));
        }
    }

    private function progress(string $file, int $size): int
    {
        $saved = trim((string) @file_get_contents($file.self::PROGRESS));

        return ctype_digit($saved) && (int) $saved <= $size ? (int) $saved : 0;
    }

    private function saveProgress(string $file, int $offset): void
    {
        $this->spool->create($file.self::PROGRESS_DRAFT);

        if (@file_put_contents($file.self::PROGRESS_DRAFT, (string) $offset) !== false) {
            @rename($file.self::PROGRESS_DRAFT, $file.self::PROGRESS);
        }
    }

    private function removeStrayProgress(): void
    {
        foreach ([self::PROGRESS, self::PROGRESS_DRAFT] as $suffix) {
            foreach ($this->spool->files($suffix) as $progress) {
                if (! file_exists(substr($progress, 0, -strlen($suffix)))) {
                    @unlink($progress);
                }
            }
        }
    }

    private function delete(string $file): void
    {
        @unlink($file);
        @unlink($file.self::PROGRESS);
    }

    private function warn(string $message): void
    {
        Warnings::write(sprintf('Export to %s: %s', $this->destination, $message));
    }

    private function warnOnce(string $cause, string $message): void
    {
        Warnings::once("{$this->spool->live} {$cause}", sprintf('Export to %s: %s', $this->destination, $message));
    }
}
