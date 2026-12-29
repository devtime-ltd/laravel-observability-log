<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

/** A built lookup, searched on disk without being read into memory. */
class Lookup
{
    public const MAGIC = 'OLSMAP01';

    public const HEADER_BYTES = 28;

    private const SEGMENT_BYTES = 20;

    /**
     * @param  resource  $file
     */
    private function __construct(
        private $file,
        private readonly int $segments,
        private readonly int $index,
        private readonly int $sources,
        private readonly int $strings,
    ) {}

    /** Null when the file is missing, cut short or not a lookup. */
    public static function open(string $path): ?self
    {
        $file = is_file($path) ? @fopen($path, 'rb') : false;

        if ($file === false) {
            return null;
        }

        $header = (string) fread($file, self::HEADER_BYTES);

        if (strlen($header) !== self::HEADER_BYTES || ! str_starts_with($header, self::MAGIC)) {
            return null;
        }

        [$segments, $index, $sources, $strings, $bytes] = array_values(unpack('V5', $header, strlen(self::MAGIC)));

        if (fstat($file)['size'] !== self::HEADER_BYTES + $segments * self::SEGMENT_BYTES + $index * 4 + ($strings + 1) * 4 + $bytes) {
            return null;
        }

        return new self($file, $segments, $index, $sources, $strings);
    }

    public function isEmpty(): bool
    {
        return $this->segments === 0;
    }

    /**
     * Where a place in the built script came from. The name is given only when a token starts exactly there.
     *
     * @param  int  $line  from 1
     * @param  int  $column  from 1
     * @return array{source: string, line: int, column: int, name: string|null}|null
     */
    public function find(int $line, int $column): ?array
    {
        if ($line < 1 || $column < 1 || $line >= $this->index) {
            return null;
        }

        [$low, $end] = $this->integers($this->indexAt() + ($line - 1) * 4, 2);
        $found = null;
        $high = $end - 1;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $segment = $this->integers(self::HEADER_BYTES + $middle * self::SEGMENT_BYTES, 5);

            if ($segment[0] <= $column - 1) {
                $found = $segment;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        if ($found === null || $found[1] === 0) {
            return null;
        }

        $source = $this->string($found[1] - 1);

        if ($source === '') {
            return null;
        }

        $name = $found[4] !== 0 && $found[0] === $column - 1 ? $this->string($this->sources + $found[4] - 1) : '';

        return ['source' => $source, 'line' => $found[2] + 1, 'column' => $found[3] + 1, 'name' => $name === '' ? null : $name];
    }

    private function indexAt(): int
    {
        return self::HEADER_BYTES + $this->segments * self::SEGMENT_BYTES;
    }

    private function string(int $number): string
    {
        $table = $this->indexAt() + $this->index * 4;
        [$from, $to] = $this->integers($table + $number * 4, 2);

        return $to > $from ? $this->bytes($table + ($this->strings + 1) * 4 + $from, $to - $from) : '';
    }

    /** @return list<int> */
    private function integers(int $offset, int $count): array
    {
        return array_values(unpack('V'.$count, $this->bytes($offset, $count * 4)));
    }

    private function bytes(int $offset, int $length): string
    {
        $bytes = fseek($this->file, $offset) === 0 ? fread($this->file, $length) : false;

        if (! is_string($bytes) || strlen($bytes) !== $length) {
            throw new InvalidSourceMap;
        }

        return $bytes;
    }

    public function __destruct()
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }
}
