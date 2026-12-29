<?php

namespace DevtimeLtd\LaravelObservabilityLog\SourceMaps;

use Closure;
use DevtimeLtd\LaravelObservabilityLog\Contracts\SourceMapResolver;
use Throwable;

class StackMapper
{
    private const MAX_LINE_BYTES = 2048;

    private const MAX_LINE = 10_000_000;

    private const MAX_COLUMN = 100_000_000;

    private const PLACE = '(?<file>\S+):(?<line>\d{1,9}):(?<column>\d{1,9})';

    private const NAMED = '/\A(?<indent>\s*)at (?<function>.+) \('.self::PLACE.'\)\z/';

    private const UNNAMED = '/\A(?<indent>\s*)at (?<function>(?:async )?)'.self::PLACE.'\z/';

    private const AT_SIGN = '/\A(?<indent>\s*)(?<function>[^@]*)@'.self::PLACE.'\z/';

    private const ADDRESS_ALONE = '/\A(?<indent>\s*)(?<function>)(?<file>[a-z][a-z0-9+.-]*:\/\/\S+):(?<line>\d{1,9}):(?<column>\d{1,9})\z/i';

    /** @var array<string, Lookup|null> */
    private array $lookups = [];

    /**
     * @param  Closure(string): bool  $isOwn  whether a script is one of the application's own
     */
    public function __construct(
        private readonly SourceMapResolver $resolver,
        private readonly Closure $isOwn,
        private readonly ?string $release = null,
        private readonly ?BuildBudget $budget = null,
    ) {}

    /** The stack with the frames that could be mapped rewritten, or null when none could. */
    public function map(string $stack, bool $cutShort = false): ?string
    {
        $lines = explode("\n", $stack);
        $last = $cutShort ? count($lines) - 1 : count($lines);
        $left = SourceMapSettings::maxFrames();
        $frames = [];

        foreach ($lines as $number => $line) {
            if ($number >= $last || $left === 0) {
                break;
            }

            $frame = self::parse(rtrim($line, "\r"));

            if ($frame === null || ! ($this->isOwn)($frame['file'])) {
                continue;
            }

            $left--;
            $place = $this->place($frame);

            if ($place !== null) {
                $frames[$number] = $frame + ['place' => $place];
            }
        }

        foreach ($frames as $number => $frame) {
            $name = $frames[$number + 1]['place']['name'] ?? null;
            $lines[$number] = self::write($frame, $name).(str_ends_with($lines[$number], "\r") ? "\r" : '');
        }

        return $frames === [] ? null : implode("\n", $lines);
    }

    /** @return array{at: bool, indent: string, function: string, file: string, line: int, column: int}|null */
    private static function parse(string $line): ?array
    {
        if (strlen($line) > self::MAX_LINE_BYTES) {
            return null;
        }

        $at = preg_match(self::NAMED, $line, $match) === 1 || preg_match(self::UNNAMED, $line, $match) === 1;

        if (! $at && preg_match(self::AT_SIGN, $line, $match) !== 1 && preg_match(self::ADDRESS_ALONE, $line, $match) !== 1) {
            return null;
        }

        return [
            'at' => $at,
            'indent' => $match['indent'],
            'function' => $match['function'],
            'file' => $match['file'],
            'line' => (int) $match['line'],
            'column' => (int) $match['column'],
        ];
    }

    /**
     * @param  array{file: string, line: int, column: int}  $frame
     * @return array{source: string, line: int, column: int, name: string|null}|null
     */
    private function place(array $frame): ?array
    {
        if ($frame['line'] < 1 || $frame['line'] > self::MAX_LINE || $frame['column'] < 1 || $frame['column'] > self::MAX_COLUMN) {
            return null;
        }

        try {
            return $this->lookup($frame['file'])?->find($frame['line'], $frame['column']);
        } catch (Throwable) {
            return null;
        }
    }

    private function lookup(string $script): ?Lookup
    {
        if (array_key_exists($script, $this->lookups)) {
            return $this->lookups[$script];
        }

        $this->lookups[$script] = null;
        $path = $this->resolver->resolve($script, $this->release);

        // realpath knows no stream wrappers, so an address never gets past it.
        $real = is_string($path) && SourceMapSettings::absolute($path) === $path ? realpath($path) : false;

        if ($real === false) {
            return null;
        }

        return $this->lookups[$script] = LookupStore::for($real, SourceMapSettings::maxBytes(), $this->budget);
    }

    /**
     * The original name of a function is on the token its caller calls it by, so it comes from the frame below.
     *
     * @param  array{at: bool, indent: string, function: string, place: array{source: string, line: int, column: int, name: string|null}}  $frame
     */
    private static function write(array $frame, ?string $name): string
    {
        preg_match('/\A(?<prefix>(?:(?:async|new) )*)(?<name>.*)\z/s', $frame['function'], $match);

        $name = self::isMinified($match['name']) ? (string) $name : $match['name'];
        $place = $frame['place']['source'].':'.$frame['place']['line'].':'.$frame['place']['column'];

        if (! $frame['at']) {
            return $frame['indent'].$name.'@'.$place;
        }

        return $name === ''
            ? $frame['indent'].'at '.(str_starts_with($match['prefix'], 'async ') ? 'async ' : '').$place
            : $frame['indent'].'at '.$match['prefix'].$name.' ('.$place.')';
    }

    private static function isMinified(string $function): bool
    {
        if (preg_match('/\[as ([^\]]+)\]\z/', $function, $alias) === 1) {
            $function = $alias[1];
        }

        $segments = preg_split('/[.\/<]+/', rtrim($function, '/<*')) ?: [''];

        return strlen(end($segments)) <= 3;
    }
}
