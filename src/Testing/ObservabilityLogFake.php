<?php

namespace DevtimeLtd\LaravelObservabilityLog\Testing;

use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use LogicException;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Assert as PHPUnit;

class ObservabilityLogFake
{
    public const CHANNEL = 'observability-log-fake';

    /** @var list<array{line: string, entry: array<string, mixed>}> */
    private array $captured = [];

    /**
     * Everything set here lives on the application instance, so a test case
     * that builds a fresh application starts without it.
     */
    public static function install(): self
    {
        config([
            'logging.channels.'.self::CHANNEL => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'observability-log.channel' => self::CHANNEL,
        ]);

        foreach ((array) config('observability-log') as $section => $settings) {
            if (is_array($settings) && ! empty($settings['channel'])) {
                config(['observability-log.'.$section.'.channel' => self::CHANNEL]);
            }
        }

        return app()->instance(self::class, new self);
    }

    public static function current(): self
    {
        if (! app()->bound(self::class)) {
            throw new LogicException('Call ObservabilityLog::fake() before asserting on what was logged.');
        }

        return app(self::class);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public function record(string $line, array $entry, string $kind = ''): void
    {
        // Laravel's Context reaches a real channel beside the entry and is held to the same list there.
        FieldList::filter($line, Context::all(), $kind === '' ? null : $kind);

        $this->captured[] = ['line' => $line, 'entry' => $entry];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function logged(?string $line = null): array
    {
        $captured = $line === null
            ? $this->captured
            : array_filter($this->captured, static fn (array $item) => $item['line'] === $line);

        return array_values(array_column($captured, 'entry'));
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public function assertLogged(string $line, ?callable $where = null): void
    {
        PHPUnit::assertNotEmpty(
            self::matching($this->logged($line), $where),
            $this->describe(sprintf('The line "%s" was not logged%s.', $line, self::condition($where)))
        );
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public function assertNotLogged(string $line, ?callable $where = null): void
    {
        PHPUnit::assertEmpty(
            self::matching($this->logged($line), $where),
            $this->describe(sprintf('The line "%s" was logged%s.', $line, self::condition($where)))
        );
    }

    public function assertNothingLogged(): void
    {
        PHPUnit::assertEmpty($this->captured, $this->describe('Lines were logged when none were expected.'));
    }

    public function assertLoggedTimes(string $line, int $times): void
    {
        $count = count($this->logged($line));

        PHPUnit::assertSame(
            $times,
            $count,
            $this->describe(sprintf('The line "%s" was logged %d times, not the expected %d.', $line, $count, $times))
        );
    }

    /**
     * @param  (callable(array<string, mixed>): bool)|null  $where
     */
    public function assertAlerted(string $name, ?callable $where = null): void
    {
        PHPUnit::assertNotEmpty(
            self::matching($this->alerts($name), $where),
            $this->describe(sprintf('The alert "%s" was not raised%s.', $name, self::condition($where)))
        );
    }

    public function assertNotAlerted(string $name): void
    {
        PHPUnit::assertEmpty($this->alerts($name), $this->describe(sprintf('The alert "%s" was raised.', $name)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function alerts(string $name): array
    {
        return self::matching($this->logged($name), static fn (array $entry) => ($entry['alert'] ?? null) === true);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private static function matching(array $entries, ?callable $where): array
    {
        return $where === null
            ? $entries
            : array_values(array_filter($entries, static fn (array $entry) => (bool) $where($entry)));
    }

    private static function condition(?callable $where): string
    {
        return $where === null ? '' : ' with fields the callback accepts';
    }

    private function describe(string $failure): string
    {
        if ($this->captured === []) {
            return $failure."\nNothing was captured.";
        }

        $lines = array_map(static fn (array $item) => sprintf(
            '- %s %s',
            $item['line'],
            Str::limit((string) json_encode(
                $item['entry'],
                JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ), 500)
        ), $this->captured);

        return $failure."\nCaptured:\n".implode("\n", $lines);
    }
}
