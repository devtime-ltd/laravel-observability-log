<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

/** What one pass over a spool did. */
final class Pass
{
    public int $batches = 0;

    public int $sent = 0;

    public int $rejected = 0;

    public int $evicted = 0;

    /** The reply that ended the pass with lines still in the spool. */
    public ?Reply $kept = null;
}
