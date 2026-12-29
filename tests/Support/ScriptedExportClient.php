<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests\Support;

use Closure;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use Throwable;

class ScriptedExportClient extends Client
{
    /** @var list<string> */
    public array $bodies = [];

    /** @var list<string> */
    public array $accepted = [];

    public ?Closure $onSend = null;

    /**
     * @param  list<Reply|Throwable>  $replies  in order; accepted once they run out
     */
    public function __construct(private array $replies = [])
    {
        parent::__construct('http://127.0.0.1');
    }

    public function send(string $body): Reply
    {
        $this->bodies[] = $body;
        $this->onSend?->__invoke();
        $reply = array_shift($this->replies) ?? new Reply(Reply::ACCEPTED, 200);

        if ($reply instanceof Throwable) {
            throw $reply;
        }

        if ($reply->isAccepted()) {
            array_push($this->accepted, ...self::messages($body));
        }

        return $reply;
    }

    /** @return list<list<string>> the messages in each request */
    public function received(): array
    {
        return array_map(self::messages(...), $this->bodies);
    }

    /** @return list<string> */
    private static function messages(string $body): array
    {
        $entries = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['resourceLogs'];

        return array_merge(...array_map(
            static fn (array $entry) => array_map(
                static fn (array $line) => $line['body']['stringValue'],
                $entry['scopeLogs'][0]['logRecords'],
            ),
            $entries,
        ));
    }
}
