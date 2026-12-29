<?php

namespace DevtimeLtd\LaravelObservabilityLog\Tests;

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;
use DevtimeLtd\LaravelObservabilityLog\RequestSensor;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class DefaultNamingTest extends TestCase
{
    private const OTEL = [
        'http.request' => ['http.request.method', 'http.response.status_code', 'url.full', 'url.path', 'http.route', 'client.address', 'user.id'],
        'http.outgoing' => ['http.request.method', 'http.response.status_code', 'url.full', 'server.address', 'url.path'],
        'error.exception' => ['exception.type', 'exception.message', 'exception.stacktrace', 'code.file.path', 'code.line.number'],
    ];

    private const LEGACY = [
        'http.request' => ['method', 'status', 'url', 'path', 'ip', 'user_id'],
        'http.outgoing' => ['method', 'status', 'url', 'host', 'path'],
        'error.exception' => ['class', 'message', 'trace', 'file', 'line'],
    ];

    protected function defineEnvironment($app): void
    {
        // Does not call the parent, which sets legacy naming.
    }

    protected function defineRoutes($router): void
    {
        $router->middleware(RequestSensor::class)->get('/users/{id}', fn () => 'ok');
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([RequestSensor::class, ExceptionSensor::class, OutgoingHttpSensor::class] as $sensor) {
            $sensor::using(null);
            $sensor::extend(null);
            $sensor::message(null);
        }

        Context::flush();
    }

    public function test_an_untouched_config_writes_the_opentelemetry_names(): void
    {
        $this->assertNull(config('observability-log.naming'));

        $this->assertNames(self::OTEL, self::LEGACY);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unrecognised(): array
    {
        return ['null' => [null], 'empty' => [''], 'unknown' => ['something-else'], 'the value of 0.8.0' => ['otel']];
    }

    #[DataProvider('unrecognised')]
    public function test_a_null_or_unknown_value_writes_the_opentelemetry_names(mixed $naming): void
    {
        config(['observability-log.naming' => $naming]);

        $this->assertNames(self::OTEL, self::LEGACY);
    }

    public function test_an_absent_key_writes_the_opentelemetry_names(): void
    {
        $config = config('observability-log');
        unset($config['naming']);
        config(['observability-log' => $config]);

        $this->assertNames(self::OTEL, self::LEGACY);
    }

    public function test_legacy_writes_the_older_names(): void
    {
        config(['observability-log.naming' => 'legacy']);

        $this->assertNames(self::LEGACY, self::OTEL);
    }

    /**
     * @param  array<string, list<string>>  $present
     * @param  array<string, list<string>>  $absent
     */
    private function assertNames(array $present, array $absent): void
    {
        ObservabilityLog::fake();
        Http::fake(['*' => Http::response('ok')]);

        $this->get('/users/7')->assertOk();
        Http::get('https://api.example.com/v1/things');
        app(ExceptionHandler::class)->report(new RuntimeException('boom'));

        foreach ($present as $line => $fields) {
            $entries = ObservabilityLog::logged($line);
            $this->assertCount(1, $entries, $line);

            foreach ($fields as $field) {
                $this->assertArrayHasKey($field, $entries[0], $line);
            }

            foreach ($absent[$line] as $field) {
                $this->assertArrayNotHasKey($field, $entries[0], $line);
            }
        }
    }
}
