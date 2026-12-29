<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\CommonSecrets;
use DevtimeLtd\LaravelObservabilityLog\Deny\InvalidDenyList;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLog;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

class ThrowsWhenWritten implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        throw new RuntimeException('cannot serialise');
    }
}

beforeEach(function () {
    Context::flush();

    config([
        'logging.default' => 'failure-default',
        'logging.channels.failure-default' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.channels.failure' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.channel' => 'failure',
    ]);
});

function failureRecords(string $channel = 'failure'): array
{
    return Log::channel($channel)->getLogger()->getHandlers()[0]->getRecords();
}

class InvalidPatternList extends CommonSecrets
{
    public function values(): array
    {
        return ['/from-a-class('];
    }
}

describe('an invalid never pattern', function () {
    it('stops the application booting, in every mode', function (array $never, string $message, string $unlisted, bool $enforce) {
        config([
            'observability-log.fields.never' => $never,
            'observability-log.fields.unlisted' => $unlisted,
            'observability-log.fields.enforce' => $enforce,
        ]);

        expect(fn () => (new ObservabilityLogServiceProvider($this->app))->boot())->toThrow(InvalidDenyList::class, $message);
    })->with([
        'from config' => [['values' => ['/fine/', '/unclosed(']], '"/unclosed(" in observability-log.fields.never.values'],
        'from a class' => [['use' => [InvalidPatternList::class]], '"/from-a-class(" in InvalidPatternList'],
    ])->with(['drop', 'throw'])->with(['enforce off' => false, 'enforce on' => true]);

    it('writes no line when it is set after boot', function () {
        config(['observability-log.fields.never.values' => ['/unclosed(']]);

        ObservabilityLog::emit('flow.sent', ['email' => 'a@example.com']);

        expect(failureRecords())->toBe([])
            ->and(fn () => FieldList::filter('m', ['email' => 'a@example.com']))->toThrow(InvalidDenyList::class);
    });
});

it('drops a value its pattern could not be run against', function () {
    config(['observability-log.fields.never.values' => ['/secret/u']]);

    expect(FieldList::filter('m', ['bad' => "secret \xff", 'good' => 'fine']))->toBe(['good' => 'fine']);

    config(['observability-log.fields.unlisted' => 'throw']);

    expect(fn () => FieldList::filter('m', ['bad' => "secret \xff"]))->toThrow(ForbiddenField::class);
});

it('writes nothing to the channel when a value throws while the list reads it', function () {
    config(['observability-log.fields.never.fields' => ['email']]);

    ObservabilityLog::emit('flow.sent', ['email' => 'a@example.com', 'thing' => new ThrowsWhenWritten]);

    expect(failureRecords())->toBe([])
        ->and(failureRecords('failure-default')[0]->message)->toBe('[ObservabilityLog] cannot serialise')
        ->and(failureRecords('failure-default')[0]->context)->toBe([]);

    expect(fn () => Log::channel('failure')->info('hand.written', ['email' => 'a@example.com', 'thing' => new ThrowsWhenWritten]))
        ->toThrow(RuntimeException::class, 'cannot serialise');

    expect(failureRecords())->toBe([]);
});
