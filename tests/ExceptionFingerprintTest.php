<?php

use DevtimeLtd\LaravelObservabilityLog\ExceptionSensor;
use Illuminate\Support\Facades\File;

const FINGERPRINTED_SERVICE = <<<'PHP'
return new class {
    public function charge() { throw new RuntimeException('charge'); }
    public function refund() { throw new RuntimeException('refund'); }
    public function other() { throw new LogicException('other'); }
    public function closure() { (function () { throw new RuntimeException('closure'); })(); }
    public function library($library) { $library->run(); }
    public function libraryAgain($library) { $library->run(); }
    public function warn() { return $missing; }
    public function warnAgain() { return $missing; }
};
PHP;

class FingerprintedJobs
{
    public function first(): void
    {
        array_map(fn () => throw new RuntimeException('closure'), [1]);
    }

    public function second(): void
    {
        array_map(fn () => throw new RuntimeException('closure'), [1]);
    }
}

function fingerprintServer(string $name, string $above = ''): string
{
    $base = sys_get_temp_dir().'/fingerprint-'.getmypid().'/'.$name;

    foreach (['app', 'public', 'vendor/acme'] as $directory) {
        File::ensureDirectoryExists($base.'/'.$directory);
    }

    file_put_contents($base.'/app/Billing.php', "<?php\n".$above.FINGERPRINTED_SERVICE);
    file_put_contents($base.'/app/Orders.php', "<?php\n".FINGERPRINTED_SERVICE);
    file_put_contents($base.'/vendor/acme/Library.php', "<?php\n".<<<'PHP'
    return new class {
        public function run() { throw new RuntimeException('library'); }
        public function runAgain() { throw new RuntimeException('library'); }
    };
    PHP);
    file_put_contents($base.'/public/index.php', '<?php return fn (callable $run) => $run();');

    return $base;
}

function fingerprintOf(string $base, callable $run): ?string
{
    app()->setBasePath($base);

    try {
        $run();
    } catch (Throwable $e) {
        return reportedExceptionLine($e, ['observability-log.exceptions.fingerprint' => true])['fingerprint'];
    }

    return null;
}

beforeEach(function () {
    ExceptionSensor::using(null);
    ExceptionSensor::extend(null);
    ExceptionSensor::message(null);
});

afterEach(fn () => File::deleteDirectory(sys_get_temp_dir().'/fingerprint-'.getmypid()));

it('is absent by default', function () {
    expect(reportedExceptionLine(new RuntimeException('boom')))->not->toHaveKey('fingerprint');
});

it('is the same on two servers, and when code above the throw moves', function (string $method) {
    $one = fingerprintServer('one');
    $two = fingerprintServer('srv/releases/two', "// added\n// above\n");

    $first = fingerprintOf($one, fn () => (require $one.'/app/Billing.php')->{$method}());
    $second = fingerprintOf($two, fn () => (require $two.'/app/Billing.php')->{$method}());

    expect($first)->toMatch('/\A[0-9a-f]{16}\z/')->and($second)->toBe($first);
})->with(['charge', 'closure']);

it('differs by function, file and class', function () {
    $base = fingerprintServer('one');
    $billing = require $base.'/app/Billing.php';
    $orders = require $base.'/app/Orders.php';

    $fingerprints = [
        fingerprintOf($base, fn () => $billing->charge()),
        fingerprintOf($base, fn () => $billing->refund()),
        fingerprintOf($base, fn () => $billing->other()),
        fingerprintOf($base, fn () => $orders->charge()),
    ];

    expect(array_unique($fingerprints))->toHaveCount(4);
});

it('tells closures in different methods apart', function () {
    $jobs = new FingerprintedJobs;

    expect(fingerprintOf(__DIR__, fn () => $jobs->first()))
        ->not->toBe(fingerprintOf(__DIR__, fn () => $jobs->second()));
})->skip(PHP_VERSION_ID < 80400, 'closures carry no declaring function before PHP 8.4');

it('uses the application frame that led to a throw inside a package', function () {
    $base = fingerprintServer('one');
    $billing = require $base.'/app/Billing.php';
    $library = require $base.'/vendor/acme/Library.php';

    expect(fingerprintOf($base, fn () => $billing->library($library)))
        ->not->toBe(fingerprintOf($base, fn () => $billing->libraryAgain($library)));
});

it('falls back to the throw site when only the entry script is the application\'s', function () {
    $prints = [];

    foreach (['one', 'two'] as $server) {
        $base = fingerprintServer($server);
        $index = require $base.'/public/index.php';
        $library = require $base.'/vendor/acme/Library.php';

        $prints[$server] = [
            fingerprintOf($base, fn () => $index([$library, 'run'])),
            fingerprintOf($base, fn () => $index([$library, 'runAgain'])),
        ];
    }

    expect($prints['one'])->toBe($prints['two'])
        ->and($prints['one'][0])->not->toBe($prints['one'][1]);
});

it('places a php warning in the function that raised it', function () {
    $base = fingerprintServer('one');
    $billing = require $base.'/app/Billing.php';

    set_error_handler(fn ($level, $message, $file, $line) => throw new ErrorException($message, 0, $level, $file, $line));

    try {
        $first = fingerprintOf($base, fn () => $billing->warn());
        $second = fingerprintOf($base, fn () => $billing->warnAgain());
    } finally {
        restore_error_handler();
    }

    expect($first)->toBeString()->not->toBe($second);
});
