<?php

[, $port, $log] = $argv;

$server = stream_socket_server("tcp://127.0.0.1:{$port}");
$connections = [];
$buffers = [];
$next = 1;

while (true) {
    $ready = [$server, ...$connections];
    $none = null;
    stream_select($ready, $none, $none, null);

    foreach ($ready as $stream) {
        if ($stream === $server) {
            $connections[$next] = stream_socket_accept($server);
            $buffers[$next++] = '';

            continue;
        }

        $id = array_search($stream, $connections, true);
        $chunk = fread($stream, 65536);

        if ($chunk === '' || $chunk === false) {
            file_put_contents($log, "{$id} closed\n", FILE_APPEND);
            unset($connections[$id]);

            continue;
        }

        $buffers[$id] .= $chunk;
        [$head, $body] = explode("\r\n\r\n", $buffers[$id], 2) + [1 => null];

        if ($body !== null && preg_match('/content-length: (\d+)/i', $head, $match) === 1 && strlen($body) >= (int) $match[1]) {
            file_put_contents($log, "{$id} request\n", FILE_APPEND);
            $buffers[$id] = '';
            fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
        }
    }
}
