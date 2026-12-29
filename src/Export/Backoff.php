<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

/** How long to leave a spool alone after a pass. */
final class Backoff
{
    private int $failures = 0;

    /**
     * @param  int  $interval  seconds between passes when all is well
     */
    public function __construct(private readonly int $interval) {}

    public function after(Pass $pass): int
    {
        if ($pass->batches > 0) {
            $this->failures = 0;
        }

        if ($pass->kept === null) {
            return $this->interval;
        }

        if ($pass->kept->wait !== null) {
            return max($this->interval, min(Client::MAX_WAIT, $pass->kept->wait));
        }

        $this->failures++;
        $longest = min(Client::MAX_WAIT, $this->interval * 2 ** min($this->failures, 10));

        return max($this->interval, random_int(intdiv($longest, 2), $longest));
    }
}
