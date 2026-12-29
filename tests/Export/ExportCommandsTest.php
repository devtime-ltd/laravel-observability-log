<?php

use DevtimeLtd\LaravelObservabilityLog\Console\ExportDaemonCommand;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use DevtimeLtd\LaravelObservabilityLog\Export\Settings;
use DevtimeLtd\LaravelObservabilityLog\Export\Spool;
use DevtimeLtd\LaravelObservabilityLog\Export\Warnings;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportSpoolFiles;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ScriptedExportClient;
use Illuminate\Console\Signals;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

uses(ExportSpoolFiles::class);

class ExportTestDaemon extends ExportDaemonCommand
{
    /** @var array<string, ScriptedExportClient> keyed by endpoint */
    public static array $clients = [];

    /** @var list<float> */
    public static array $pauses = [];

    public static int $passes = 0;

    public static bool $realTime = false;

    private float $clock = 0;

    protected function client(Settings $settings, int $timeout): Client
    {
        return self::$clients[$settings->endpoint];
    }

    protected function now(): float
    {
        return self::$realTime ? parent::now() : $this->clock;
    }

    protected function pause(float $seconds): void
    {
        self::$pauses[] = $seconds;

        if (self::$realTime) {
            parent::pause($seconds);

            return;
        }

        $this->clock += $seconds;
        $this->stopping = count(self::$pauses) >= self::$passes;
    }
}

function exportDaemon(array $clients, int $passes, array $arguments = [], bool $realTime = false): int
{
    ExportTestDaemon::$clients = $clients;
    ExportTestDaemon::$pauses = [];
    ExportTestDaemon::$passes = $passes;
    ExportTestDaemon::$realTime = $realTime;
    app(Kernel::class)->registerCommand(new ExportTestDaemon);

    return Artisan::call('observability-log:export-daemon', $arguments);
}

beforeEach(function () {
    Warnings::flush();
    $this->startSpool();
    ExportStubServer::shared()->forget();
    $this->channel = fn (string $endpoint, array $more = []) => [
        'driver' => ExportHandler::DRIVER, 'endpoint' => $endpoint, 'transport' => 'spool', 'spool_path' => $this->spoolDirectory, ...$more,
    ];
    $this->fill = fn (string $channel, string ...$messages) => (new Spool($this->spoolDirectory, $channel))
        ->append(array_map($this->entry(...), $messages), array_map(fn () => 1, $messages));
});

afterEach(fn () => $this->endSpool());

afterAll(fn () => ExportStubServer::stopShared());

it('registers the commands', function () {
    expect(Artisan::all())->toHaveKeys(['observability-log:export-daemon', 'observability-log:export', 'observability-log:export-check']);
});

describe('observability-log:export', function () {
    it('sends what is waiting for every export channel that uses the spool', function () {
        config([
            'logging.channels.first' => ($this->channel)(ExportStubServer::shared()->url(), ['compression' => 'none']),
            'logging.channels.second' => ($this->channel)('http://127.0.0.1:'.ExportStubServer::freePort()),
            'logging.channels.direct' => ['driver' => ExportHandler::DRIVER, 'endpoint' => 'http://127.0.0.1:1'],
        ]);
        ($this->fill)('first', 'a', 'b');
        ($this->fill)('second', 'c');

        $this->artisan('observability-log:export')
            ->expectsOutput('[first] sent: 2')
            ->expectsOutputToContain('[second] lines kept after no reply')
            ->assertSuccessful();

        expect(ExportStubServer::shared()->received()['body'])->toBe('{"resourceLogs":['.$this->entry('a').','.$this->entry('b').']}');
    });

    it('sends for the named channel only', function () {
        config([
            'logging.channels.first' => ($this->channel)(ExportStubServer::shared()->url(['a' => 1])),
            'logging.channels.second' => ($this->channel)(ExportStubServer::shared()->url(['b' => 1])),
        ]);
        ($this->fill)('first', 'a');
        ($this->fill)('second', 'b');

        $this->artisan('observability-log:export', ['channel' => 'second'])
            ->expectsOutput('[second] sent: 1')
            ->assertSuccessful();

        expect($this->spoolFiles())->toBe(['first.ndjson']);
    });

    it('says when a batch is refused', function () {
        config(['logging.channels.first' => ($this->channel)(ExportStubServer::shared()->url(['status' => 400]))]);
        ($this->fill)('first', 'a');

        $this->artisan('observability-log:export')->expectsOutput('[first] rejected: 1')->assertSuccessful();
    });

    it('sends lines for channels with the same settings, which share a file, under either name', function () {
        $same = ($this->channel)(ExportStubServer::shared()->url());
        config(['logging.channels.first' => $same, 'logging.channels.second' => $same]);
        ($this->fill)('first', 'a');

        $this->artisan('observability-log:export', ['channel' => 'second'])->expectsOutput('[second] sent: 1');
    });

    it('warns when no channel uses the spool', function () {
        $this->artisan('observability-log:export')
            ->expectsOutput('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport.')
            ->assertSuccessful();
    });

    it('fails when the channel cannot be used', function (string $command, array $channel, string $error) {
        config(['logging.channels.first' => $channel]);

        $this->artisan($command, ['channel' => 'first'])->expectsOutput($error)->assertFailed();
    })->with(['observability-log:export', 'observability-log:export-daemon'])->with([
        'another driver' => [['driver' => 'single'], 'There is no log channel [first] that uses the "'.ExportHandler::DRIVER.'" driver.'],
        'another transport' => [['driver' => ExportHandler::DRIVER, 'endpoint' => 'http://127.0.0.1:1'], 'The log channel [first] does not use the spool transport.'],
        'no endpoint' => [['driver' => ExportHandler::DRIVER, 'transport' => 'spool'], 'The log channel [first] has no export endpoint.'],
        'no scheme' => [['driver' => ExportHandler::DRIVER, 'transport' => 'spool', 'endpoint' => 'logs.example.com'], 'The export endpoint of the log channel [first] must begin with https:// or http://.'],
        'headers without an endpoint' => [['driver' => ExportHandler::DRIVER, 'transport' => 'spool', 'headers' => 'k=v'], 'The log channel [first] has headers of its own, but its endpoint is not set.'],
    ]);
});

describe('observability-log:export-daemon', function () {
    it('fails when no channel uses the spool', function () {
        expect(Artisan::call('observability-log:export-daemon'))->toBe(1)
            ->and(Artisan::output())->toBe('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport.'."\n");
    });

    it('sends on each pass, an interval apart', function () {
        config(['logging.channels.first' => ($this->channel)('http://one')]);
        ($this->fill)('first', 'a');
        $client = new ScriptedExportClient;
        $client->onSend = fn () => count($client->bodies) < 3 && ($this->fill)('first', 'again');

        expect(exportDaemon(['http://one' => $client], passes: 4))->toBe(0)
            ->and($client->accepted)->toBe(['a', 'again', 'again'])
            ->and(ExportTestDaemon::$pauses)->toBe([5.0, 5.0, 5.0, 5.0]);
    });

    it('takes the interval as an option', function (string $given, float $expected) {
        config(['logging.channels.first' => ($this->channel)('http://one')]);

        exportDaemon(['http://one' => new ScriptedExportClient], 1, ['--interval' => $given]);

        expect(ExportTestDaemon::$pauses)->toBe([$expected]);
    })->with([['2', 2.0], ['0', 1.0]]);

    it('waits as long as the server asked', function () {
        config(['logging.channels.first' => ($this->channel)('http://one')]);
        ($this->fill)('first', 'a');
        $client = new ScriptedExportClient([new Reply(Reply::RETRY, 429, 42), new Reply(Reply::HOLD, 401, 300)]);

        exportDaemon(['http://one' => $client], passes: 3);

        expect(ExportTestDaemon::$pauses)->toBe([42.0, 300.0, 5.0])
            ->and($client->accepted)->toBe(['a'])
            ->and(Artisan::output())->toContain('[first] lines kept after HTTP 429; trying again in 42 seconds.');
    });

    it('does not let one channel hold up another', function () {
        config([
            'logging.channels.first' => ($this->channel)('http://one'),
            'logging.channels.second' => ($this->channel)('http://two'),
        ]);
        ($this->fill)('first', 'a');
        ($this->fill)('second', 'b');
        $held = new ScriptedExportClient([new Reply(Reply::HOLD, 401, 300)]);
        $open = new ScriptedExportClient;
        $open->onSend = fn () => count($open->bodies) < 3 && ($this->fill)('second', 'b');

        exportDaemon(['http://one' => $held, 'http://two' => $open], passes: 3);

        expect($held->bodies)->toHaveCount(1)->and($open->accepted)->toBe(['b', 'b', 'b']);
    });

    it('stops on a signal after the batch in flight', function (string $signal) {
        config(['logging.channels.first' => ($this->channel)('http://one', ['max_records' => 1])]);
        ($this->fill)('first', 'a', 'b');
        $client = new ScriptedExportClient;
        $client->onSend = fn () => posix_kill(getmypid(), constant($signal));
        Signals::resolveAvailabilityUsing(fn () => true);

        try {
            $exit = exportDaemon(['http://one' => $client], passes: 0, realTime: true);
        } finally {
            Signals::resolveAvailabilityUsing(fn () => false);
        }

        expect($exit)->toBe(0)
            ->and($client->accepted)->toBe(['a'])
            ->and($this->spoolFiles())->toHaveCount(2);
    })->with(['SIGTERM', 'SIGINT'])->skip(! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');

    it('stops on a signal while it waits', function () {
        config(['logging.channels.first' => ($this->channel)('http://one')]);
        Signals::resolveAvailabilityUsing(fn () => true);
        $killer = proc_open(['sh', '-c', 'sleep 1; kill -TERM '.getmypid()], [], $pipes);
        $started = microtime(true);

        try {
            $exit = exportDaemon(['http://one' => new ScriptedExportClient], 0, ['--interval' => 60], realTime: true);
        } finally {
            Signals::resolveAvailabilityUsing(fn () => false);
            proc_close($killer);
        }

        expect($exit)->toBe(0)->and(microtime(true) - $started)->toBeLessThan(10);
    })->skip(! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');
});

describe('observability-log:export-check', function () {
    it('sends one line with the channel\'s settings, past the spool, and prints the reply', function () {
        config([
            'observability-log.service.name' => 'shop',
            'logging.channels.first' => ($this->channel)(ExportStubServer::shared()->url(), ['headers' => ['x-own' => 'yes'], 'compression' => 'none']),
        ]);

        $this->artisan('observability-log:export-check')
            ->expectsOutputToContain(': accepted, HTTP 200')
            ->assertSuccessful();

        $received = ExportStubServer::shared()->received();
        $entry = json_decode($received['body'], true)['resourceLogs'][0];

        expect($received['headers'])->toHaveKey('x-own', 'yes')
            ->and($entry['scopeLogs'][0]['logRecords'])->toHaveCount(1)
            ->and($entry['scopeLogs'][0]['logRecords'][0]['eventName'])->toBe('observability.check')
            ->and($entry['resource']['attributes'][0])->toBe(['key' => 'service.name', 'value' => ['stringValue' => 'shop']])
            ->and($this->spoolFiles())->toBe([]);
    });

    it('checks a named channel that uses http', function () {
        config(['logging.channels.direct' => ['driver' => ExportHandler::DRIVER, 'endpoint' => ExportStubServer::shared()->url()]]);

        $this->artisan('observability-log:export-check', ['channel' => 'direct'])->assertSuccessful();
        $this->artisan('observability-log:export-check')
            ->expectsOutput('No log channel with the "'.ExportHandler::DRIVER.'" driver uses the spool transport. Name a channel to check one that uses http.')
            ->assertFailed();
    });

    it('fails and prints why when the line is not accepted', function (?array $query, string $output) {
        $endpoint = $query === null ? 'http://127.0.0.1:'.ExportStubServer::freePort() : ExportStubServer::shared()->url($query);
        config(['logging.channels.first' => ($this->channel)($endpoint)]);

        $this->artisan('observability-log:export-check')->expectsOutputToContain($output)->assertFailed();
    })->with([
        'refused' => [['status' => 400, 'body' => '{"message":"bad <b>line"}'], 'not accepted, HTTP 400 (bad <b>line)'],
        'rejected' => [['body' => '{"partialSuccess":{"rejectedLogRecords":"1","errorMessage":"too old"}}'], 'not accepted, HTTP 200 (too old)'],
        'no reply' => [null, 'not accepted, no reply'],
    ]);

    it('fails when the endpoint has no scheme', function () {
        config(['logging.channels.first' => ($this->channel)('logs.example.com/v1/logs')]);

        $this->artisan('observability-log:export-check')
            ->expectsOutput('The export endpoint of the log channel [first] must begin with https:// or http://.')
            ->assertFailed();
    });

    it('accepts only an empty reply or a JSON object', function (string $body, bool $accepted) {
        config(['logging.channels.first' => ($this->channel)(ExportStubServer::shared()->url(['status' => 202, 'body' => $body]))]);

        expect(Artisan::call('observability-log:export-check'))->toBe($accepted ? 0 : 1)
            ->and(Artisan::output())->toContain($accepted ? ': accepted, HTTP 202' : ': not accepted, HTTP 202, and the reply is not a JSON object');
    })->with([
        'empty' => ['', true],
        'white space' => [" \n", true],
        'an empty object' => ['{}', true],
        'an object' => ['{"partialSuccess":{}}', true],
        'a web page' => ['<html>Sign in</html>', false],
        'text' => ['ok', false],
        'a list' => ['[]', false],
        'a JSON string' => ['"ok"', false],
        'an object cut short' => ['{"partialSuccess":', false],
    ]);

    it('never prints header values or the query string, even when the server repeats them', function () {
        config(['logging.channels.first' => ($this->channel)(
            ExportStubServer::shared()->url(['status' => 401, 'key' => 'k 12', 'body' => '{"error":"no a\/bc or dset or k 12 or key=k+12 or jane or long-secret-token"}']),
            ['headers' => ['authorization' => 'Bearer a/bc', 'x-set' => 'dset', 'x-key' => 'long-secret-token', 'x-basic' => 'Basic '.base64_encode('jane:pass')]],
        )]);

        Artisan::call('observability-log:export-check');

        expect(Artisan::output())->toContain('HTTP 401 ({"error":"no [redacted] or [redacted] or [redacted] or key=[redacted] or [redacted] or [redacted]"})');
    });
});
