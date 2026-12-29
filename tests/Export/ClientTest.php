<?php

use DevtimeLtd\LaravelObservabilityLog\Export\Client;
use DevtimeLtd\LaravelObservabilityLog\Export\Reply;
use DevtimeLtd\LaravelObservabilityLog\Tests\Support\ExportStubServer;

function exportReply(array $query, array $headers = []): Reply
{
    return (new Client(ExportStubServer::shared()->url($query), $headers))->send('{"resourceLogs":[]}');
}

afterAll(fn () => ExportStubServer::stopShared());

it('sorts each status into what to do next', function (int $status, string $outcome, ?int $wait) {
    $reply = exportReply(['status' => $status, 'body' => '{"code":3,"message":"the reason"}']);

    expect($reply->outcome)->toBe($outcome)
        ->and($reply->status)->toBe($status)
        ->and($reply->wait)->toBe($wait)
        ->and($reply->rejected)->toBe(0)
        ->and($reply->message)->toBe($outcome === Reply::ACCEPTED ? null : 'the reason')
        ->and([$reply->isAccepted(), $reply->shouldRetry(), $reply->shouldHold(), $reply->isFinal()])->toBe([
            $outcome === Reply::ACCEPTED,
            $outcome === Reply::RETRY,
            $outcome === Reply::HOLD,
            $outcome === Reply::FINAL,
        ]);
})->with([
    [200, Reply::ACCEPTED, null],
    [202, Reply::ACCEPTED, null],
    [408, Reply::RETRY, null],
    [429, Reply::RETRY, null],
    [430, Reply::RETRY, null],
    [500, Reply::RETRY, null],
    [502, Reply::RETRY, null],
    [503, Reply::RETRY, null],
    [504, Reply::RETRY, null],
    [401, Reply::HOLD, 300],
    [403, Reply::HOLD, 300],
    [400, Reply::FINAL, null],
    [404, Reply::FINAL, null],
    [413, Reply::FINAL, null],
    [415, Reply::FINAL, null],
    [501, Reply::FINAL, null],
]);

it('reports what a successful reply says was rejected', function (string $body, int $rejected, ?string $message) {
    $reply = exportReply(['body' => $body]);

    expect($reply->isAccepted())->toBeTrue()
        ->and($reply->rejected)->toBe($rejected)
        ->and($reply->message)->toBe($message);
})->with([
    'count as a number' => ['{"partialSuccess":{"rejectedLogRecords":3,"errorMessage":"too old"}}', 3, 'too old'],
    'count as a string' => ['{"partialSuccess":{"rejectedLogRecords":"3","errorMessage":"too old"}}', 3, 'too old'],
    'message without a count' => ['{"partialSuccess":{"errorMessage":"field dropped"}}', 0, 'field dropped'],
    'count without a message' => ['{"partialSuccess":{"rejectedLogRecords":"2"}}', 2, null],
    'empty partial success' => ['{"partialSuccess":{}}', 0, null],
    'null partial success' => ['{"partialSuccess":null}', 0, null],
    'negative count' => ['{"partialSuccess":{"rejectedLogRecords":-1}}', 0, null],
    'count that is not a number' => ['{"partialSuccess":{"rejectedLogRecords":"many"}}', 0, null],
    'empty body' => ['', 0, null],
    'body that is not JSON' => ['<p>ok</p>', 0, null],
]);

it('reads Retry-After in seconds', function (string $value, ?int $wait) {
    expect(exportReply(['status' => 429, 'headers' => ["Retry-After: {$value}"]])->wait)->toBe($wait);
})->with([
    ['17', 17],
    ['0', 0],
    ['300', 300],
    ['301', 300],
    ['99999999999999999999999', 300],
    ['-5', null],
    ['tomorrow', null],
]);

it('reads Retry-After as a date', function (string $format) {
    $reply = exportReply(['status' => 503, 'headers' => ['Retry-After: '.gmdate($format, time() + 120)]]);

    expect($reply->wait)->toBeGreaterThanOrEqual(110)->toBeLessThanOrEqual(120);
})->with([
    'current form' => 'D, d M Y H:i:s \G\M\T',
    'obsolete form with a short year' => 'l, d-M-y H:i:s \G\M\T',
    'obsolete form without a zone' => 'D M j H:i:s Y',
]);

it('caps a far date and floors a past one', function (int $offset, int $wait) {
    $reply = exportReply(['status' => 503, 'headers' => ['Retry-After: '.gmdate('D, d M Y H:i:s \G\M\T', time() + $offset)]]);

    expect($reply->wait)->toBe($wait);
})->with([[86400, 300], [-86400, 0]]);

it('retries when the connection is refused', function () {
    $reply = (new Client('http://127.0.0.1:'.ExportStubServer::freePort().'/v1/logs'))->send('{}');

    expect($reply->shouldRetry())->toBeTrue()
        ->and($reply->status)->toBeNull()
        ->and($reply->wait)->toBeNull()
        ->and($reply->message)->not->toBeNull();
});

it('retries when the connection is dropped before a reply', function () {
    $server = ExportStubServer::start();

    try {
        $reply = (new Client($server->url(['drop' => 1])))->send('{}');
    } finally {
        $server->stop();
    }

    expect($reply->shouldRetry())->toBeTrue()
        ->and($reply->status)->toBeNull();
});

it('goes by the status when the reply is cut short', function () {
    $reply = exportReply(['body' => '{"partial', 'headers' => ['Content-Length: 500']]);

    expect($reply->isAccepted())->toBeTrue()
        ->and($reply->status)->toBe(200);
});

it('gives up after the timeout', function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $started = microtime(true);

    $reply = (new Client('http://'.stream_socket_get_name($socket, false), timeout: 200))->send('{}');

    $elapsed = microtime(true) - $started;
    fclose($socket);

    expect($reply->shouldRetry())->toBeTrue()
        ->and($reply->status)->toBeNull()
        ->and($elapsed)->toBeGreaterThan(0.15)->toBeLessThan(1.5);
});

it('does not follow a redirect', function () {
    $server = ExportStubServer::shared();

    $reply = exportReply(['status' => 307, 'headers' => ['Location: '.$server->url(['status' => 200])]]);

    expect($reply->isFinal())->toBeTrue()
        ->and($reply->status)->toBe(307);
});

it('stops reading an oversized reply', function (int $status, string $outcome) {
    $before = memory_get_peak_usage();

    $reply = exportReply(['status' => $status, 'bytes' => 32 * 1024 * 1024]);

    expect($reply->outcome)->toBe($outcome)
        ->and($reply->status)->toBe($status)
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1024 * 1024);
})->with([[200, Reply::ACCEPTED], [400, Reply::FINAL]]);

it('gzips the body unless told not to', function (string $compression, ?string $encoding) {
    $server = ExportStubServer::shared();
    $body = '{"resourceLogs":["'.str_repeat('é', 1024 * 1024).'"]}';

    (new Client($server->url(), compression: $compression))->send($body);

    $received = $server->received();

    expect($received['method'])->toBe('POST')
        ->and($received['headers']['content-type'])->toBe('application/json')
        ->and($received['headers']['content-encoding'] ?? null)->toBe($encoding)
        ->and($received['headers'])->not->toHaveKey('expect')
        ->and(($encoding === null ? $received['body'] : gzdecode($received['body'])) === $body)->toBeTrue();
})->with([['gzip', 'gzip'], ['none', null]]);

it('sends the configured headers and its own', function () {
    $server = ExportStubServer::shared();

    (new Client($server->url(), [
        'authorization' => 'Bearer secret-token',
        'x-dataset' => 'lines',
        'Content-Type' => 'text/plain',
        'user-agent' => 'something else',
    ]))->send('{}');

    $headers = $server->received()['headers'];

    expect($headers['authorization'])->toBe('Bearer secret-token')
        ->and($headers['x-dataset'])->toBe('lines')
        ->and($headers['content-type'])->toBe('application/json')
        ->and($headers['user-agent'])->toMatch('#\Adevtime-ltd-laravel-observability-log/[\w.+-]+\z#');
});

it('removes header values a server repeats in its message', function () {
    $reply = exportReply(
        ['status' => 401, 'body' => '{"message":"secret-token is not valid (Bearer secret-token)"}'],
        ['authorization' => 'Bearer secret-token'],
    );

    expect($reply->message)->toBe('[redacted] is not valid ([redacted])');
});

it('removes credentials in every form a server may repeat them in', function (array $headers, string $body, ?string $expected = null) {
    $message = exportReply(['status' => 400, 'body' => $body], $headers)->message;

    expect($message)->toBe($expected ?? 'bad [redacted] sent');
})->with([
    'JSON-escaped' => [['authorization' => 'Bearer abc/def+123=='], '{"error":"bad abc\/def+123== sent"}', '{"error":"bad [redacted] sent"}'],
    'JSON with escaped symbols' => [['authorization' => 'Bearer abc&def'], '{"error":"bad abc\u0026def sent"}', '{"error":"bad [redacted] sent"}'],
    'JSON with escaped letters' => [['x-key' => 'clé/123'], '{"error":"bad cl\u00e9\/123 sent"}', '{"error":"bad [redacted] sent"}'],
    'percent-encoded' => [['authorization' => 'Bearer abc/def+123=='], 'bad abc%2Fdef%2B123%3D%3D sent'],
    'percent-encoded in lower case' => [['authorization' => 'Bearer abc/def+123=='], 'bad abc%2fdef%2b123%3d%3d sent'],
    'form-encoded' => [['x-key' => 'abc def/1'], 'bad abc+def%2F1 sent'],
    'four characters' => [['x-pin' => '1234'], 'bad 1234 sent'],
    'the longer of two that overlap' => [['x-a' => 'abcd', 'x-b' => 'abcdefgh'], 'bad abcdefgh sent'],
    'one of several parts' => [['authorization' => 'ApiKey key="TOKEN12345", id=9'], 'bad TOKEN12345 sent'],
    'one of a list' => [['x-keys' => "k1=TOKEN12345;k2='OTHER12345'"], 'bad OTHER12345 sent'],
    'after a colon' => [['authorization' => 'tenant:TOKEN12345'], 'bad TOKEN12345 sent'],
    'Basic, whole' => [['authorization' => 'Basic '.base64_encode('jane:hunter22')], 'bad jane:hunter22 sent'],
    'Basic, user' => [['authorization' => 'basic '.base64_encode('jane:hunter22')], 'bad jane sent'],
    'Basic, password' => [['authorization' => 'Basic '.base64_encode('jane:hunter22')], 'bad hunter22 sent'],
    'Basic, encoded' => [['authorization' => 'Basic '.base64_encode('jane:hunter22')], 'bad '.base64_encode('jane:hunter22').' sent'],
]);

it('removes the credentials in its endpoint', function (string $body) {
    $endpoint = str_replace('://', '://jane%40x:hunter%2F22@', ExportStubServer::shared()->url(['status' => 400, 'key' => 'a/b c+1', 'body' => "bad {$body} sent"]));

    expect((new Client($endpoint))->send('{}')->message)->toBe('bad [redacted] sent');
})->with([
    'query value' => 'a/b c+1',
    'query value, percent-encoded' => 'a%2Fb%20c%2B1',
    'query value, form-encoded' => 'a%2Fb+c%2B1',
    'query value, JSON-escaped' => 'a\/b c+1',
    'user' => 'jane@x',
    'user, encoded' => 'jane%40x',
    'password' => 'hunter/22',
    'password, encoded' => 'hunter%2F22',
    'the header made from them' => base64_encode('jane@x:hunter/22'),
]);

it('removes a credential before it cuts the message', function () {
    $reply = exportReply(['status' => 400, 'body' => str_repeat('x', 495).'long-secret-token'], ['x-key' => 'long-secret-token']);

    expect($reply->message)->toBe(str_repeat('x', 495).'[reda');
});

it('returns a plain text message as one short line', function () {
    expect(exportReply(['status' => 400, 'body' => "request\r\n  too\tlarge\n"])->message)->toBe('request too large')
        ->and(exportReply(['status' => 400, 'body' => "bad \xFF byte"])->message)->toBe('bad ? byte')
        ->and(mb_strlen(exportReply(['status' => 400, 'body' => str_repeat('é', 900)])->message))->toBe(500);
});

it('refuses a header that would break the request, without repeating its value', function (array $headers) {
    try {
        new Client('http://127.0.0.1', $headers);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->not->toContain('secret');

        return;
    }

    $this->fail('The header was accepted.');
})->with([
    'line break in the value' => [['authorization' => "secret\r\nx-other: 1"]],
    'space in the name' => [['bad name' => 'secret']],
]);

it('refuses an endpoint that does not begin with a scheme it speaks, without repeating it', function (string $endpoint) {
    try {
        new Client($endpoint);
    } catch (InvalidArgumentException $e) {
        expect($e->getMessage())->toContain('must begin with https:// or http://')->not->toContain('secret');

        return;
    }

    $this->fail('The endpoint was accepted.');
})->with(['logs.example.com/v1/logs?key=secret', '//logs.example.com', 'ftp://logs.example.com', 'https:/logs.example.com', 'https://', '']);

it('takes an endpoint with either scheme, in any case', function (string $endpoint) {
    expect(new Client($endpoint))->toBeInstanceOf(Client::class);
})->with(['http://127.0.0.1:4318', 'HTTPS://logs.example.com/v1/logs']);
