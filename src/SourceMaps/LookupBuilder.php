<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use RuntimeException;

/** Writes the mappings of a version 3 source map as fixed-width records that Lookup can search on disk. */
class LookupBuilder
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    private const MAX_PATH = 500;

    /** What a path on the machine that built a script starts with, in any case, once it has lost its leading slash or dots. */
    private const MACHINE_FOLDERS = [...self::ACCOUNT_PARENTS, 'root', 'var', 'private', 'tmp', 'opt', 'mnt', 'srv', 'usr', 'workspace', 'builds', 'github', 'runner'];

    /** The folders that hold one named after each account. */
    private const ACCOUNT_PARENTS = ['users', 'home'];

    private const NAME = '/\A[\p{L}\p{N}_$#]{1,100}\z/u';

    /** @var resource */
    private $out;

    private string $buffer = '';

    /**
     * @param  resource  $out
     * @param  list<string>  $roots  what to take off the front of a source path
     */
    public function __construct($out, private readonly array $roots = [])
    {
        $this->out = $out;
    }

    /** A map that cannot be read is written as an empty lookup, so it is not parsed again. */
    public function build(string $json): bool
    {
        try {
            [$mappings, $sources, $names] = $this->parse($json);
            unset($json);

            $this->start();
            [$segments, $index] = $this->segments($mappings, count($sources), count($names));
        } catch (InvalidSourceMap) {
            $this->start();
            $this->finish(0, '', []);

            return false;
        }

        $this->finish($segments, $index, [...$sources, ...$names], count($sources));

        return true;
    }

    /**
     * @return array{0: string, 1: list<string>, 2: list<string>}
     */
    private function parse(string $json): array
    {
        $map = json_decode($json, true);
        unset($json);

        if (! is_array($map) || ($map['version'] ?? null) !== 3 || isset($map['sections'])
            || ! is_string($map['mappings'] ?? null) || ! is_array($map['sources'] ?? null)) {
            throw new InvalidSourceMap;
        }

        $root = is_string($map['sourceRoot'] ?? null) && $map['sourceRoot'] !== '' ? rtrim($map['sourceRoot'], '/').'/' : '';
        $names = is_array($map['names'] ?? null) ? $map['names'] : [];

        return [
            $map['mappings'],
            array_map(fn (mixed $source) => is_string($source) ? self::normalisePath((self::isAbsolute(self::decoded($source)) || str_starts_with(self::decoded($source), '@fs/') ? '' : $root).$source, $this->roots) : '', array_values($map['sources'])),
            array_map(static fn (mixed $name) => is_string($name) && preg_match(self::NAME, $name) === 1 ? $name : '', array_values($names)),
        ];
    }

    /**
     * A relative path, whole but for its leading dots, which only say where the map was. An absolute one names a place on the machine that built the script, so unless a root covers it only its end is kept.
     *
     * @param  list<string>  $roots
     */
    public static function normalisePath(string $path, array $roots = []): string
    {
        $path = self::canonical(self::decoded($path));
        $bare = self::canonical(preg_replace(['/\A(?:\.\.(?:\/|\z))+/', '/\A\/?@fs\//'], ['', '/'], $path) ?? '');
        $below = self::belowRoot($path, $bare, $roots);

        if ($below !== null && ! str_starts_with($below, '../')) {
            $path = $below;
        } elseif (self::isAbsolute($bare) || in_array(strtolower(explode('/', $bare)[0]), self::MACHINE_FOLDERS, true)) {
            $path = self::tail($bare);
        } else {
            $path = $bare;
        }

        $path = preg_replace_callback('/[\s:()\x00-\x1F\x7F]/', static fn (array $match) => rawurlencode($match[0]), $path) ?? '';

        return strlen($path) <= self::MAX_PATH && preg_match('//u', $path) === 1 ? $path : '';
    }

    /**
     * What follows the longest root that covers a path. A root that does not climb itself covers one that does, wherever the map was.
     *
     * @param  string  $bare  the path without the dots it climbs with
     * @param  list<string>  $roots
     */
    private static function belowRoot(string $path, string $bare, array $roots): ?string
    {
        $below = null;
        $longest = 0;

        foreach ($roots as $root) {
            $root = self::canonical(str_replace('\\', '/', $root));
            [$from, $start] = str_starts_with($root, '..') ? [$path, $root] : [ltrim($bare, '/'), ltrim($root, '/')];

            if ($start !== '' && strlen($start) > $longest && str_starts_with($from, $start.'/')) {
                $longest = strlen($start);
                $below = substr($from, $longest + 1);
            }
        }

        return $below;
    }

    private static function decoded(string $path): string
    {
        return str_replace('\\', '/', rawurldecode(preg_replace('/[?#].*\z/s', '', $path) ?? ''));
    }

    private static function isAbsolute(string $path): bool
    {
        return preg_match('/\A(?:[\/\\\\]|[a-z][a-z0-9+.-]*:)/i', $path) === 1;
    }

    /** The path without a scheme, host, or dots that lead nowhere. An absolute one starts with a slash or a drive letter. */
    private static function canonical(string $path): string
    {
        if (preg_match('/\Afile:\/*(.*)\z/is', $path, $match) === 1) {
            $path = '/'.$match[1];
        } elseif (preg_match('/\Awebpack[a-z-]*:\/\/[^\/]*\/*(?:\([^\/]*\)\/)?(.*)\z/is', $path, $match) === 1) {
            $path = $match[1];
        } elseif (preg_match('/\A[a-z][a-z0-9+.-]+:\/\/([^\/]*)\/?(.*)\z/is', $path, $match) === 1) {
            $path = ($match[1] === '' && ! str_starts_with($match[2], '.') ? '/' : '').$match[2];
        }

        $path = preg_replace('/\A\/+(?=[a-z]:\/)/i', '', $path) ?? '';
        $prefix = str_starts_with($path, '/') ? '/' : '';

        if (preg_match('/\A([a-z]:)\/(.*)\z/is', $path, $match) === 1) {
            [$prefix, $path] = [strtoupper($match[1]).'/', $match[2]];
        }

        $kept = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' && $kept !== [] && end($kept) !== '..') {
                array_pop($kept);
            } elseif ($segment === '..' ? $prefix === '' : $segment !== '' && $segment !== '.') {
                $kept[] = $segment;
            }
        }

        return $prefix.implode('/', $kept);
    }

    private static function tail(string $path): string
    {
        $segments = array_values(array_filter(explode('/', $path), static fn (string $segment) => ! in_array($segment, ['', '..'], true) && preg_match('/\A[a-z]:\z/i', $segment) !== 1));
        $package = array_keys($segments, 'node_modules', true);

        if ($package !== []) {
            return implode('/', array_slice($segments, end($package)));
        }

        $isAccount = in_array(strtolower($segments[count($segments) - 3] ?? ''), self::ACCOUNT_PARENTS, true);

        return implode('/', array_slice($segments, $isAccount ? -1 : -2));
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function segments(string $mappings, int $sourceCount, int $nameCount): array
    {
        $digits = array_flip(str_split(self::ALPHABET));
        $length = strlen($mappings);
        $index = pack('V', 0);
        $written = 0;
        $fields = [];
        $value = 0;
        $shift = 0;
        $column = $source = $sourceLine = $sourceColumn = $name = 0;

        for ($i = 0; $i <= $length; $i++) {
            $char = $i < $length ? $mappings[$i] : ';';

            if (isset($digits[$char])) {
                $digit = $digits[$char];
                $value += ($digit & 31) << $shift;

                if ($digit & 32) {
                    if (($shift += 5) > 30) {
                        throw new InvalidSourceMap;
                    }

                    continue;
                }

                $fields[] = $value & 1 ? -($value >> 1) : $value >> 1;
                $value = $shift = 0;

                if (count($fields) > 5) {
                    throw new InvalidSourceMap;
                }

                continue;
            }

            if (($char !== ',' && $char !== ';') || $shift !== 0) {
                throw new InvalidSourceMap;
            }

            if ($fields !== []) {
                $count = count($fields);

                if ($count !== 1 && $count !== 4 && $count !== 5) {
                    throw new InvalidSourceMap;
                }

                if ($fields[0] < 0) {
                    throw new InvalidSourceMap;
                }

                $column += $fields[0];
                $at = $named = 0;

                if ($count > 1) {
                    $source += $fields[1];
                    $sourceLine += $fields[2];
                    $sourceColumn += $fields[3];
                    $at = $source >= 0 && $source < $sourceCount && $sourceLine >= 0 && $sourceColumn >= 0 ? $source + 1 : 0;
                }

                if ($count === 5) {
                    $name += $fields[4];
                    $named = $name >= 0 && $name < $nameCount ? $name + 1 : 0;
                }

                $this->write($at === 0
                    ? pack('V5', $column, 0, 0, 0, 0)
                    : pack('V5', $column, $at, $sourceLine, $sourceColumn, $named));
                $written++;
                $fields = [];
            }

            if ($char === ';') {
                $index .= pack('V', $written);
                $column = 0;
            }
        }

        return [$written, $index];
    }

    private function start(): void
    {
        $this->buffer = '';

        if (! ftruncate($this->out, 0) || ! rewind($this->out)) {
            throw new RuntimeException('The lookup could not be written.');
        }

        $this->write(str_repeat("\0", Lookup::HEADER_BYTES));
    }

    /**
     * @param  list<string>  $strings  the source paths and then the names
     */
    private function finish(int $segments, string $index, array $strings, int $sources = 0): void
    {
        $offsets = '';
        $end = 0;

        foreach ($strings as $string) {
            $offsets .= pack('V', $end);
            $end += strlen($string);
        }

        $this->write($index);
        $this->write($offsets.pack('V', $end));

        foreach ($strings as $string) {
            $this->write($string);
        }

        $this->flush();

        $header = Lookup::MAGIC.pack('V5', $segments, intdiv(strlen($index), 4), $sources, count($strings), $end);

        if (! rewind($this->out) || fwrite($this->out, $header) !== Lookup::HEADER_BYTES || ! fflush($this->out)) {
            throw new RuntimeException('The lookup could not be written.');
        }
    }

    private function write(string $bytes): void
    {
        $this->buffer .= $bytes;

        if (strlen($this->buffer) >= 65536) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->buffer !== '' && fwrite($this->out, $this->buffer) !== strlen($this->buffer)) {
            throw new RuntimeException('The lookup could not be written.');
        }

        $this->buffer = '';
    }
}
