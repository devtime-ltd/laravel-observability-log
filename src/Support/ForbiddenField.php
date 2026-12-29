<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use RuntimeException;

class ForbiddenField extends RuntimeException
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(public readonly string $logMessage, public readonly array $fields)
    {
        parent::__construct(sprintf('Forbidden fields on "%s": %s', $logMessage, implode(', ', $fields)));
    }
}
