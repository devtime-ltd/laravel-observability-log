<?php

namespace DevtimeLtd\LaravelObservabilityLog\Deny;

interface DenyList
{
    /**
     * Field names that must not appear, at any depth.
     *
     * @return list<string>
     */
    public function fields(): array;

    /**
     * Regular expressions no value may match.
     *
     * @return list<string>
     */
    public function values(): array;

    /**
     * Query string parameter names whose values are blanked.
     *
     * @return list<string>
     */
    public function queryParameters(): array;

    /**
     * Field names that must not appear on one kind of line, by line name.
     *
     * @return array<string, list<string>>
     */
    public function lines(): array;
}
