<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

/** Reads the keys and the strings of JSON at any depth, also of JSON written as a string inside other JSON. */
final class JsonKeys
{
    private const MAX_NESTED = 4;

    /**
     * Null when the text is not a JSON object or list.
     *
     * @return list<string>|null
     */
    public static function in(string $text): ?array
    {
        return self::read($text)['keys'] ?? null;
    }

    /**
     * @return list<string>
     */
    public static function strings(string $text): array
    {
        return self::read($text)['strings'] ?? [];
    }

    /**
     * @return array{keys: list<string>|null, strings: list<string>}|null
     */
    private static function read(string $text, int $nested = 0): ?array
    {
        $text = ltrim($text);

        if ($text === '' || $nested > self::MAX_NESTED || ! str_contains('{["', $text[0])) {
            return null;
        }

        $value = json_decode($text);

        if (is_string($value)) {
            $inner = self::read($value, $nested + 1);

            return ['keys' => $inner['keys'] ?? null, 'strings' => [$value, ...$inner['strings'] ?? []]];
        }

        if ($text[0] === '"') {
            return null;
        }

        if (! is_array($value) && ! is_object($value)) {
            // What cannot be decoded may be cut short or misspelt and still name its keys.
            preg_match_all('/([\p{L}\p{N}_.-]+)["\'\\\\]*\s*:/u', $text, $matches);

            return ['keys' => array_values(array_unique($matches[1])), 'strings' => preg_split('/[{}\[\],:"\\\\]+/', $text, -1, PREG_SPLIT_NO_EMPTY)];
        }

        $keys = [];
        $strings = [];
        self::walk($value, $nested, $keys, $strings);

        return ['keys' => array_values(array_unique($keys)), 'strings' => $strings];
    }

    /**
     * @param  array<int, mixed>|object  $value  a list or an object
     * @param  list<string>  $keys
     * @param  list<string>  $strings
     */
    private static function walk(array|object $value, int $nested, array &$keys, array &$strings): void
    {
        foreach ($value as $key => $item) {
            if (is_object($value)) {
                $keys[] = (string) $key;
            }

            if (is_array($item) || is_object($item)) {
                self::walk($item, $nested, $keys, $strings);
            } elseif (is_string($item)) {
                $inner = self::read($item, $nested + 1);
                array_push($keys, ...$inner['keys'] ?? []);
                array_push($strings, $item, ...$inner['strings'] ?? []);
            }
        }
    }
}
