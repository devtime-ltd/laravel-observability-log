<?php

namespace DevtimeLtd\LaravelObservabilityLog\Contracts;

interface SourceMapResolver
{
    /**
     * The absolute path of the source map for a built script, on local disk, or null when there is none.
     *
     * Both arguments come from the browser and may hold anything.
     *
     * @param  string  $script  the script's address as the browser reported it
     * @param  string|null  $release  letters, digits, dots, hyphens, underscores and plus signs, starting with a letter or digit
     */
    public function resolve(string $script, ?string $release): ?string;
}
