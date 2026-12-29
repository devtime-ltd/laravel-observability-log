<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use DevtimeLtd\LaravelObservabilityLog\Export\Spool;
use DevtimeLtd\LaravelObservabilityLog\Export\SpoolShipper;
use DevtimeLtd\LaravelObservabilityLog\Export\Warnings;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportSpoolFiles;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ScriptedExportClient;
use Illuminate\Support\Facades\Log;
use Monolog\Logger;

uses(ExportSpoolFiles::class);

beforeEach(function () {
    Warnings::flush();
    $this->startSpool();
});

afterEach(fn () => $this->endSpool());

afterAll(fn () => ExportStubServer::stopShared());

it('adds one line of text for each entry', function () {
    $this->spool()->append([$this->entry('one', 'two'), $this->entry('three')], [2, 1]);
    $this->spool()->append([$this->entry('four')], [1]);
    $this->spool()->append([], []);

    expect(file_get_contents($this->spoolDirectory.'/export.ndjson'))
        ->toBe(Spool::encode($this->entry('one', 'two'), 2).Spool::encode($this->entry('three'), 1).Spool::encode($this->entry('four'), 1))
        ->and($this->warnings())->toBe('');
});

it('creates the directory', function () {
    $directory = $this->spoolDirectory.'/a/b';

    (new Spool($directory.'/', 'export'))->append([$this->entry('one')], [1]);

    expect(is_file($directory.'/export.ndjson'))->toBeTrue();

    unlink($directory.'/export.ndjson');
    rmdir($directory);
    rmdir(dirname($directory));
});

describe('permissions', function () {
    beforeEach(function () {
        $this->private = $this->spoolDirectory.'-private';
        $this->mode = fn (string $path) => decoct(fileperms($path) & 0777);
        $this->umask = umask(0022);
    });

    afterEach(function () {
        umask($this->umask);

        if (is_dir($this->private)) {
            array_map(unlink(...), glob($this->private.'/{,.}*[!.]', GLOB_BRACE));
            rmdir($this->private);
        }
    });

    it('gives what it creates the mode it is set to', function (array $mode, string $directory, string $file, int $umask) {
        umask($umask);
        $spool = new Spool($this->private, 'export', ...$mode);
        $spool->append([$this->entry('a')], [1]);
        $modes = [($this->mode)($this->private), ($this->mode)($spool->live)];
        $spool->append([$this->entry('b')], [1]);
        $client = new ScriptedExportClient([new Reply(Reply::ACCEPTED, 200), new Reply(Reply::RETRY, 503)]);

        (new SpoolShipper($spool, $client, maxRecords: 1))->ship();

        expect($modes)->toBe([$directory, $file])
            ->and(($this->mode)($spool->lockPath()))->toBe($file)
            ->and(($this->mode)($spool->claimed()[0].'.offset'))->toBe($file);
    })->with([
        'the default' => [[], '700', '600'],
        'one group' => [['fileMode' => 0660], '770', '660'],
        'a group that reads' => [['fileMode' => 0640], '750', '640'],
    ])->with(['an open umask' => 0, 'the usual umask' => 0022, 'a closed umask' => 0077]);

    it('leaves the mode of what exists alone', function () {
        mkdir($this->private);
        chmod($this->private, 0755);
        $spool = new Spool($this->private, 'export');
        touch($spool->live);
        chmod($spool->live, 0644);

        $spool->append([$this->entry('a')], [1]);

        expect(($this->mode)($this->private))->toBe('755')->and(($this->mode)($spool->live))->toBe('644');
    });
});

it('keeps channel names apart in file names', function () {
    $names = ['a.b', 'a_b', 'a/b', 'a%2Eb', 'a'];
    $files = array_map(fn (string $name) => (new Spool('/spool', $name))->live, $names);

    expect(array_unique($files))->toHaveCount(5)
        ->and(array_unique(array_map(dirname(...), $files)))->toBe(['/spool']);
});

it('drops what would take the file over its limit, with one warning', function () {
    $spool = $this->spool(strlen(Spool::encode($this->entry('one'), 1)));

    foreach (['one', 'two', 'six'] as $message) {
        $spool->append([$this->entry($message)], [1]);
    }

    expect(file_get_contents($spool->live))->toBe(Spool::encode($this->entry('one'), 1))
        ->and(substr_count($this->warnings(), "\n"))->toBe(1)
        ->and($this->warnings())->toContain('1 lines were dropped')->toContain('observability-log:export-daemon');
});

it('does not throw when the directory cannot be created', function () {
    touch($this->spoolDirectory.'/file');

    (new Spool($this->spoolDirectory.'/file/spool', 'export'))->append([$this->entry('one')], [1]);

    expect($this->warnings())->toContain('the directory cannot be created');
});

it('starts a new line after a write that was cut short', function () {
    file_put_contents($this->spool()->live, '1 90 {"scopeLogs":[{"logRec');

    $this->spool()->append([$this->entry('one')], [1]);

    $client = new ScriptedExportClient;
    (new SpoolShipper($this->spool(), $client))->ship();

    expect($client->accepted)->toBe(['one']);
});

describe('a claim during an append', function () {
    it('does not lose a line when the file is claimed, sent and deleted between the open and the lock', function () {
        $client = new ScriptedExportClient;
        $shipper = new SpoolShipper($this->spool(), $client);
        $between = function () use ($shipper) {
            $shipper->ship();
        };
        $spool = new class($this->spoolDirectory, 'export', $between) extends Spool
        {
            public int $opened = 0;

            public function __construct(string $directory, string $name, private Closure $between)
            {
                parent::__construct($directory, $name);
            }

            protected function open()
            {
                $handle = parent::open();

                if (++$this->opened === 1) {
                    ($this->between)();
                }

                return $handle;
            }
        };
        $this->spool()->append([$this->entry('before')], [1]);

        $spool->append([$this->entry('late')], [1]);

        expect($client->accepted)->toBe(['before'])->and($spool->opened)->toBe(2);

        $shipper->ship();

        expect($client->accepted)->toBe(['before', 'late'])->and($this->spoolFiles())->toBe([]);
    });

    it('waits for a writer that locked the file before the claim', function () {
        $this->spool()->append([$this->entry('before')], [1]);
        $writer = proc_open(
            [PHP_BINARY, dirname(__DIR__).'/Fixtures/export/hold.php', $this->spool()->live, $this->line('late')],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        expect(fgets($pipes[1]))->toBe("locked\n");

        $client = new ScriptedExportClient;
        (new SpoolShipper($this->spool(), $client))->ship();
        proc_close($writer);

        expect($client->accepted)->toBe(['before', 'late']);
    });

    it('sends every line once while several processes write', function () {
        $writers = [];

        foreach (['a', 'b', 'c'] as $prefix) {
            $writers[] = proc_open([PHP_BINARY, dirname(__DIR__).'/Fixtures/export/append.php', $this->spoolDirectory, $prefix, '2000'], [], $pipes);
        }

        $client = new ScriptedExportClient;
        $shipper = new SpoolShipper($this->spool(), $client);

        do {
            $running = array_filter($writers, fn ($writer) => proc_get_status($writer)['running']);
            $shipper->ship();
        } while ($running !== []);

        array_map(proc_close(...), $writers);

        expect($client->accepted)->toHaveCount(6000)
            ->and(array_unique($client->accepted))->toHaveCount(6000);
    });
});

describe('the driver', function () {
    beforeEach(function () {
        $this->channel = [
            'driver' => ExportHandler::DRIVER,
            'endpoint' => ExportStubServer::shared()->url(['token' => 'query-secret']),
            'headers' => ['authorization' => 'Bearer header-secret'],
            'transport' => 'spool',
            'spool_path' => $this->spoolDirectory,
        ];
        ExportStubServer::shared()->forget();
    });

    it('writes to the spool, sends nothing and keeps the token out of the file', function () {
        config(['logging.channels.export' => $this->channel]);

        Log::channel('export')->info('one', ['empty' => ['x' => null]]);
        Log::channel('export')->info('two', ['service.name' => 'billing']);
        ExportHandler::flushAll();

        $text = file_get_contents($this->spoolDirectory.'/export.ndjson');

        expect(substr_count($text, "\n"))->toBe(2)
            ->and($text)->not->toContain('secret')
            ->and(ExportStubServer::shared()->hasReceived())->toBeFalse();

        $client = new ScriptedExportClient;
        (new SpoolShipper($this->spool(), $client))->ship();

        expect($client->accepted)->toBe(['one', 'two'])
            ->and($client->bodies[0])->toBe('{"resourceLogs":['.implode(',', array_map(fn (string $line) => Spool::decode($line)[0], explode("\n", trim($text)))).']}')->toContain('"value":{}');
    });

    it('keeps denied resource attributes out of the file', function (array $rule) {
        config([
            'logging.channels.export' => $this->channel,
            'observability-log.export.resource_attributes' => ['cloud.region' => 'forbidden-text', 'team' => 'kept-text'],
            ...$rule,
        ]);
        DenyRules::flush();

        Log::channel('export')->info('one');
        ExportHandler::flushAll();

        expect(file_get_contents($this->spoolDirectory.'/export.ndjson'))
            ->toContain('kept-text')
            ->not->toContain('forbidden-text')
            ->not->toContain('cloud.region');
    })->with([
        'by name' => [['observability-log.fields.never.fields' => ['cloud.region']]],
        'by value' => [['observability-log.fields.never.values' => ['/forbidden-text/']]],
    ]);

    it('gives each channel its own file in a shared directory', function () {
        config([
            'logging.channels.first' => [...$this->channel, 'endpoint' => 'http://127.0.0.1:1'],
            'logging.channels.second' => [...$this->channel, 'endpoint' => 'http://127.0.0.1:2'],
        ]);

        Log::channel('first')->info('one');
        Log::channel('second')->info('two');
        ExportHandler::flushAll();

        expect($this->spoolFiles())->toBe(['first.ndjson', 'second.ndjson'])
            ->and(file_get_contents($this->spoolDirectory.'/first.ndjson'))->toContain('"one"')->not->toContain('"two"');
    });

    it('refuses a channel that is not in the logging config', function () {
        ExportHandler::forChannel($this->channel);
    })->throws(InvalidArgumentException::class, 'needs a channel listed in config/logging.php');

    it('writes the same request as sending directly', function () {
        $send = function (Client|Spool $transport) {
            $logger = new Logger('test', [new ExportHandler($transport)]);
            $logger->info('one', ['n' => 1.0, 'list' => [], 'service.name' => 'a']);
            $logger->info('two', ['service.name' => 'b']);
            $logger->close();
        };
        $direct = new ScriptedExportClient;
        $spooled = new ScriptedExportClient;

        $send($direct);
        $send($this->spool());
        (new SpoolShipper($this->spool(), $spooled))->ship();

        $withoutTimes = fn (string $body) => preg_replace('/"(observedT|t)imeUnixNano":"\d+"/', '', $body);

        expect($withoutTimes($spooled->bodies[0]))->toBe($withoutTimes($direct->bodies[0]));
    });
});
