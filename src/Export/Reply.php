<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

final class Reply
{
    public const ACCEPTED = 'accepted';

    public const RETRY = 'retry';

    public const HOLD = 'hold';

    public const FINAL = 'final';

    /**
     * @param  self::*  $outcome
     * @param  int|null  $status  null when no reply arrived
     * @param  int|null  $wait  seconds, null when the caller chooses
     * @param  string|null  $message  the server's message, or the connection error when no reply arrived
     * @param  bool  $isJsonObject  false when a 2xx reply has a body that is not a JSON object
     */
    public function __construct(
        public readonly string $outcome,
        public readonly ?int $status = null,
        public readonly ?int $wait = null,
        public readonly int $rejected = 0,
        public readonly ?string $message = null,
        public readonly bool $isJsonObject = true,
    ) {}

    public function summary(): string
    {
        return ($this->status === null ? 'no reply' : 'HTTP '.$this->status)
            .($this->message === null ? '' : ' ('.$this->message.')');
    }

    public function isAccepted(): bool
    {
        return $this->outcome === self::ACCEPTED;
    }

    public function shouldRetry(): bool
    {
        return $this->outcome === self::RETRY;
    }

    public function shouldHold(): bool
    {
        return $this->outcome === self::HOLD;
    }

    public function isFinal(): bool
    {
        return $this->outcome === self::FINAL;
    }
}
