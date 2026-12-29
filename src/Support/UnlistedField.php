<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use RuntimeException;

class UnlistedField extends RuntimeException
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(public readonly string $logMessage, public readonly array $fields, ?string $reason = null)
    {
        parent::__construct($reason ?? sprintf('Fields not on the list for "%s": %s', $logMessage, implode(', ', $fields)));
    }
}
