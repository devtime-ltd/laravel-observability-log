<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;
use DevtimeLtd\LaravelObservabilityLog\Deny\QueryString;
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    Context::flush();

    foreach ([RequestSensor::class, OutgoingHttpSensor::class] as $sensor) {
        $sensor::using(null);
        $sensor::extend(null);
        $sensor::message(null);
    }

    config([
        'logging.channels.query' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.requests.channel' => 'query',
        'observability-log.outgoing_http.channel' => 'query',
        'observability-log.outgoing_http.capture_query_string' => true,
    ]);

    Route::middleware(RequestSensor::class)->get('/query', fn () => redirect('/next?token=abc&ok=1'));
});

function queryLine(): array
{
    return Log::channel('query')->getLogger()->getHandlers()[0]->getRecords()[0]->context;
}

it('blanks a listed parameter and keeps the rest byte for byte', function (string $query, string $expected) {
    $names = QueryString::names(['token', 'api_key']);

    expect(QueryString::blank($query, $names))->toBe($expected)
        ->and(QueryString::blank($expected, $names))->toBe($expected)
        ->and(QueryString::blankUrl('https://x.test/a?'.$query, $names))->toBe('https://x.test/a?'.$expected);
})->with([
    'plain' => ['a=1&token=abc&b=%20+x', 'a=1&token=[redacted]&b=%20+x'],
    'any case' => ['ToKeN=abc', 'ToKeN=[redacted]'],
    'repeated' => ['token=a&token=b', 'token=[redacted]&token=[redacted]'],
    'list' => ['token[]=a&token[]=b', 'token[]=[redacted]&token[]=[redacted]'],
    'keyed' => ['token[a]=1&token[b][c]=2', 'token[a]=[redacted]&token[b][c]=[redacted]'],
    'inner key' => ['user[token]=1', 'user[token]=[redacted]'],
    'encoded brackets' => ['token%5B%5D=a', 'token%5B%5D=[redacted]'],
    'encoded name' => ['%74oken=abc', '%74oken=[redacted]'],
    'dot for underscore' => ['api.key=abc', 'api.key=[redacted]'],
    'other names' => ['token_count=3&mytoken=4&q=token', 'token_count=3&mytoken=4&q=token'],
    'no value' => ['token&a=1', 'token&a=1'],
    'equals in the value' => ['token=a=b&c=d', 'token=[redacted]&c=d'],
    'separators in the value' => ['token=a;b?c&d=1', 'token=[redacted]&d=1'],
    'second question mark' => ['a=1?token=abc', 'a=1?token=[redacted]'],
    'semicolons' => ['a=1;token=abc', 'a=1;token=[redacted]'],
    'escaped ampersand' => ['a=1&amp;token=abc', 'a=1&amp;token=[redacted]'],
    'empty name' => ['&&=token=abc', '&&=token=[redacted]'],
    'bad encoding' => ['%zz=1&%=2&token=%f%', '%zz=1&%=2&token=[redacted]'],
    'invalid utf-8' => ["\xff=1&token=\xfe", "\xff=1&token=[redacted]"],
    'open bracket' => ['token[=abc', 'token[=[redacted]'],
    'null byte' => ['token%00=abc', 'token%00=[redacted]'],
    'encoded equals' => ['token%3Dabc', 'token%3D[redacted]'],
    'nested address' => ['next=%2Fa%3Ftoken%3Dabc%26b%3D1&c=2', 'next=%2Fa%3Ftoken%3D[redacted]&c=2'],
    'fragment' => ['a=1#token=abc', 'a=1#token=[redacted]'],
]);

it('never touches the address itself', function (string $url, string $expected) {
    expect(QueryString::blankUrl($url, QueryString::names(['token'])))->toBe($expected);
})->with([
    ['https://x.test/token=1/a', 'https://x.test/token=1/a'],
    ['https://x.test/a#token=abc', 'https://x.test/a#token=[redacted]'],
    ['https://x.test/a&token=abc', 'https://x.test/a&token=[redacted]'],
    ['', ''],
]);

it('blanks a 100 KB query string quickly', function (string $unit) {
    $start = hrtime(true);
    QueryString::blank(str_repeat($unit, intdiv(102400, strlen($unit))), QueryString::names(['token']));

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0);
})->with(['a', '=', '&', '[', '%3F', 'a=1&', 'token=1&']);

it('blanks every field of a request line that holds a URL or a query string', function (string $naming, array $keys) {
    config(['observability-log.naming' => $naming, 'observability-log.fields.never.query_parameters' => ['token']]);

    $this->get('/query?a=1&token=abc', ['Referer' => 'https://x.test/?token=abc']);

    [$url, $query] = $keys;
    expect(queryLine()[$url])->toBe('http://localhost/query?a=1&token=[redacted]')
        ->and(queryLine()[$query])->toBe('a=1&token=[redacted]')
        ->and(queryLine()['referer'])->toBe('https://x.test/?token=[redacted]')
        ->and(queryLine()['redirect_to'])->toEndWith('/next?token=[redacted]&ok=1')
        ->and(json_encode(queryLine()))->not->toContain('abc');
})->with([['legacy', ['url', 'query_string']], ['otel', ['url.full', 'url.query']]]);

it('blanks an outgoing request, its failure message included', function () {
    config(['observability-log.fields.never.query_parameters' => ['token']]);

    $request = new Illuminate\Http\Client\Request(new GuzzleHttp\Psr7\Request('GET', 'https://api.test/v1?token=abc&b=2'));
    OutgoingHttpSensor::recordSending(new Illuminate\Http\Client\Events\RequestSending($request));
    OutgoingHttpSensor::recordConnectionFailed(new Illuminate\Http\Client\Events\ConnectionFailed(
        $request,
        new Illuminate\Http\Client\ConnectionException('cURL error 6 for https://api.test/v1?token=abc&b=2'),
    ));

    expect(queryLine()['url'])->toBe('https://api.test/v1?token=[redacted]&b=2')
        ->and(queryLine()['query_string'])->toBe('token=[redacted]&b=2')
        ->and(queryLine()['exception']['message'])->toBe('cURL error 6 for https://api.test/v1?token=[redacted]&b=2');
});

it('blanks addresses quoted in message text', function (string $text, string $expected) {
    $names = QueryString::names(['token']);

    expect(QueryString::blankText($text, $names))->toBe($expected)
        ->and(QueryString::blankText($expected, $names))->toBe($expected)
        ->and(QueryString::blankText($text, []))->toBe($text);
})->with([
    ['Failed for https://x.test/a?b=1&token=abc after 3 ms', 'Failed for https://x.test/a?b=1&token=[redacted] after 3 ms'],
    ['Two: https://x.test/?token=a and x.test/v1?token=b', 'Two: https://x.test/?token=[redacted] and x.test/v1?token=[redacted]'],
    ['{"url":"https:\/\/x.test\/?token=abc","n":1}', '{"url":"https:\/\/x.test\/?token=[redacted]","n":1}'],
    ['token=abc is prose. Really? Yes #1', 'token=abc is prose. Really? Yes #1'],
    ["\xff ?token=\xfe b", "\xff ?token=[redacted] b"],
]);

it('blanks a 100 KB message quickly', function (string $unit) {
    $start = hrtime(true);
    QueryString::blankText(str_repeat($unit, intdiv(102400, strlen($unit))), QueryString::names(['token']));

    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0);
})->with(['a', 'https://', '?', '? ', '?token=a ', '#0 a ']);

it('blanks the exception message of every line that carries one', function (string $naming, string $kind, array $entry, array $expected) {
    config(['observability-log.naming' => $naming, 'observability-log.fields.never.query_parameters' => ['token']]);

    expect(Pipeline::process($kind, $kind, $entry))->toBe($expected);
})->with(function () {
    $raw = 'cURL error 6 for https://x.test/?token=abc';
    $blanked = 'cURL error 6 for https://x.test/?token=[redacted]';
    $chain = ['message' => $raw, 'previous' => [['class' => 'E', 'message' => $raw], ['class' => 'F', 'message' => $raw]]];
    $previous = [['class' => 'E', 'message' => $blanked], ['class' => 'F', 'message' => $blanked]];

    yield 'error.exception' => ['legacy', 'error.exception', $chain, ['message' => $blanked, 'previous' => $previous]];
    yield 'error.exception otel' => ['otel', 'error.exception', $chain, ['exception.message' => $blanked, 'previous' => $previous]];

    foreach (['job.attempt', 'schedule.task', 'http.outgoing'] as $kind) {
        yield $kind => ['legacy', $kind, ['exception' => ['message' => $raw]], ['exception' => ['message' => $blanked]]];
        yield $kind.' otel' => ['otel', $kind, ['exception' => ['message' => $raw]], ['exception.message' => $blanked]];
    }
});

it('changes nothing while no parameter is named', function () {
    $this->get('/query?token=abc&b=%zz', ['Referer' => 'https://x.test/?token=abc']);

    expect(queryLine()['query_string'])->toContain('token=abc')
        ->and(queryLine()['referer'])->toBe('https://x.test/?token=abc');

    config(['observability-log.fields.never.fields' => ['email']]);
    $entry = ['message' => 'for https://x.test/?token=abc', 'url' => 'https://x.test/?token=abc&&%zz', 'query_string' => 'token=abc&&%zz'];

    expect(FieldList::filter('m', $entry))->toBe($entry);
});

it('blanks before the value patterns run, and does not throw', function () {
    config(['observability-log.fields.unlisted' => 'throw', 'observability-log.fields.never.use' => [CommonSecrets::class]]);

    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0In0.c2ln';

    expect(FieldList::filter('m', ['url' => 'https://x.test/?code='.$jwt.'&a=1']))->toBe(['url' => 'https://x.test/?code=[redacted]&a=1']);
});

it('blanks and still cuts a long referer header', function () {
    config([
        'observability-log.capture_headers' => true,
        'observability-log.header_value_max_length' => 40,
        'observability-log.fields.never.use' => [CommonSecrets::class],
    ]);

    $jwt = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0In0.c2ln';
    $this->get('/query', ['Referer' => 'https://x.test/?code='.$jwt.'&long='.str_repeat('a', 90)]);

    expect(queryLine()['headers']['referer'])->toBe('https://x.test/?code=[redacted]&long=aaa');
});
