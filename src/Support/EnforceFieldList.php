<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

class EnforceFieldList
{
    public function __invoke(mixed $logger): void
    {
        FieldList::install($logger);
    }
}
