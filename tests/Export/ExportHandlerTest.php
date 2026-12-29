<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\ExportHandler;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use DevtimeLtd\LaravelObservabilityLog\Export\Warnings;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldListProcessor;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;
use Illuminate\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Orchestra\Testbench\Foundation\Application as TestbenchApplication;

class ExportRecordingClient extends Client
{
    /** @var list<string> */
    public array $bodies = [];

    public function __construct(private readonly Reply|Throwable $answer = new Reply(Reply::ACCEPTED, 200))
    {
        parent::__construct('http://127.0.0.1');
    }

    public function send(string $body): Reply
    {
        $this->bodies[] = $body;

        return $this->answer instanceof Throwable ? throw $this->answer : $this->answer;
    }

    /** @return list<list<string>> the messages in each request */
    public function messages(): array
    {
        return array_map(static function (string $body) {
            $entries = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['resourceLogs'];
            $lines = array_merge(...array_map(static fn (array $entry) => $entry['scopeLogs'][0]['logRecords'], $entries));

            return array_map(static fn (array $line) => $line['body']['stringValue'], $lines);
        }, $this->bodies);
    }
}

class ExportOtherProvider extends ServiceProvider
{
    public static string $event;

    public static Closure $listener;

    public function boot(): void
    {
        Event::listen(self::$event, self::$listener);
    }
}

function exportLogger(Client $client, mixed ...$options): Logger
{
    return new Logger('test', [new ExportHandler($client, ...$options)]);
}

function exportAppWithListener(string $event, Closure $listener): Application
{
    ExportOtherProvider::$event = $event;
    ExportOtherProvider::$listener = $listener;

    return TestbenchApplication::create(options: ['extra' => ['providers' => [
        ObservabilityLogServiceProvider::class,
        ExportOtherProvider::class,
    ]]]);
}

function exportWarnings(): string
{
    return file_get_contents(ini_get('error_log'));
}

beforeEach(function () {
    DenyRules::flush();
    Warnings::flush();
    Context::flush();
    $this->errorLog = ini_set('error_log', tempnam(sys_get_temp_dir(), 'export-warnings'));
    config(['observability-log.service.name' => 'shop']);
});

afterEach(function () {
    unlink(ini_get('error_log'));
    ini_set('error_log', $this->errorLog);
});

afterAll(fn () => ExportStubServer::stopShared());

describe('buffering', function () {
    it('holds lines until it is flushed, and sends nothing when it holds none', function () {
        $client = new ExportRecordingClient;
        $logger = exportLogger($client);
        $handler = $logger->getHandlers()[0];

        $handler->flush();
        $logger->info('one');
        $logger->info('two');
        expect($client->bodies)->toBe([]);

        $handler->flush();
        $handler->flush();
        $handler->close();
        expect($client->messages())->toBe([['one', 'two']]);
    });

    it('sends as soon as it holds max_records', function () {
        $client = new ExportRecordingClient;
        $logger = exportLogger($client, maxRecords: 2);

        foreach (['one', 'two', 'three'] as $message) {
            $logger->info($message);
        }

        expect($client->messages())->toBe([['one', 'two']]);
        $logger->close();
        expect($client->messages())->toBe([['one', 'two'], ['three']]);
    });

    it('fills a request up to max_request_bytes and no further', function () {
        $measure = new ExportRecordingClient;
        $logger = exportLogger($measure);
        $logger->info('aaaa', ['service.name' => 'one']);
        $logger->info('bbbb', ['service.name' => 'two']);
        $logger->info('cccc', ['service.name' => 'one']);
        $logger->close();
        $bytes = strlen($measure->bodies[0]);

        foreach ([$bytes => [['aaaa', 'cccc', 'bbbb']], $bytes - 1 => [['aaaa', 'bbbb'], ['cccc']]] as $limit => $expected) {
            $client = new ExportRecordingClient;
            $logger = exportLogger($client, maxRequestBytes: $limit);
            $logger->info('aaaa', ['service.name' => 'one']);
            $logger->info('bbbb', ['service.name' => 'two']);
            $logger->info('cccc', ['service.name' => 'one']);
            $logger->close();

            expect($client->messages())->toBe($expected)
                ->and(max(array_map(strlen(...), $client->bodies)))->toBeLessThanOrEqual($limit);
        }
    });

    it('drops a line over the limit with one warning, and keeps the lines around it', function () {
        $client = new ExportRecordingClient;
        $logger = exportLogger($client, maxRequestBytes: 2000);

        $logger->info('before');
        $logger->info('large', ['text' => str_repeat('x', 2000)]);
        $logger->info('large', ['text' => str_repeat('x', 2000)]);
        $logger->info('after');
        $logger->close();

        expect($client->messages())->toBe([['before', 'after']])
            ->and(substr_count(exportWarnings(), "\n"))->toBe(1)
            ->and(exportWarnings())->toContain('over the request limit of 2000 bytes');
    });

    it('sends a line written after its destructor has run', function () {
        $client = new ExportRecordingClient;
        $logger = exportLogger($client);

        $logger->getHandlers()[0]->__destruct();
        $logger->info('late');

        expect($client->messages())->toBe([['late']]);
    });

    it('discards lines that another process buffered', function () {
        $client = new ExportRecordingClient;
        $logger = exportLogger($client);
        $handler = $logger->getHandlers()[0];
        $inherit = fn () => (new ReflectionProperty($handler, 'process'))->setValue($handler, getmypid() + 1);

        $logger->info('inherited');
        $inherit();
        $handler->flush();
        expect($client->bodies)->toBe([]);

        $logger->info('inherited');
        $inherit();
        $logger->info('own');
        $handler->flush();
        expect($client->messages())->toBe([['own']]);
    });

    it('sends each line once when the process forks', function () {
        $sent = tempnam(sys_get_temp_dir(), 'export-fork');
        $client = new class($sent) extends ExportRecordingClient
        {
            public function __construct(private readonly string $sent)
            {
                parent::__construct();
            }

            public function send(string $body): Reply
            {
                file_put_contents($this->sent, $body."\n", FILE_APPEND);

                return parent::send($body);
            }
        };
        $logger = exportLogger($client);
        $logger->info('parent.line');

        if (($child = pcntl_fork()) === 0) {
            $logger->info('child.line');
            $logger->close();
            posix_kill(getmypid(), SIGKILL);
        }

        pcntl_waitpid($child, $status);
        $logger->close();
        $text = file_get_contents($sent);
        unlink($sent);

        expect(substr_count($text, '"eventName":"parent.line"'))->toBe(1)
            ->and(substr_count($text, '"eventName":"child.line"'))->toBe(1);
    })->skip(! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');

    it('honours its level and lets lines through to the next handler', function () {
        $client = new ExportRecordingClient;
        $next = new TestHandler;
        $logger = new Logger('test', [new ExportHandler($client, level: 'warning'), $next]);

        $logger->info('quiet');
        $logger->warning('loud');
        $logger->close();

        expect($client->messages())->toBe([['loud']])->and($next->getRecords())->toHaveCount(2);
    });
});

it('groups lines by resource, taking the service from the line first', function () {
    $client = new ExportRecordingClient;
    $logger = exportLogger($client);

    $logger->info('one');
    $logger->info('two', ['service.name' => 'billing']);
    $logger->info('three');
    $logger->close();

    $entries = json_decode($client->bodies[0], true)['resourceLogs'];
    $service = static fn (array $entry) => array_column($entry['resource']['attributes'], 'value', 'key')['service.name']['stringValue'];

    expect($client->bodies)->toHaveCount(1)
        ->and(array_map($service, $entries))->toBe(['shop', 'billing'])
        ->and(array_column($entries[0]['scopeLogs'][0]['logRecords'], 'body'))->toBe([['stringValue' => 'one'], ['stringValue' => 'three']])
        ->and($entries[1]['scopeLogs'][0]['logRecords'][0]['attributes'])->toBe([]);
});

it('is not confused by a value that looks like its own request', function () {
    $client = new ExportRecordingClient;
    config(['observability-log.service.name' => '"logRecords":[]']);
    $logger = exportLogger($client);

    $logger->info('"logRecords":[]', ['note' => '"logRecords":[]']);
    $logger->close();

    expect($client->messages())->toBe([['"logRecords":[]']]);
});

it('gives a hand-written exception the standard names, with deny rules on and off', function (array $denied) {
    config(['observability-log.fields.never.fields' => $denied]);
    $client = new ExportRecordingClient;
    $logger = exportLogger($client);

    $logger->error('Payment failed', ['exception' => new RuntimeException('boom')]);
    $logger->close();

    $line = json_decode($client->bodies[0], true)['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];

    expect(array_column($line['attributes'], 'key'))->toBe(['exception.type', 'exception.message', 'exception.stacktrace']);
})->with(['off' => [[]], 'on' => [['password']]]);

describe('flushing', function () {
    beforeEach(function () {
        $this->client = new ExportRecordingClient;
        $this->logger = exportLogger($this->client);
        $this->logger->info('held');
    });

    it('flushes when a unit of work ends', function (Closure $event) {
        Event::dispatch(...$event());

        expect($this->client->messages())->toBe([['held']]);
    })->with([
        'job processed' => [fn () => [new JobProcessed('redis', fakeJob())]],
        'job exception' => [fn () => [new JobExceptionOccurred('redis', fakeJob(), new RuntimeException)]],
        'worker stopping' => [fn () => [new WorkerStopping]],
        'request terminated' => [fn () => ['Laravel\Octane\Events\RequestTerminated']],
        'task terminated' => [fn () => ['Laravel\Octane\Events\TaskTerminated']],
        'tick terminated' => [fn () => ['Laravel\Octane\Events\TickTerminated']],
    ]);

    it('flushes on the worker loop without stopping other listeners or pausing the worker', function () {
        $heard = false;
        Event::listen(Looping::class, function () use (&$heard) {
            $heard = true;
        });

        expect(Event::until(new Looping('redis', 'default')))->toBeNull()
            ->and($heard)->toBeTrue()
            ->and($this->client->messages())->toBe([['held']]);
    });

    it('flushes on the worker loop when another provider\'s listener returns a value', function () {
        $app = exportAppWithListener(Looping::class, fn () => false);

        expect($app['events']->until(new Looping('redis', 'default')))->toBeFalse()
            ->and($this->client->messages())->toBe([['held']]);
    });

    it('flushes when the handler is released', function () {
        $client = $this->client;
        $this->logger = null;

        expect($client->messages())->toBe([['held']]);
    });
});

it('includes a line another provider writes when the job ends', function () {
    $client = new ExportRecordingClient;
    $logger = exportLogger($client);
    $app = exportAppWithListener(JobProcessed::class, fn () => $logger->info('job.done'));

    $app['events']->dispatch(new JobProcessed('redis', fakeJob()));

    expect($client->messages())->toBe([['job.done']]);
});

it('sends what it holds when the process ends', function (string $ending) {
    $server = ExportStubServer::shared();
    $server->forget();

    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__).'/Fixtures/export/process.php', $server->url(), $ending],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    $status = proc_close($process);

    expect($status)->toBe(['return' => 0, 'exit' => 3, 'fatal' => 255][$ending])
        ->and($server->hasReceived())->toBeTrue()
        ->and($server->received()['body'])->toContain('unit.finished');
})->with(['return', 'exit', 'fatal']);

describe('failures', function () {
    it('drops the batch after one attempt, warns once in the error log and writes to no channel', function (array $query, string $warning) {
        config(['logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => ExportStubServer::shared()->url($query)]]);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message;
        });

        foreach (['one', 'two'] as $message) {
            Log::channel('export')->info($message);
            ExportHandler::flushAll();
        }

        ExportStubServer::shared()->forget();
        ExportHandler::flushAll();

        expect(ExportStubServer::shared()->hasReceived())->toBeFalse()
            ->and($logged)->toBe(['one', 'two'])
            ->and(substr_count(exportWarnings(), "\n"))->toBe(1)
            ->and(exportWarnings())->toContain($warning);
    })->with([
        'refused for good' => [['status' => 400, 'body' => '{"message":"bad line"}'], '1 lines were dropped, because the reply was HTTP 400 (bad line).'],
        'try later' => [['status' => 503], '1 lines were dropped, because the reply was HTTP 503.'],
        'hold' => [['status' => 401, 'body' => '{"message":"no token"}'], '1 lines were dropped, because the reply was HTTP 401 (no token).'],
        'some rejected' => [['body' => '{"partialSuccess":{"rejectedLogRecords":"1","errorMessage":"too old"}}'], '1 of 1 lines were rejected (too old).'],
        'accepted with a message' => [['body' => '{"partialSuccess":{"errorMessage":"field dropped"}}'], 'accepted with a warning (field dropped).'],
    ]);

    it('says nothing when the lines are accepted', function () {
        config(['logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => ExportStubServer::shared()->url()]]);

        Log::channel('export')->info('one');
        ExportHandler::flushAll();

        expect(exportWarnings())->toBe('');
    });

    it('warns once for each cause', function () {
        foreach ([400, 400, 503] as $status) {
            $logger = exportLogger(new ExportRecordingClient(new Reply(Reply::FINAL, $status)));
            $logger->info('one');
            $logger->close();
        }

        expect(substr_count(exportWarnings(), "\n"))->toBe(2);
    });

    it('does not throw when nothing is listening', function () {
        config(['logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => 'http://127.0.0.1:'.ExportStubServer::freePort()]]);

        Log::channel('export')->info('one');
        ExportHandler::flushAll();

        expect(exportWarnings())->toContain('there was no reply');
    });

    it('does not throw when sending does', function () {
        $logger = exportLogger(new ExportRecordingClient(new RuntimeException('secret-text')), maxRecords: 1);

        $logger->info('one');

        expect(exportWarnings())->toContain('sending failed with RuntimeException')->not->toContain('secret-text');
    });

    it('drops a line it cannot encode, without repeating the error message', function () {
        config(['observability-log.fields.never.fields' => ['password']]);
        $client = new ExportRecordingClient;
        $logger = exportLogger($client);
        $broken = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new DomainException('secret-text');
            }
        };

        $logger->info('one', ['value' => $broken]);
        $logger->info('two');
        $logger->close();

        expect($client->messages())->toBe([['two']])
            ->and(exportWarnings())->toContain('DomainException')->not->toContain('secret-text');
    });
});

describe('field list', function () {
    it('raises only where the field list is set to throw', function (array $config, string $exception) {
        config(['observability-log.fields.unlisted' => 'throw', ...$config]);
        $client = new ExportRecordingClient;
        $logger = exportLogger($client);

        expect(fn () => $logger->info('one', ['secret' => 'x']))->toThrow($exception);

        $logger->close();
        expect($client->bodies)->toBe([]);
    })->with([
        'denied' => [['observability-log.fields.never.fields' => ['secret']], ForbiddenField::class],
        'unlisted' => [['observability-log.fields.enforce' => true], UnlistedField::class],
    ]);

    it('is not given a second pass by the installer, which still guards other handlers', function () {
        config(['observability-log.fields.never.fields' => ['secret']]);
        $export = new ExportHandler(new ExportRecordingClient);
        $other = new TestHandler;

        FieldList::install(new Logger('test', [$export, $other]));

        expect(fn () => $export->popProcessor())->toThrow(LogicException::class)
            ->and($other->popProcessor())->toBeInstanceOf(FieldListProcessor::class);
    });
});

describe('the connection of another process', function () {
    beforeEach(function () {
        $port = ExportStubServer::freePort();
        $this->requests = tempnam(sys_get_temp_dir(), 'export-connections');
        $this->keepAlive = proc_open([PHP_BINARY, dirname(__DIR__).'/Fixtures/export/keepalive.php', (string) $port, $this->requests], [], $pipes);

        for ($attempt = 0; $attempt < 100 && ! ($open = @fsockopen('127.0.0.1', $port)); $attempt++) {
            usleep(20_000);
        }

        fclose($open);
        $this->logger = exportLogger(new Client("http://127.0.0.1:{$port}"));
        $this->send = function (string $message) {
            $this->logger->info($message);
            $this->logger->getHandlers()[0]->flush();
        };
    });

    afterEach(function () {
        proc_terminate($this->keepAlive, 9);
        proc_close($this->keepAlive);
        unlink($this->requests);
    });

    it('is left open and not used', function () {
        $handler = $this->logger->getHandlers()[0];

        ($this->send)('one');
        ($this->send)('two');
        (new ReflectionProperty($handler, 'process'))->setValue($handler, getmypid() + 1);
        ($this->send)('three');
        ($this->send)('four');

        expect(file_get_contents($this->requests))->toBe("1 closed\n2 request\n2 request\n3 request\n3 request\n");
    });

    it('is still used by the parent after a fork', function () {
        ($this->send)('one');

        if (($child = pcntl_fork()) === 0) {
            ($this->send)('two');
            posix_kill(getmypid(), SIGKILL);
        }

        pcntl_waitpid($child, $status);
        ($this->send)('three');

        expect(preg_grep('/request/', file($this->requests, FILE_IGNORE_NEW_LINES)))
            ->toHaveCount(3)
            ->and(array_values(preg_grep('/request/', file($this->requests, FILE_IGNORE_NEW_LINES))))
            ->toBe(['2 request', '3 request', '2 request']);
    })->skip(! extension_loaded('pcntl') || ! extension_loaded('posix'), 'needs the pcntl and posix extensions');
});

describe('driver', function () {
    it('takes the channel settings over the package settings', function () {
        config([
            'observability-log.export.endpoint' => 'http://127.0.0.1:1',
            'observability-log.export.headers' => 'authorization=package-token',
            'logging.channels.export' => [
                'driver' => ExportHandler::DRIVER,
                'endpoint' => ExportStubServer::shared()->url(),
                'headers' => ['x-own' => 'yes'],
                'level' => 'warning',
            ],
        ]);

        Log::channel('export')->info('quiet');
        Log::channel('export')->warning('loud');
        ExportHandler::flushAll();

        $received = ExportStubServer::shared()->received();

        expect($received['headers'])->toHaveKey('x-own', 'yes')->not->toHaveKey('authorization')
            ->and(gzdecode($received['body']))->toContain('loud')->not->toContain('quiet');
    });

    it('accepts a tap that sets a formatter', function () {
        config(['logging.channels.export' => ['driver' => ExportHandler::DRIVER, 'endpoint' => 'http://127.0.0.1:1']]);

        expect(Log::channel('export')->getLogger()->getHandlers()[0]->setFormatter(new JsonFormatter))->toBeInstanceOf(ExportHandler::class);
    });

    it('refuses to start without an endpoint', function () {
        ExportHandler::forChannel(['driver' => ExportHandler::DRIVER]);
    })->throws(InvalidArgumentException::class, 'has no endpoint');

    it('refuses to start with an endpoint that has no scheme', function (string $transport) {
        config(['logging.channels.lines' => $channel = ['driver' => ExportHandler::DRIVER, 'transport' => $transport, 'endpoint' => 'logs.example.com/v1/logs']]);

        ExportHandler::forChannel($channel);
    })->with(['http', 'spool'])->throws(InvalidArgumentException::class, 'must begin with https:// or http://');
});
