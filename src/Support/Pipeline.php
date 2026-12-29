<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

class Pipeline
{
    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function process(string $kind, string $message, array $entry): array
    {
        $entry = TraceContext::stamp($kind, $entry);
        $entry = Identity::stamp($entry);
        $entry = Naming::apply($kind, $entry);

        return FieldList::filter($message, $entry, $kind === '' ? null : $kind);
    }
}
