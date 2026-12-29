<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests\Support;

use DevtimeLtd\LaravelObservabilityLog\Export\Spool;

trait ExportSpoolFiles
{
    public string $spoolDirectory;

    public string|false $previousErrorLog;

    public function startSpool(): void
    {
        $this->spoolDirectory = sys_get_temp_dir().'/export-spool-'.bin2hex(random_bytes(6));
        $this->previousErrorLog = ini_set('error_log', tempnam(sys_get_temp_dir(), 'export-warnings'));
        mkdir($this->spoolDirectory);
    }

    public function endSpool(): void
    {
        foreach (array_diff(scandir($this->spoolDirectory), ['.', '..']) as $file) {
            unlink($this->spoolDirectory.'/'.$file);
        }

        rmdir($this->spoolDirectory);
        unlink(ini_get('error_log'));
        ini_set('error_log', $this->previousErrorLog);
    }

    public function spool(int $maxBytes = 1024 * 1024): Spool
    {
        return new Spool($this->spoolDirectory, 'export', $maxBytes);
    }

    /** One entry holding one line for each message. */
    public static function entry(string ...$messages): string
    {
        return json_encode(['resource' => ['attributes' => []], 'scopeLogs' => [['logRecords' => array_map(
            static fn (string $message) => ['timeUnixNano' => '1', 'body' => ['stringValue' => $message]],
            $messages,
        )]]]);
    }

    /** The line a spool file holds for such an entry. */
    public static function line(string ...$messages): string
    {
        return rtrim(Spool::encode(self::entry(...$messages), count($messages)), "\n");
    }

    /** @return list<string> */
    public function spoolFiles(): array
    {
        return array_map(basename(...), glob($this->spoolDirectory.'/*'));
    }

    public function warnings(): string
    {
        return file_get_contents(ini_get('error_log'));
    }
}
