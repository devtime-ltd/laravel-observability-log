<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

class BrowserStack
{
    private const NAME = '[\p{L}\p{N}_$.<>#\/-]++';

    private const POSITION = ':(?<line>\d+):(?<column>\d+)';

    private const WEB_ADDRESS = '(?:blob:)?[a-z][a-z0-9+.-]*:\/\/\S*';

    private const EXTENSION = '\.(?:[cm]?[jt]sx?|vue|svelte)';

    private const ADDRESS = '(?<address>'.self::WEB_ADDRESS.'|[^\s:()]+'.self::EXTENSION.')'.self::POSITION;

    private const SCRIPT = '/'.self::EXTENSION.'\z/i';

    public static function isScript(string $address): bool
    {
        return preg_match(self::SCRIPT, preg_replace('/[?#].*\z/s', '', $address)) === 1;
    }

    /**
     * The frames alone, each with its function and the file name, line and column. The message and anything else that is not a frame is left out.
     */
    public static function frames(string $stack): ?string
    {
        $frames = [];

        foreach (preg_split('/\R/', $stack) as $line) {
            $frame = self::chrome(trim($line)) ?? self::firefox(trim($line));

            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames === [] ? null : implode("\n", $frames);
    }

    private static function chrome(string $line): ?string
    {
        $name = '(?<name>(?:(?:async|new|get|set) )*'.self::NAME.'(?: \[as '.self::NAME.'\])?)';

        if (preg_match('/\Aat '.$name.' (?<place>\((?:<anonymous>|native|index \d+)\))\z/u', $line, $match) === 1) {
            return "    at {$match['name']} {$match['place']}";
        }

        if (preg_match('/\Aat '.$name.' \('.self::ADDRESS.'\)\z/iu', $line, $match) === 1) {
            return "    at {$match['name']} (".self::place($match).')';
        }

        return preg_match('/\Aat (?:async )?'.self::ADDRESS.'\z/iu', $line, $match) === 1
            ? '    at '.self::place($match)
            : null;
    }

    /** Safari writes the same form, and an anonymous frame as its address alone. */
    private static function firefox(string $line): ?string
    {
        $name = '(?:[\w. ]+\*)?(?<name>(?:(?:global|module|eval) code|'.self::NAME.')?)@';

        if (preg_match('/\A'.$name.'\[native code\]\z/u', $line, $match) === 1) {
            return $match['name'].'@[native code]';
        }

        if (preg_match('/\A'.$name.self::ADDRESS.'\z/iu', $line, $match) === 1) {
            return $match['name'].'@'.self::place($match);
        }

        return preg_match('/\A(?<address>'.self::WEB_ADDRESS.')'.self::POSITION.'\z/iu', $line, $match) === 1 ? self::place($match) : null;
    }

    /**
     * @param  array<array-key, string>  $match
     */
    private static function place(array $match): string
    {
        $path = preg_replace('/\A(?:blob:)?[^:]+:\/\/[^\/?#]*|[?#].*\z/is', '', $match['address']);
        $segments = preg_split('/[\/\\\\]|%2F|%5C/i', $path);

        return (preg_match(self::SCRIPT, end($segments)) === 1 ? end($segments) : 'inline').':'.$match['line'].':'.$match['column'];
    }
}
