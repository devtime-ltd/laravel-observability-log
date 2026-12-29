<?php

use DevtimeLtd\LaravelObservabilityLog\Export\Backoff;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Pass;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use DevtimeLtd\LaravelObservabilityLog\Export\SpoolShipper;
use DevtimeLtd\LaravelObservabilityLog\Export\Warnings;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportSpoolFiles;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ScriptedExportClient;
use Monolog\Logger;

uses(ExportSpoolFiles::class);

beforeEach(function () {
    Warnings::flush();
    $this->startSpool();
});

afterEach(fn () => $this->endSpool());

function exportClaimed(string $directory, string $id, string ...$entries): string
{
    $file = "{$directory}/export.ndjson.{$id}.shipping";
    file_put_contents($file, implode("\n", $entries)."\n");

    return $file;
}

it('sends the original text of the entries in one request and removes the file', function () {
    $entries = ['{"resource":{}, "n":1.0, "scopeLogs":[{"logRecords":[{"body":{"stringValue":"a"},"x":{}}]}]}', $this->entry('b')];
    $this->spool()->append($entries, [1, 1]);
    $client = new ScriptedExportClient;

    $pass = (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->bodies)->toBe(['{"resourceLogs":['.implode(',', $entries).']}'])
        ->and([$pass->batches, $pass->sent, $pass->rejected, $pass->evicted, $pass->kept])->toBe([1, 2, 0, 0, null])
        ->and($this->spoolFiles())->toBe([])
        ->and($this->warnings())->toBe('');
});

it('sends nothing when there is nothing to send', function () {
    $client = new ScriptedExportClient;
    touch($this->spool()->live);

    (new SpoolShipper($this->spool(), $client))->ship();
    (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->bodies)->toBe([])->and($this->spoolFiles())->toBe([]);
});

it('fills a request up to max_records, counting the lines inside each entry', function () {
    $this->spool()->append([$this->entry('a', 'b'), $this->entry('c'), $this->entry('d'), $this->entry('e', 'f', 'g', 'h')], [2, 1, 1, 4]);
    $client = new ScriptedExportClient;

    (new SpoolShipper($this->spool(), $client, maxRecords: 3))->ship();

    expect($client->received())->toBe([['a', 'b', 'c'], ['d'], ['e', 'f', 'g', 'h']]);
});

it('fills a request up to max_request_bytes and no further', function () {
    $this->spool()->append([$this->entry('a'), $this->entry('b'), $this->entry('c')], [1, 1, 1]);
    $two = strlen('{"resourceLogs":[]}') + 2 * strlen($this->entry('a')) + 1;
    $client = new ScriptedExportClient;

    (new SpoolShipper($this->spool(), $client, maxRequestBytes: $two))->ship();
    $this->spool()->append([$this->entry('a'), $this->entry('b'), $this->entry('c')], [1, 1, 1]);
    (new SpoolShipper($this->spool(), $client, maxRequestBytes: $two - 1))->ship();

    expect($client->received())->toBe([['a', 'b'], ['c'], ['a'], ['b'], ['c']])
        ->and(strlen($client->bodies[0]))->toBe($two);
});

it('keeps the batch and ends the pass when told to try later', function (Reply|Throwable $answer, ?int $wait) {
    exportClaimed($this->spoolDirectory, '1', $this->line('a'), $this->line('b'), $this->line('c'));
    exportClaimed($this->spoolDirectory, '2', $this->line('d'));
    $client = new ScriptedExportClient([new Reply(Reply::ACCEPTED, 200), $answer]);
    $shipper = new SpoolShipper($this->spool(), $client, maxRecords: 1);

    $first = $shipper->ship();

    expect($client->received())->toBe([['a'], ['b']])
        ->and([$first->sent, $first->rejected])->toBe([1, 0])
        ->and($first->kept)->not->toBeNull()
        ->and($first->kept->wait)->toBe($wait)
        ->and($this->spoolFiles())->toBe(['export.ndjson.1.shipping', 'export.ndjson.1.shipping.offset', 'export.ndjson.2.shipping'])
        ->and($this->warnings())->toBe('');

    $after = new ScriptedExportClient;
    $second = (new SpoolShipper($this->spool(), $after))->ship();

    expect($after->accepted)->toBe(['b', 'c', 'd'])
        ->and($second->kept)->toBeNull()
        ->and($this->spoolFiles())->toBe([]);
})->with([
    'retry' => [new Reply(Reply::RETRY, 503), null],
    'retry with a wait' => [new Reply(Reply::RETRY, 429, 30), 30],
    'no reply' => [new Reply(Reply::RETRY), null],
    'hold' => [new Reply(Reply::HOLD, 401, 300), 300],
    'an exception' => [new RuntimeException('secret-text'), null],
]);

it('drops a batch refused for good with one warning, and sends the rest of the file', function () {
    $this->spool()->append([$this->entry('a'), $this->entry('b', 'c'), $this->entry('d')], [1, 2, 1]);
    $client = new ScriptedExportClient([new Reply(Reply::ACCEPTED, 200), new Reply(Reply::FINAL, 413, message: 'too large')]);

    $pass = (new SpoolShipper($this->spool(), $client, maxRecords: 2, destination: 'logs.example.com'))->ship();

    expect($client->received())->toBe([['a'], ['b', 'c'], ['d']])
        ->and([$pass->sent, $pass->rejected, $pass->kept])->toBe([2, 2, null])
        ->and($this->spoolFiles())->toBe([])
        ->and(substr_count($this->warnings(), "\n"))->toBe(1)
        ->and($this->warnings())->toContain('Export to logs.example.com: 2 lines were dropped, because the reply was HTTP 413 (too large).');
});

it('warns about each batch that loses lines', function () {
    $this->spool()->append([$this->entry('a'), $this->entry('b')], [1, 1]);
    $refused = new Reply(Reply::FINAL, 400);

    (new SpoolShipper($this->spool(), new ScriptedExportClient([$refused, $refused]), maxRecords: 1))->ship();

    expect(substr_count($this->warnings(), "\n"))->toBe(2);
});

it('does not resend a batch that was accepted in part', function (Reply $reply, array $counts, string $warning) {
    $this->spool()->append([$this->entry('a', 'b')], [2]);
    $client = new ScriptedExportClient([$reply]);
    $shipper = new SpoolShipper($this->spool(), $client);

    $pass = $shipper->ship();
    $shipper->ship();

    expect($client->bodies)->toHaveCount(1)
        ->and([$pass->sent, $pass->rejected])->toBe($counts)
        ->and($this->warnings())->toContain($warning);
})->with([
    'some rejected' => [new Reply(Reply::ACCEPTED, 200, rejected: 1, message: 'too old'), [1, 1], '1 of 2 lines were rejected. The reply was HTTP 200 (too old).'],
    'a message only' => [new Reply(Reply::ACCEPTED, 200, message: 'field dropped'), [2, 0], 'accepted with a warning. The reply was HTTP 200 (field dropped).'],
]);

it('skips entries it cannot read', function (string $broken) {
    file_put_contents($this->spool()->live, $broken."\n".$this->line('a')."\n\n".$this->line('b')."\n".'{"scopeLogs":[{"logRec');
    $client = new ScriptedExportClient;

    $pass = (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->received())->toBe([['a', 'b']])
        ->and($pass->sent)->toBe(2)
        ->and($this->spoolFiles())->toBe([])
        ->and(substr_count($this->warnings(), "\n"))->toBe(1);
})->with(['{not json', '12', '"text"', '[]', '{"scopeLogs":5}', '{"scopeLogs":["x"]}', '{"scopeLogs":[{"logRecords":[]}]}', 'no count' => '{"scopeLogs":[{"logRecords":[{"timeUnixNano":"1"}]}]}', 'no lines' => '0 2 {}', 'cut short' => '1 40 {"scopeLogs":[']);

it('sends a large entry without decoding it', function () {
    $logger = new Logger('test', [new ExportHandler($this->spool(16 * 1024 * 1024))]);

    for ($line = 0; $line < 990; $line++) {
        $logger->info('import.row', ['ids' => range(1, 190)]);
    }

    $logger->close();
    $logger->reset();
    $live = $this->spool()->live;
    clearstatcache(true, $live);
    expect(filesize($live))->toBeGreaterThan(3 * 1024 * 1024);

    $client = new class extends Client
    {
        public int $bytes = 0;

        public function __construct()
        {
            parent::__construct('http://127.0.0.1');
        }

        public function send(string $body): Reply
        {
            $this->bytes = strlen($body);

            return new Reply(Reply::ACCEPTED, 200);
        }
    };
    gc_collect_cycles();
    gc_mem_caches();
    $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + 32 * 1024 * 1024));

    try {
        $pass = (new SpoolShipper($this->spool(16 * 1024 * 1024), $client))->ship();
    } finally {
        ini_set('memory_limit', $limit);
    }

    expect($pass->sent)->toBe(990)
        ->and($client->bytes)->toBeGreaterThan(3 * 1024 * 1024)
        ->and($this->warnings())->toBe('');
});

it('skips a line too long to send, and sends what is after it', function () {
    file_put_contents($this->spool()->live, '{"scopeLogs":"'.str_repeat('x', 5 * 1024 * 1024)."\"}\n".$this->line('after')."\n");
    $client = new ScriptedExportClient;

    $pass = (new SpoolShipper($this->spool(16 * 1024 * 1024), $client))->ship();

    expect($client->accepted)->toBe(['after'])
        ->and($pass->sent)->toBe(1)
        ->and($this->spoolFiles())->toBe([])
        ->and($this->warnings())->toContain('a spool entry was skipped, because it is over the limit of 4194304 bytes');
});

it('starts a file again when its progress cannot be read', function (string $saved) {
    $file = exportClaimed($this->spoolDirectory, '1', $this->line('a'), $this->line('b'));
    file_put_contents($file.'.offset', $saved);
    $client = new ScriptedExportClient;

    (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->accepted)->toBe(['a', 'b'])->and($this->spoolFiles())->toBe([]);
})->with(['empty' => '', 'not a number' => 'abc', 'past the end' => '999999']);

it('removes progress left without its file', function () {
    touch($this->spoolDirectory.'/export.ndjson.1.shipping.offset');
    touch($this->spoolDirectory.'/export.ndjson.1.shipping.offset.tmp');

    (new SpoolShipper($this->spool(), new ScriptedExportClient))->ship();

    expect($this->spoolFiles())->toBe([]);
});

it('drops the oldest files first when the spool is over its limit', function () {
    $old = exportClaimed($this->spoolDirectory, '1', $this->line('old'));
    touch($old.'.offset');
    exportClaimed($this->spoolDirectory, '2', $this->line('mid'));
    $this->spool()->append([$this->entry('new')], [1]);
    $client = new ScriptedExportClient;

    $pass = (new SpoolShipper($this->spool(filesize($old) + filesize($this->spool()->live)), $client))->ship();

    expect($pass->evicted)->toBe(1)
        ->and($client->accepted)->toBe(['mid', 'new'])
        ->and($this->spoolFiles())->toBe([])
        ->and($this->warnings())->toContain('the oldest spool files were dropped (1)');
});

it('leaves the files of other spools alone', function () {
    file_put_contents($this->spoolDirectory.'/export2.ndjson', $this->line('theirs')."\n");
    file_put_contents($this->spoolDirectory.'/export2.ndjson.1.shipping', $this->line('theirs')."\n");
    $client = new ScriptedExportClient;

    (new SpoolShipper($this->spool(1), $client))->ship();

    expect($client->bodies)->toBe([])->and($this->spoolFiles())->toHaveCount(2);
});

it('leaves the spool alone while another process is sending it', function () {
    $this->spool()->append([$this->entry('a')], [1]);
    $client = new ScriptedExportClient;
    $second = new ScriptedExportClient;
    $client->onSend = fn () => (new SpoolShipper($this->spool(), $second))->ship();

    (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->accepted)->toBe(['a'])
        ->and($second->bodies)->toBe([])
        ->and($this->warnings())->toContain('another process is sending this spool');
});

it('does not hold up a writer while it sends', function () {
    $this->spool()->append([$this->entry('a')], [1]);
    $client = new ScriptedExportClient;
    $free = null;
    $client->onSend = function () use (&$free) {
        $claimed = fopen($this->spool()->claimed()[0], 'r');
        $free = flock($claimed, LOCK_EX | LOCK_NB);
    };

    (new SpoolShipper($this->spool(), $client))->ship();

    expect($free)->toBeTrue();
});

it('finishes the batch in flight when stopped, and carries on from there next time', function () {
    $this->spool()->append([$this->entry('a'), $this->entry('b'), $this->entry('c')], [1, 1, 1]);
    $client = new ScriptedExportClient;
    $shipper = new SpoolShipper($this->spool(), $client, maxRecords: 1);
    $client->onSend = fn () => $shipper->stop();

    $shipper->ship();
    $shipper->ship();
    $after = new ScriptedExportClient;
    (new SpoolShipper($this->spool(), $after))->ship();

    expect($client->accepted)->toBe(['a'])->and($after->accepted)->toBe(['b', 'c']);
});

describe('backoff', function () {
    beforeEach(function () {
        $this->failed = function (?int $wait = null, int $batches = 0) {
            $pass = new Pass;
            $pass->batches = $batches;
            $pass->kept = new Reply(Reply::RETRY, 503, $wait);

            return $pass;
        };
    });

    it('doubles up to five minutes and starts again after an accepted batch', function () {
        for ($run = 0; $run < 50; $run++) {
            $backoff = new Backoff(5);

            foreach ([10, 20, 40, 80, 160, 300, 300] as $longest) {
                expect($backoff->after(($this->failed)()))->toBeGreaterThanOrEqual($longest / 2)->toBeLessThanOrEqual($longest);
            }

            expect($backoff->after(($this->failed)(batches: 1)))->toBeLessThanOrEqual(10);
        }
    });

    it('varies the wait', function () {
        $waits = array_map(function () {
            $backoff = new Backoff(100);

            return $backoff->after(($this->failed)());
        }, range(1, 50));

        expect(count(array_unique($waits)))->toBeGreaterThan(1);
    });

    it('follows the wait the server gave, up to five minutes and never under the interval', function (int $given, int $expected) {
        expect((new Backoff(5))->after(($this->failed)($given)))->toBe($expected);
    })->with([[30, 30], [0, 5], [9000, 300]]);

    it('waits the interval after a pass that kept nothing', function () {
        expect((new Backoff(7))->after(new Pass))->toBe(7);
    });

    it('never waits less than a long interval', function () {
        expect((new Backoff(900))->after(($this->failed)()))->toBe(900);
    });
});
