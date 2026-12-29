<?php

namespace DevtimeLtd\LaravelObservabilityLog\Deny;

use DevtimeLtd\LaravelObservabilityLog\Support\RequestContext;

class QueryString
{
    public const BLANKED = RequestContext::REDACTED;

    /**
     * @param  list<string>  $names
     * @return array<string, true>
     */
    public static function names(array $names): array
    {
        $out = [];

        foreach ($names as $name) {
            $name = preg_replace('/\[\]\z/', '', self::canonical($name));

            if ($name !== '') {
                $out[$name] = true;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, true>  $names
     */
    public static function blankUrl(string $url, array $names): string
    {
        $address = preg_match('/[?#&]|%(?:25)*+3F|\\\\u0026/i', $url, $match, PREG_OFFSET_CAPTURE) === 1
            ? $match[0][1]
            : strlen($url);

        return substr($url, 0, $address).self::blank(substr($url, $address), $names);
    }

    /**
     * Blanks every address quoted in free text, up to a space, a double
     * quote or an angle bracket.
     *
     * @param  array<string, true>  $names
     */
    public static function blankText(string $text, array $names): string
    {
        return $names === [] ? $text : (preg_replace_callback(
            '/(?:[?#]|%(?:25)*+3F)[^\s"<>]++/i',
            static fn (array $match) => self::blank($match[0], $names),
            $text
        ) ?? self::BLANKED);
    }

    /**
     * Works on the raw text, so a malformed query string is blanked too and
     * everything that is not a listed value keeps its exact bytes.
     *
     * @param  array<string, true>  $names
     */
    public static function blank(string $query, array $names): string
    {
        if ($names === [] || $query === '') {
            return $query;
        }

        $parts = preg_split('/([&#])/', $query, -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($parts as $index => $part) {
            if ($index % 2 === 0) {
                $parts[$index] = self::blankPart($part, $names);
            }
        }

        return implode('', $parts);
    }

    /**
     * Blanks from the first listed name to the end of the part, as a "?" or
     * ";" may belong to the value.
     *
     * @param  array<string, true>  $names
     */
    private static function blankPart(string $part, array $names): string
    {
        foreach (preg_split('/[?;]|%(?:25)*+(?:3F|3B|26|23)|\\\\u0026/i', $part, -1, PREG_SPLIT_OFFSET_CAPTURE) as [$piece, $offset]) {
            $segments = preg_split('/(=|%(?:25)*+3D|\\\\u003D)/i', $piece, -1, PREG_SPLIT_DELIM_CAPTURE);
            $end = $offset;

            for ($i = 0; isset($segments[$i + 1]); $i += 2) {
                $end += strlen($segments[$i]) + strlen($segments[$i + 1]);

                if (self::listed($segments[$i], $names)) {
                    return substr($part, 0, $end).self::BLANKED;
                }
            }
        }

        return $part;
    }

    /**
     * @param  array<string, true>  $names
     */
    private static function listed(string $name, array $names): bool
    {
        $name = self::canonical(self::decode($name));

        if (isset($names[$name])) {
            return true;
        }

        foreach (preg_split('/[\[\]]+/', $name) as $segment) {
            if (isset($names[$segment])) {
                return true;
            }
        }

        return false;
    }

    /** Undoes any depth of percent-encoding, and ends the name at a null byte as PHP does. */
    private static function decode(string $name): string
    {
        return explode("\0", urldecode(preg_replace('/%(?:25)++/', '%', $name)), 2)[0];
    }

    /** PHP reads a dot or a space in a parameter name as an underscore. */
    private static function canonical(string $name): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]+/', '', strtolower($name));

        return str_replace(['.', ' '], '_', trim($name));
    }
}
