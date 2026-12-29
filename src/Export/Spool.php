<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use InvalidArgumentException;
use Throwable;

class Spool
{
    private const EXTENSION = '.ndjson';

    private const CLAIMED = '.shipping';

    private const MAX_REOPENS = 100;

    public readonly string $live;

    /**
     * @param  string  $name  must be unlike any other channel's, or their lines are sent to each other's endpoints
     */
    public function __construct(
        public readonly string $directory,
        private readonly string $name,
        public readonly int $maxBytes = Settings::SPOOL_MAX_BYTES,
        private readonly int $fileMode = Settings::SPOOL_FILE_MODE,
    ) {
        $this->live = $this->path(self::EXTENSION);
    }

    /**
     * @param  array<string, mixed>  $channel  the channel's own configuration
     */
    public static function forChannel(array $channel, Settings $settings): self
    {
        $name = Settings::channelName($channel);

        if ($name === null) {
            throw new InvalidArgumentException('The "spool" export transport needs a channel listed in config/logging.php, because its lines are kept under the channel\'s name.');
        }

        return new self($settings->spoolPath, $name, $settings->spoolMaxBytes, $settings->spoolFileMode);
    }

    /**
     * Never throws. What cannot be written is dropped with a warning.
     *
     * @param  list<string>  $entries  encoded resourceLogs entries
     * @param  list<int>  $counts  the lines each one holds
     */
    public function append(array $entries, array $counts): void
    {
        if ($entries === []) {
            return;
        }

        try {
            $problem = $this->write(implode('', array_map(self::encode(...), $entries, $counts)));
        } catch (Throwable $e) {
            $problem = 'writing failed with '.$e::class;
        }

        if ($problem !== null) {
            Warnings::once("{$this->live} {$problem}", sprintf('Export spool %s: %d lines were dropped, because %s.', $this->live, array_sum($counts), $problem));
        }
    }

    /**
     * One line of a spool file: how many log lines the entry holds, its length and the entry.
     */
    public static function encode(string $entry, int $count): string
    {
        return "{$count} ".strlen($entry)." {$entry}\n";
    }

    /**
     * @return array{string, int}|null the entry and the lines it holds, or null when it is not whole
     */
    public static function decode(string $line): ?array
    {
        $line = rtrim($line, "\r\n");

        if (preg_match('/\A(\d+) (\d+) (?=\{)/', $line, $match) !== 1) {
            return null;
        }

        $entry = substr($line, strlen($match[0]));

        return (int) $match[1] > 0 && strlen($entry) === (int) $match[2] ? [$entry, (int) $match[1]] : null;
    }

    /**
     * Creates a file of the spool with the spool's mode. One that exists keeps its own.
     *
     * @return bool whether it was created
     */
    public function create(string $path): bool
    {
        clearstatcache(true, $path);
        $handle = file_exists($path) ? false : @fopen($path, 'x');

        if ($handle === false) {
            return false;
        }

        @chmod($path, $this->fileMode);

        return fclose($handle);
    }

    /**
     * Moves the live file aside, so that writers start a new one.
     */
    public function claim(): void
    {
        if (is_file($this->live)) {
            @rename($this->live, $this->live.'.'.uniqid().self::CLAIMED);
        }
    }

    /**
     * @return list<string> paths, oldest first
     */
    public function claimed(): array
    {
        return $this->files(self::CLAIMED);
    }

    /**
     * @return list<string> paths of this spool's files that end in the suffix, in name order
     */
    public function files(string $suffix): array
    {
        $names = is_dir($this->directory) ? (@scandir($this->directory) ?: []) : [];
        $prefix = basename($this->live).'.';
        $names = array_filter($names, static fn (string $name) => str_starts_with($name, $prefix) && str_ends_with($name, $suffix));

        return array_values(array_map(fn (string $name) => dirname($this->live).'/'.$name, $names));
    }

    public function lockPath(): string
    {
        return $this->path('.lock', '.');
    }

    /**
     * @return resource|false
     */
    protected function open()
    {
        for ($attempt = 0; $attempt < self::MAX_REOPENS; $attempt++) {
            $handle = @fopen($this->live, 'r+');

            if ($handle !== false) {
                return $handle;
            }

            $this->create($this->live);
        }

        return false;
    }

    /**
     * @return string|null why nothing was written, or null when it was
     */
    private function write(string $text): ?string
    {
        if (! is_dir($this->directory) && ! $this->createDirectory()) {
            return 'the directory cannot be created';
        }

        $handle = $this->openLocked();

        if ($handle === null) {
            return 'the file cannot be opened and locked';
        }

        try {
            $size = fstat($handle)['size'];

            if ($size + strlen($text) > $this->maxBytes) {
                return sprintf('the spool is at its limit of %d bytes. Check that observability-log:export-daemon is running', $this->maxBytes);
            }

            if ($size > 0 && fseek($handle, -1, SEEK_END) === 0 && fread($handle, 1) !== "\n") {
                $text = "\n".$text;
            }

            fseek($handle, 0, SEEK_END);

            if (@fwrite($handle, $text) !== strlen($text)) {
                ftruncate($handle, $size);

                return 'the file cannot be written';
            }

            return null;
        } finally {
            fclose($handle);
        }
    }

    private function createDirectory(): bool
    {
        $mode = $this->fileMode | ($this->fileMode & 0444) >> 2;

        if (@mkdir($this->directory, $mode, true)) {
            @chmod($this->directory, $mode);

            return true;
        }

        return is_dir($this->directory);
    }

    /**
     * The live file, locked. A file claimed between the open and the lock is let go and the new one opened.
     *
     * @return resource|null
     */
    private function openLocked()
    {
        for ($attempt = 0; $attempt < self::MAX_REOPENS; $attempt++) {
            $handle = $this->open();

            if ($handle === false) {
                return null;
            }

            if (flock($handle, LOCK_EX) && $this->isLive($handle)) {
                return $handle;
            }

            fclose($handle);
        }

        return null;
    }

    /**
     * @param  resource  $handle
     */
    private function isLive($handle): bool
    {
        clearstatcache(true, $this->live);
        $live = @stat($this->live);
        $held = fstat($handle);

        return $live !== false && $live['ino'] === $held['ino'] && $live['dev'] === $held['dev'];
    }

    private function path(string $extension, string $before = ''): string
    {
        return rtrim($this->directory, '/').'/'.$before.str_replace('.', '%2E', rawurlencode($this->name)).$extension;
    }
}
