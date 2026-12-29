<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use Illuminate\Database\Eloquent\Model;

class ArgumentsMember extends Model
{
    protected $guarded = [];
}

class ArgumentsKeylessMember extends Model
{
    public function getKey()
    {
        throw new LogicException('no key');
    }
}

class ArgumentsThrower
{
    public function method(string $password, int $count = 1): never
    {
        throw new RuntimeException('boom');
    }

    public static function make(string $email): never
    {
        throw new RuntimeException('boom');
    }

    public function __call(string $name, array $arguments): never
    {
        throw new RuntimeException('boom');
    }
}

function throwWithArguments(mixed ...$values): never
{
    throw new RuntimeException('boom');
}

function throwWithVariadic(string $first, string ...$rest): never
{
    throw new RuntimeException('boom');
}

function throwWithOne(mixed $value): never
{
    throw new RuntimeException('boom');
}

function throwWithSensitive(#[SensitiveParameter] string $token, string $plain): never
{
    throw new RuntimeException('boom');
}

function throwWithSensitiveRest(#[SensitiveParameter] string ...$tokens): never
{
    throw new RuntimeException('boom');
}

function caughtFrom(callable $callback): Throwable
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e;
    }

    throw new LogicException('nothing was thrown');
}

function reportedFrames(callable $callback, array $config = []): array
{
    return reportedExceptionLine(caughtFrom($callback), ['observability-log.exceptions.trace_args' => true, ...$config])['trace'];
}

function argsOf(array $frames, string $function): array
{
    foreach ($frames as $frame) {
        if (str_contains($frame['function'] ?? '', $function)) {
            return $frame['args'];
        }
    }

    throw new LogicException("no frame for {$function}");
}

beforeEach(function () {
    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);
    ExceptionSensor::message(null);
    $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function () {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArgs);
    ExceptionSensor::extend(null);
});

const WITH_NAMES = ['observability-log.exceptions.trace_arg_names' => true];

describe('trace_arg_names', function () {
    it('leaves arguments by position when off', function () {
        expect(argsOf(reportedFrames(fn () => (new ArgumentsThrower)->method('hunter2', 3)), 'method'))->toBe(['hunter2', 3]);
    });

    it('names the arguments of functions, methods and static methods', function () {
        expect(argsOf(reportedFrames(fn () => throwWithOne('a'), WITH_NAMES), 'throwWithOne'))->toBe(['value' => 'a'])
            ->and(argsOf(reportedFrames(fn () => (new ArgumentsThrower)->method('hunter2', 3), WITH_NAMES), 'method'))->toBe(['password' => 'hunter2', 'count' => 3])
            ->and(argsOf(reportedFrames(fn () => ArgumentsThrower::make('a@example.com'), WITH_NAMES), 'make'))->toBe(['email' => 'a@example.com'])
            ->and(argsOf(reportedFrames(fn () => (new ArgumentsThrower)->missing('x'), WITH_NAMES), '__call'))->toBe(['name' => 'missing', 'arguments' => ['x']]);
    });

    it('names the arguments of a method on an anonymous class', function () {
        $thrower = new class
        {
            public function run(string $secret): never
            {
                throw new RuntimeException('boom');
            }
        };

        expect(argsOf(reportedFrames(fn () => $thrower->run('s'), WITH_NAMES), 'run'))->toBe(['secret' => 's']);
    });

    it('names the arguments of a closure another frame was given', function () {
        $frames = reportedFrames(fn () => array_map(function (string $address) {
            throw new RuntimeException('boom');
        }, ['a@example.com']), WITH_NAMES);

        expect(argsOf($frames, '{closure'))->toBe(['address' => 'a@example.com']);
    });

    it('keeps the position of a closure\'s arguments when nothing in the stack holds the closure', function () {
        $closure = function (string $address) {
            throw new RuntimeException('boom');
        };

        try {
            $closure('a@example.com');
        } catch (RuntimeException $e) {
            $trace = reportedExceptionLine($e, ['observability-log.exceptions.trace_args' => true, ...WITH_NAMES])['trace'];
        }

        expect($trace[0]['args'])->toBe(['a@example.com']);
    });

    it('keeps the position of variadic and extra arguments', function () {
        expect(argsOf(reportedFrames(fn () => throwWithVariadic('a', 'b', 'c'), WITH_NAMES), 'throwWithVariadic'))->toBe(['first' => 'a', 1 => 'b', 2 => 'c'])
            ->and(argsOf(reportedFrames(fn () => throwWithOne('a', 'extra'), WITH_NAMES), 'throwWithOne'))->toBe(['value' => 'a', 1 => 'extra']);
    });

    it('lets the deny list remove an argument by its name', function () {
        $deny = ['observability-log.fields.never.fields' => ['password']];
        $throw = fn () => (new ArgumentsThrower)->method('hunter2', 3);

        expect(argsOf(reportedFrames($throw, [...$deny, ...WITH_NAMES]), 'method'))->toBe(['count' => 3])
            ->and(argsOf(reportedFrames($throw, [...$deny, 'observability-log.exceptions.trace_arg_names' => false]), 'method'))->toBe(['hunter2', 3]);
    });

    it('survives a frame that cannot be reflected', function () {
        $file = tempnam(sys_get_temp_dir(), 'frame');
        file_put_contents($file, '<?php throwWithOne("a");');

        try {
            $frames = reportedFrames(fn () => require $file, WITH_NAMES);
        } finally {
            unlink($file);
        }

        expect(argsOf($frames, 'require'))->toBe([$file]);
    });

    it('does nothing while trace_args is off', function () {
        $line = reportedExceptionLine(caughtFrom(fn () => throwWithOne('a')), WITH_NAMES);

        expect($line['trace'])->toBeString();
    });
});

describe('trace_arg_max_bytes', function () {
    it('leaves scalars and small arrays as they were', function () {
        $values = ['short', str_repeat('a', 200), 12, 1.5, true, null, [], ['a' => ['b' => ['c']]], range(1, 10)];

        expect(argsOf(reportedFrames(fn () => throwWithArguments(...$values)), 'throwWithArguments'))->toBe($values);
    });

    it('cuts a longer string, at any depth', function () {
        $long = str_repeat('a', 201);
        $cut = str_repeat('a', 200).'... [truncated at 200 bytes]';

        expect(argsOf(reportedFrames(fn () => throwWithArguments($long, ['k' => $long])), 'throwWithArguments'))->toBe([$cut, ['k' => $cut]]);
    });

    it('does not split a character', function () {
        $args = argsOf(reportedFrames(fn () => throwWithOne(str_repeat('é', 10)), ['observability-log.exceptions.trace_arg_max_bytes' => 5]), 'throwWithOne');

        expect($args)->toBe(['éé... [truncated at 5 bytes]']);
    });

    it('is switched off by null or 0', function (mixed $limit) {
        $long = str_repeat('a', 5000);

        expect(argsOf(reportedFrames(fn () => throwWithOne($long), ['observability-log.exceptions.trace_arg_max_bytes' => $limit]), 'throwWithOne'))->toBe([$long]);
    })->with([null, 0]);

    it('still removes a secret that the cut would have split', function () {
        $secret = str_repeat('x', 190).' person@example.com';
        $config = ['observability-log.fields.never.values' => ['/[^@\s]+@[^@\s]+\.[a-z]{2,}/i']];

        $frames = reportedFrames(fn () => throwWithArguments($secret, ['inner' => $secret], 'kept'), $config);

        expect(argsOf($frames, 'throwWithArguments'))->toBe([[], 'kept'])
            ->and(json_encode($frames))->not->toContain('person@');
    });

    it('still throws for that secret when a hit is set to throw', function () {
        reportedFrames(fn () => throwWithOne(str_repeat('x', 190).' person@example.com'), [
            'observability-log.fields.unlisted' => 'throw',
            'observability-log.fields.never.values' => ['/[^@\s]+@[^@\s]+\.[a-z]{2,}/i'],
        ]);
    })->throws(ForbiddenField::class);

    it('withholds a long string the deny patterns cannot read', function () {
        $args = argsOf(reportedFrames(fn () => throwWithOne(str_repeat("\xff", 300)), ['observability-log.fields.never.values' => ['/secret/u']]), 'throwWithOne');

        expect($args)->toBe(['[300 bytes, not checked against fields.never.values]']);
    });
});

describe('arrays and objects', function () {
    it('counts the items it leaves out', function () {
        $map = array_combine(array_map(fn ($n) => "k{$n}", range(1, 11)), range(1, 11));

        $args = argsOf(reportedFrames(fn () => throwWithArguments(range(1, 25), $map)), 'throwWithArguments');

        expect($args[0])->toBe([...range(1, 10), ['truncated' => '15 more items']])
            ->and($args[1])->toBe([...array_slice($map, 0, 10), 'truncated' => '1 more item']);
    });

    it('stops at three levels', function () {
        $args = argsOf(reportedFrames(fn () => throwWithOne(['a' => ['b' => ['c' => ['d', 'e']]]])), 'throwWithOne');

        expect($args)->toBe([['a' => ['b' => ['c' => '[array of 2]']]]]);
    });

    it('caps the arguments of a call', function () {
        $args = argsOf(reportedFrames(fn () => throwWithArguments(...range(1, 60))), 'throwWithArguments');

        expect($args)->toBe([...range(1, 50), ['truncated' => '10 more items']]);
    });

    it('shows an object as its class and a model as its class and key', function () {
        $member = (new ArgumentsMember)->forceFill(['id' => 7, 'email' => 'a@example.com']);
        $object = new class
        {
            public string $email = 'a@example.com';
        };

        $frames = reportedFrames(fn () => throwWithArguments(new ArrayObject(['a@example.com']), $member, [$member], new ArgumentsKeylessMember, $object));

        expect(argsOf($frames, 'throwWithArguments'))->toBe([
            ArrayObject::class,
            ['model' => ArgumentsMember::class, 'id' => 7],
            [['model' => ArgumentsMember::class, 'id' => 7]],
            ArgumentsKeylessMember::class,
            'class@anonymous',
        ])->and(json_encode($frames))->not->toContain('a@example.com');
    });
});

describe('SensitiveParameter', function () {
    it('prints a fixed word for a marked argument', function (bool $names) {
        $line = reportedExceptionLine(caughtFrom(fn () => throwWithSensitive('tok_real_value', 'plain')), [
            'observability-log.exceptions.trace_args' => true,
            'observability-log.exceptions.trace_arg_names' => $names,
        ]);

        expect(array_values(argsOf($line['trace'], 'throwWithSensitive')))->toBe(['[redacted]', 'plain'])
            ->and(serialize($line))->not->toContain('tok_real_value');
    })->with([false, true]);

    it('covers a marked variadic', function () {
        $frames = reportedFrames(fn () => throwWithSensitiveRest('tok_one', 'tok_two'));

        expect(argsOf($frames, 'throwWithSensitiveRest'))->toBe(['[redacted]', '[redacted]'])
            ->and(serialize($frames))->not->toContain('tok_');
    });
});

describe('the strict preset', function () {
    it('refuses arguments even when a project lists them', function () {
        $config = [
            'observability-log.fields.enforce' => true,
            'observability-log.fields.add' => ['error.exception' => ['trace.args']],
            ...WITH_NAMES,
        ];
        $throw = fn () => (new ArgumentsThrower)->method('hunter2');

        $standard = reportedFrames($throw, [...$config, 'observability-log.fields.preset' => 'standard']);
        $strict = reportedFrames($throw, [...$config, 'observability-log.fields.preset' => 'strict']);

        expect(argsOf($standard, 'method'))->toBe(['password' => 'hunter2'])
            ->and($strict)->not->toBeEmpty()
            ->and(array_filter($strict, fn ($frame) => array_key_exists('args', $frame)))->toBe([])
            ->and($strict[0]['function'])->toBe('method')
            ->and(serialize($strict))->not->toContain('hunter2');
    });

    it('refuses them before a hook sees the entry', function () {
        $seen = null;
        ExceptionSensor::extend(function (Throwable $e, array $entry) use (&$seen) {
            $seen = $entry;

            return $entry;
        });

        reportedFrames(fn () => (new ArgumentsThrower)->method('hunter2'), [
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'strict',
        ]);

        expect(serialize($seen))->not->toContain('hunter2');
    });

    it('changes nothing while the list is not enforced', function () {
        $frames = reportedFrames(fn () => (new ArgumentsThrower)->method('hunter2'), ['observability-log.fields.preset' => 'strict']);

        expect(argsOf($frames, 'method'))->toBe(['hunter2']);
    });
});
