<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

/** What a failed query says about the database's own text: its one table, the prefix of its connection and the values left out of it. */
final class QueryContext
{
    /** @var array<array-key, true> */
    private readonly array $hidden;

    /**
     * @param  list<string|null>  $hidden
     */
    public function __construct(public readonly ?string $table = null, public readonly string $prefix = '', array $hidden = [])
    {
        $values = [];

        foreach ($hidden as $value) {
            foreach (self::parts($value) as $part) {
                $values[$part] = true;
            }
        }

        $this->hidden = $values;
    }

    /** Whether an equal value was left out, whatever its case and the marks of a search around it. The strings in a JSON value count as values. */
    public function hides(?string $value): bool
    {
        foreach (self::parts($value) as $part) {
            if (isset($this->hidden[$part])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function parts(?string $value): array
    {
        $value = (string) $value;
        $parts = array_map(
            static fn (string $part) => mb_strtolower(trim($part, " \t\n\r\0\x0B%_+*\"")),
            [$value, ...JsonKeys::strings($value)],
        );

        return array_values(array_filter($parts, static fn (string $part) => $part !== ''));
    }
}
