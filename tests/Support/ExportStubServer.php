<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests\Support;

use RuntimeException;

class ExportStubServer
{
    private static ?self $shared = null;

    /** @var resource */
    private $process;

    private function __construct(private readonly int $port, private readonly string $received)
    {
        $this->process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__).'/Fixtures/export/server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['EXPORT_STUB_RECEIVED' => $received] + getenv(),
        );
    }

    public static function start(): self
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $server = new self(self::freePort(), tempnam(sys_get_temp_dir(), 'export'));

            if ($server->accepts()) {
                return $server;
            }

            $server->stop();
        }

        throw new RuntimeException('The stub server did not start.');
    }

    public static function shared(): self
    {
        return self::$shared ??= self::start();
    }

    public static function stopShared(): void
    {
        self::$shared?->stop();
        self::$shared = null;
    }

    /** The body is kept out of the address, where it would count as one of the endpoint's credentials. The last call decides it. */
    public function url(array $query = []): string
    {
        file_put_contents($this->received.'.body', $query['body'] ?? '');
        unset($query['body']);

        return "http://127.0.0.1:{$this->port}/v1/logs?".http_build_query($query);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    public function forget(): void
    {
        file_put_contents($this->received, '');
    }

    public function hasReceived(): bool
    {
        return file_get_contents($this->received) !== '';
    }

    public function received(): array
    {
        $received = json_decode(file_get_contents($this->received), true);
        $received['body'] = base64_decode($received['body']);

        return $received;
    }

    public function stop(): void
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
        @unlink($this->received);
        @unlink($this->received.'.body');
    }

    private function accepts(): bool
    {
        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
            if ($socket = @fsockopen('127.0.0.1', $this->port, timeout: 0.2)) {
                fclose($socket);

                return true;
            }

            usleep(10_000);
        }

        return false;
    }
}
