<?php

use DevtimeLtd\LaravelObservabilityLog\ClientSensor;
use DevtimeLtd\LaravelObservabilityLog\Contracts\SourceMapResolver;
use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\ObservabilityLogServiceProvider;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\DirectoryResolver;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\Lookup;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\LookupBuilder;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\LookupStore;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\SourceMapSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

const FIRST_STACK = "RangeError: No club -7\n    at t (https://app.example.com/build/assets/app-Ab12Cd34.js:1:118)\n    at e (https://app.example.com/build/assets/app-Ab12Cd34.js:1:60)\n    at Object.m [as open] (https://app.example.com/build/assets/app-Ab12Cd34.js:1:201)";

const SECOND_STACK = "RangeError: No club -7\n    at a (https://app.example.com/build/assets/app-Zx98Yw76.js:3:118)\n    at e (https://app.example.com/build/assets/app-Zx98Yw76.js:3:60)\n    at Object.s [as open] (https://app.example.com/build/assets/app-Zx98Yw76.js:3:201)";

const MAPPED_STACK = "RangeError: No club -7\n    at findMembers (src/lib/club.ts:11:15)\n    at loadClub (src/lib/club.ts:4:21)\n    at Object.m [as open] (src/main.ts:4:23)";

class RecordingResolver implements SourceMapResolver
{
    public static array $asked = [];

    public static mixed $answer = null;

    public function resolve(string $script, ?string $release): ?string
    {
        self::$asked[] = [$script, $release];

        return self::$answer instanceof Throwable ? throw self::$answer : self::$answer;
    }
}

beforeEach(function () {
    Context::flush();
    DenyRules::flush();
    ClientSensor::using(null);
    ClientSensor::extend(null);
    ClientSensor::message(null);
    RecordingResolver::$asked = [];
    RecordingResolver::$answer = null;
    Http::preventStrayRequests();

    $this->work = sys_get_temp_dir().'/source-maps-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->work.'/maps', recursive: true);
    $this->work = realpath($this->work);
    app()->useStoragePath($this->work.'/storage');

    foreach (['one/assets/app-Ab12Cd34.js.map', 'two/assets/app-Zx98Yw76.js.map'] as $map) {
        writeMap($this->work.'/builds/'.$map, file_get_contents(__DIR__.'/Fixtures/source-maps/'.$map));
    }

    config([
        'logging.channels.mapped' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'observability-log.naming' => 'otel',
        'observability-log.client.channel' => 'mapped',
        'observability-log.client.classify_errors' => true,
        'observability-log.client.source_maps' => $this->work.'/builds/one',
        'observability-log.client.source_map_roots' => ['../../..'],
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->work);
});

function mappedLine(array $fields = [], array $config = []): array
{
    config($config);
    Log::forgetChannel('mapped');
    ClientSensor::record(Request::create('/_observability', 'POST'), $fields + [
        'kind' => 'error',
        'message' => 'No club -7',
        'type' => 'RangeError',
        'stack' => FIRST_STACK,
        'url' => 'https://app.example.com/clubs',
    ]);

    return Log::channel('mapped')->getLogger()->getHandlers()[0]->getRecords()[0]->context;
}

function frameStack(string $file, int|string $line = 1, int|string $column = 118): string
{
    return "RangeError: x\n    at t ({$file}:{$line}:{$column})";
}

/** @return list<string> */
function builtLookups(): array
{
    return glob(LookupStore::directory().'/*') ?: [];
}

/** Each map written has a time of its own, so that one never passes for another written in the same second. */
function writeMap(string $path, array|string $map): string
{
    static $time = 1700000000;

    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, is_string($map) ? $map : json_encode($map));
    touch($path, ++$time);

    return $path;
}

function smallMap(array $overrides = []): array
{
    return $overrides + ['version' => 3, 'sources' => ['src/a.ts'], 'names' => ['load'], 'mappings' => 'AAAAA'];
}

describe('mapping a stack', function () {
    it('is off by default', function () {
        $line = mappedLine(config: ['observability-log.client.source_maps' => null]);

        expect((require __DIR__.'/../config/observability-log.php')['client']['source_maps'])->toBeNull()
            ->and($line['exception.stacktrace'])->toBe(FIRST_STACK)
            ->and($line)->not->toHaveKey('source_mapped')
            ->and(builtLookups())->toBe([]);
    });

    it('writes the original file, line, column and function', function (string $naming, string $field) {
        $line = mappedLine(config: ['observability-log.naming' => $naming]);

        expect($line[$field])->toBe(MAPPED_STACK)->and($line['source_mapped'])->toBeTrue();
    })->with([['otel', 'exception.stacktrace'], ['legacy', 'stack']]);

    it('says when nothing was mapped', function () {
        $line = mappedLine(['stack' => frameStack('https://app.example.com/build/assets/other.js')]);

        expect($line['source_mapped'])->toBeFalse()
            ->and(mappedLine(['stack' => null])['source_mapped'])->toBeFalse();
    });

    it('gives two builds of the same code one fingerprint, and two without maps', function () {
        $second = ['stack' => str_replace('No club -7', 'No club -8', SECOND_STACK), 'message' => 'Another message'];
        $first = mappedLine();
        $secondLine = mappedLine($second, ['observability-log.client.source_maps' => $this->work.'/builds/two']);

        expect($first['fingerprint'])->toBe($secondLine['fingerprint'])
            ->and($first['error_class'])->toBe('app');

        $off = ['observability-log.client.source_maps' => null];

        expect(mappedLine(config: $off)['fingerprint'])->not->toBe(mappedLine($second, $off)['fingerprint']);
    });

    it('keeps the form of a stack from Firefox or Safari', function () {
        $address = 'https://app.example.com/build/assets/app-Ab12Cd34.js';
        $line = mappedLine(['stack' => "t@{$address}:1:118\ne@{$address}:1:60\nopenPage@{$address}:1:201\n{$address}:1:60\nforEach@[native code]"]);

        expect($line['exception.stacktrace'])->toBe("findMembers@src/lib/club.ts:11:15\nloadClub@src/lib/club.ts:4:21\nopenPage@src/main.ts:4:23\n@src/lib/club.ts:4:21\nforEach@[native code]");
    });

    it('leaves out a minified name it cannot translate', function () {
        $address = 'https://app.example.com/build/assets/app-Ab12Cd34.js';
        $line = mappedLine(['stack' => "Error: x\n    at t ({$address}:1:118)\n    at async e ({$address}:1:61)\n    at saveClub ({$address}:1:61)"]);

        expect($line['exception.stacktrace'])->toBe("Error: x\n    at src/lib/club.ts:11:15\n    at async src/lib/club.ts:4:21\n    at saveClub (src/lib/club.ts:4:21)");
    });

    it('leaves alone the frames that are not the application\'s own', function () {
        $theirs = "    at t (https://cdn.example.net/build/assets/app-Ab12Cd34.js:1:118)\n    at t (chrome-extension://abc/build/assets/app-Ab12Cd34.js:1:118)";

        $line = mappedLine(['stack' => FIRST_STACK."\n".$theirs]);

        expect($line['exception.stacktrace'])->toBe(MAPPED_STACK."\n".$theirs);

        $line = mappedLine(['stack' => 'x'."\n".$theirs], ['observability-log.client.first_party_hosts' => ['cdn.example.net']]);

        expect($line['exception.stacktrace'])->toContain('src/lib/club.ts')->toContain('chrome-extension://abc/');
    });

    it('prefers the application\'s own source to a package for the fingerprint', function () {
        $stack = fn (string $package) => "Error: x\n    at commitWork (https://app.example.com/node_modules/{$package}/index.js:1:2)\n    at saveClub (https://app.example.com/src/club.ts:3:4)";
        $off = ['observability-log.client.source_maps' => null];

        expect(mappedLine(['stack' => $stack('one')], $off)['fingerprint'])->toBe(mappedLine(['stack' => $stack('two')], $off)['fingerprint']);
    });

    it('does not map a last frame the byte cap may have cut', function () {
        $line = mappedLine(config: ['observability-log.client.stack_max_bytes' => strlen(FIRST_STACK) - 2]);

        expect($line['exception.stacktrace'])->toContain('at src/lib/club.ts:4:21')->toEndWith('app-Ab12Cd34.js:1:20');
    });

    it('keeps a mapped stack within the byte cap', function () {
        $cap = 150;
        $short = "x\n    at t (/a.js:1:1)\n".str_repeat("    at f (/b.js:1:1)\n", 5);
        writeMap($this->work.'/maps/a.js.map', smallMap(['sources' => [str_repeat('long/', 40).'a.ts']]));

        $line = mappedLine(['stack' => $short], ['observability-log.client.source_maps' => $this->work.'/maps', 'observability-log.client.stack_max_bytes' => $cap]);

        expect($line['source_mapped'])->toBeTrue()->and(strlen($line['exception.stacktrace']))->toBeLessThanOrEqual($cap);
    });
});

describe('what bounds the work', function () {
    it('maps no more frames than the setting says', function () {
        $line = mappedLine(config: ['observability-log.client.source_map_max_frames' => 1]);

        expect(substr_count($line['exception.stacktrace'], 'src/'))->toBe(1)
            ->and($line['exception.stacktrace'])->toContain('app-Ab12Cd34.js:1:60');
    });

    it('does not read a map over the size cap', function () {
        $size = filesize($this->work.'/builds/one/assets/app-Ab12Cd34.js.map');

        expect(mappedLine(config: ['observability-log.client.source_map_max_bytes' => $size - 1])['source_mapped'])->toBeFalse()
            ->and(builtLookups())->toBe([])
            ->and(mappedLine(config: ['observability-log.client.source_map_max_bytes' => $size])['source_mapped'])->toBeTrue();
    });

    it('leaves a frame alone whose place is not a sane one', function (string $line, string $column) {
        $stack = frameStack('https://app.example.com/build/assets/app-Ab12Cd34.js', $line, $column);

        expect(mappedLine(['stack' => $stack]))->toMatchArray(['exception.stacktrace' => $stack, 'source_mapped' => false]);
    })->with([['0', '118'], ['1', '0'], ['-1', '5'], ['1', '999999999'], ['999999999', '1'], ['1', '99999999999999999999'], ['2', '1'], ['1.5', '2']]);

    it('parses a map once and reads the lookup from then on', function () {
        $map = writeMap($this->work.'/maps/app.js.map', smallMap());
        $fields = ['stack' => frameStack('https://app.example.com/app.js', 1, 1)];
        $config = ['observability-log.client.source_maps' => $this->work.'/maps'];

        expect(mappedLine($fields, $config)['source_mapped'])->toBeTrue();

        [$lookup] = builtLookups();
        file_put_contents($lookup, str_replace('src/a.ts', 'src/b.ts', file_get_contents($lookup)));

        expect(mappedLine($fields, $config)['exception.stacktrace'])->toContain('src/b.ts')->and(builtLookups())->toBe([$lookup]);

        touch($map, 1600000000);

        expect(mappedLine($fields, $config)['exception.stacktrace'])->toContain('src/a.ts')->and(builtLookups())->toHaveCount(2);
    });

    it('parses a broken map once too', function () {
        $map = writeMap($this->work.'/maps/app.js.map', '{');
        $fields = ['stack' => frameStack('https://app.example.com/app.js', 1, 1)];
        $config = ['observability-log.client.source_maps' => $this->work.'/maps'];

        mappedLine($fields, $config);
        [$lookup] = builtLookups();
        touch($lookup, $time = time() - 3600);
        mappedLine($fields, $config);
        clearstatcache();

        expect(builtLookups())->toBe([$lookup])->and(filemtime($lookup))->toBe($time);
    });

    it('builds a lookup again that was cut short', function () {
        mappedLine();
        [$lookup] = builtLookups();
        file_put_contents($lookup, substr(file_get_contents($lookup), 0, 60));

        expect(mappedLine()['exception.stacktrace'])->toBe(MAPPED_STACK);
    });

    it('leaves the stack alone when the lookup cannot be written', function () {
        File::ensureDirectoryExists(dirname(LookupStore::directory()));
        file_put_contents(LookupStore::directory(), 'a file where the directory should be');

        expect(mappedLine())->toMatchArray(['exception.stacktrace' => FIRST_STACK, 'source_mapped' => false]);
    });

    it('reads a map of one very long line in little memory', function () {
        $map = writeMap($this->work.'/maps/app.js.map', smallMap(['mappings' => 'AAAAA'.str_repeat(',CAAC', 200000)]));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        expect(LookupStore::for($map, 1 << 24)->find(1, 150001)['column'])->toBe(150001)
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 * filesize($map) + 1048576);
    });

    it('gives up on a segment of too many fields before holding them', function () {
        $map = writeMap($this->work.'/maps/app.js.map', smallMap(['mappings' => str_repeat('A', 2_000_000)]));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        expect(LookupStore::for($map, 1 << 24)->isEmpty())->toBeTrue()
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 * filesize($map) + 1048576);
    });

    it('does not build a map there may be no memory for', function () {
        expect(LookupStore::hasMemoryFor(1 << 20, '-1'))->toBeTrue()
            ->and(LookupStore::hasMemoryFor(16 << 20, (string) (memory_get_usage() + (100 << 20))))->toBeTrue()
            ->and(LookupStore::hasMemoryFor(16 << 20, (string) (memory_get_usage() + (70 << 20))))->toBeFalse()
            ->and(LookupStore::hasMemoryFor(1 << 20, (string) (memory_get_usage() + (100 << 20)), 500_000))->toBeTrue()
            ->and(LookupStore::hasMemoryFor(1 << 20, (string) (memory_get_usage() + (100 << 20)), 1_000_000))->toBeFalse();
    });

    it('is right when several processes build one lookup at once', function () {
        $script = $this->work.'/build.php';
        file_put_contents($script, '<?php require '.var_export(dirname(__DIR__).'/vendor/autoload.php', true).';
            $app = new Illuminate\Foundation\Application(sys_get_temp_dir());
            $app->useStoragePath($argv[1]);
            $app->instance("config", new Illuminate\Config\Repository(["observability-log" => ["client" => ["source_map_roots" => ["../../.."]]]]));
            for ($i = 0; $i < 20; $i++) {
                foreach (glob(DevtimeLtd\LaravelObservabilityLog\SourceMaps\LookupStore::directory()."/*.lookup") as $file) { @unlink($file); }
                $lookup = DevtimeLtd\LaravelObservabilityLog\SourceMaps\LookupStore::for($argv[2], 1 << 24);
                if ($lookup !== null && $lookup->find(1, 118) !== ["source" => "src/lib/club.ts", "line" => 11, "column" => 15, "name" => null]) { exit(3); }
            }');

        $map = realpath($this->work.'/builds/one/assets/app-Ab12Cd34.js.map');
        $processes = array_map(fn () => proc_open([PHP_BINARY, $script, $this->work.'/storage', $map], [], $pipes), range(1, 6));

        expect(array_map(proc_close(...), $processes))->toBe([0, 0, 0, 0, 0, 0])
            ->and(LookupStore::for($map, 1 << 24)->find(1, 60)['name'])->toBe('findMembers')
            ->and(glob(LookupStore::directory().'/*.tmp'))->toBe([]);
    });

    it('does not take a map for one that was replaced by another of the same size and time', function () {
        $map = writeMap($this->work.'/maps/app.js.map', smallMap());
        $fields = ['stack' => frameStack('https://app.example.com/app.js', 1, 1)];
        $config = ['observability-log.client.source_maps' => $this->work.'/maps'];
        touch($map, 1000000000);

        expect(mappedLine($fields, $config)['exception.stacktrace'])->toContain('src/a.ts');

        $other = writeMap($this->work.'/other.map', smallMap(['sources' => ['src/z.ts']]));
        touch($other, 1000000000);
        rename($other, $map);

        expect(mappedLine($fields, $config)['exception.stacktrace'])->toContain('src/z.ts');
    });

    it('keeps the lookup of a map whose permissions change', function () {
        $this->artisan('observability-log:source-maps')->assertExitCode(0);
        config(['observability-log.client.source_map_builds_per_request' => 0]);
        $map = $this->work.'/builds/one/assets/app-Ab12Cd34.js.map';
        $changed = filectime($map);

        do {
            usleep(20_000);
            chmod($map, 0640);
            clearstatcache();
        } while (filectime($map) === $changed);

        expect(mappedLine()['exception.stacktrace'])->toBe(MAPPED_STACK);
    });

    it('spends nothing of what a request may build on a map there may be no memory for', function () {
        foreach (['a', 'b'] as $name) {
            $large = fopen(writeMap($this->work."/maps/{$name}.js.map", ''), 'r+');
            ftruncate($large, 512 << 20);
            fclose($large);
        }

        writeMap($this->work.'/maps/small.js.map', smallMap());
        $frames = array_map(fn (string $name) => "    at saveClub (https://app.example.com/{$name}.js:1:1)", ['a', 'b', 'small']);

        expect(mappedLine(['stack' => "x\n".implode("\n", $frames)], [
            'observability-log.client.source_maps' => $this->work.'/maps',
            'observability-log.client.source_map_max_bytes' => 1 << 30,
            'observability-log.client.source_map_builds_per_request' => 1,
        ])['exception.stacktrace'])->toBe("x\n{$frames[0]}\n{$frames[1]}\n    at saveClub (src/a.ts:1:1)");
    });

    it('spends nothing of what a request may build on a map of short names there may be no memory for', function () {
        writeMap($this->work.'/maps/a.js.map', '{"version":3,"sources":["src/a.ts"],"mappings":"AAAA","names":['.rtrim(str_repeat('"ab",', 3_000_000), ',').']}');
        writeMap($this->work.'/maps/small.js.map', smallMap());
        $frames = array_map(fn (string $name) => "    at saveClub (https://app.example.com/{$name}.js:1:1)", ['a', 'small']);
        $limit = ini_set('memory_limit', (string) (memory_get_usage(true) + (128 << 20)));

        try {
            $line = mappedLine(['stack' => "x\n".implode("\n", $frames)], [
                'observability-log.client.source_maps' => $this->work.'/maps',
                'observability-log.client.source_map_builds_per_request' => 1,
            ]);
        } finally {
            ini_set('memory_limit', $limit);
        }

        expect($line['exception.stacktrace'])->toBe("x\n{$frames[0]}\n    at saveClub (src/a.ts:1:1)");
    });

    it('builds no more lookups in a request than the setting says, over all its entries', function (mixed $setting, int $built) {
        app()->register(new ObservabilityLogServiceProvider(app()), true);
        config(['observability-log.client.source_maps' => $this->work.'/maps', 'observability-log.client.source_map_builds_per_request' => $setting]);
        $entries = [];

        foreach (range(1, 6) as $i) {
            writeMap($this->work."/maps/{$i}a.js.map", smallMap());
            writeMap($this->work."/maps/{$i}b.js.map", smallMap());
            $entries[] = ['kind' => 'error', 'message' => 'x', 'stack' => "x\n    at t (https://h.test/{$i}a.js:1:1)\n    at u (https://h.test/{$i}b.js:1:1)"];
        }

        $post = fn () => $this->postJson('/_observability', ['entries' => $entries])->assertNoContent();
        $post();
        $stacks = array_map(fn ($record) => $record->context['exception.stacktrace'], Log::channel('mapped')->getLogger()->getHandlers()[0]->getRecords());

        expect(builtLookups())->toHaveCount($built)
            ->and(substr_count(implode("\n", $stacks), 'src/a.ts:1:1'))->toBe($built)
            ->and(substr_count(implode("\n", $stacks), 'https://h.test/'))->toBe(12 - $built);

        $post();

        expect(builtLookups())->toHaveCount(2 * $built);
    })->with(['the default' => [2, 2], 'four' => [4, 4], 'none' => [0, 0], 'not a number' => ['many', 2], 'below none' => [-1, 2]]);

    it('reads what the command built when a request may build nothing', function () {
        config(['observability-log.client.source_map_builds_per_request' => 0]);

        expect(mappedLine()['source_mapped'])->toBeFalse();

        $this->artisan('observability-log:source-maps')->assertExitCode(0);

        expect(mappedLine()['exception.stacktrace'])->toBe(MAPPED_STACK);
    });

    it('leaves the frames alone while another process builds the lookup', function () {
        $path = LookupStore::lookupPath(realpath($this->work.'/builds/one/assets/app-Ab12Cd34.js.map'), 1 << 24);
        File::ensureDirectoryExists(dirname($path));
        $lock = fopen($path.'.lock', 'c');
        flock($lock, LOCK_EX);

        expect(mappedLine())->toMatchArray(['exception.stacktrace' => FIRST_STACK, 'source_mapped' => false])
            ->and(is_file($path))->toBeFalse();

        fclose($lock);

        expect(mappedLine()['exception.stacktrace'])->toBe(MAPPED_STACK)->and(builtLookups())->toBe([$path]);
    });
});

describe('the directory of maps', function () {
    it('tries the full path and then the path without each leading segment', function () {
        $resolver = new DirectoryResolver($this->work.'/maps');
        $address = 'https://app.example.com/shop/build/assets/app.js?v=2#x';

        expect($resolver->resolve($address, null))->toBeNull();

        foreach (['app.js.map', 'assets/app.js.map', 'build/assets/app.js.map', 'shop/build/assets/app.js.map'] as $place) {
            $path = writeMap($this->work.'/maps/'.$place, smallMap());

            expect($resolver->resolve($address, null))->toBe($path);
        }

        expect($resolver->resolve('/app.js', null))->toBe($this->work.'/maps/app.js.map');
    });

    it('does not search for the file name elsewhere in the tree', function () {
        writeMap($this->work.'/maps/deep/app.js.map', smallMap());

        expect((new DirectoryResolver($this->work.'/maps'))->resolve('https://app.example.com/build/app.js', null))->toBeNull();
    });

    it('never leads out of the directory', function (string $address) {
        writeMap($this->work.'/secret.js.map', smallMap());
        writeMap($this->work.'/maps-other/secret.js.map', smallMap());
        symlink($this->work.'/secret.js.map', $this->work.'/maps/linked.js.map');
        symlink($this->work.'/maps-other', $this->work.'/maps/other');

        expect((new DirectoryResolver($this->work.'/maps'))->resolve($address, null))->toBeNull()
            ->and(mappedLine(['stack' => frameStack($address, 1, 1), 'url' => null], ['observability-log.client.source_maps' => $this->work.'/maps'])['source_mapped'])->toBeFalse();
    })->with([
        'dots' => 'https://app.example.com/../secret.js',
        'encoded dots' => 'https://app.example.com/%2e%2e/secret.js',
        'encoded slash' => 'https://app.example.com/..%2Fsecret.js',
        'a neighbour with the same start' => 'https://app.example.com/../maps-other/secret.js',
        'a link to a file' => 'https://app.example.com/linked.js',
        'a link to a directory' => 'https://app.example.com/other/secret.js',
        'a null byte' => 'https://app.example.com/secret.js%00',
        'the host' => 'https://secret.js/',
        'the query' => 'https://app.example.com/?/secret.js',
    ]);

    it('takes a directory relative to the application', function () {
        app()->setBasePath($this->work);
        writeMap($this->work.'/maps/app.js.map', smallMap());

        $line = mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], ['observability-log.client.source_maps' => 'maps']);

        expect($line['source_mapped'])->toBeTrue();
    });
});

describe('a resolver class', function () {
    it('is given the address as it was reported and the release', function (mixed $release, ?string $given) {
        RecordingResolver::$answer = realpath($this->work.'/builds/one/assets/app-Ab12Cd34.js.map');
        $address = 'https://app.example.com/any/where.js?v=1';

        $line = mappedLine(['stack' => frameStack($address), 'release' => $release], ['observability-log.client.source_maps' => RecordingResolver::class]);

        expect(RecordingResolver::$asked)->toBe([[$address, $given]])
            ->and($line['exception.stacktrace'])->toContain('src/lib/club.ts:11:15');
    })->with([
        [null, null], ['2026.12.29-a1b2c3', '2026.12.29-a1b2c3'], ['../../etc', null], ['..', null], ['a/b', null], [str_repeat('a', 65), null], [['a'], null],
    ]);

    it('has an answer that is no readable regular file treated as not found', function (Closure $answer) {
        RecordingResolver::$answer = $answer($this->work);

        $line = mappedLine(config: ['observability-log.client.source_maps' => RecordingResolver::class]);

        expect($line)->toMatchArray(['exception.stacktrace' => FIRST_STACK, 'source_mapped' => false])
            ->and(RecordingResolver::$asked)->not->toBe([]);
    })->with([
        'nothing' => [fn () => null],
        'a missing file' => [fn ($work) => $work.'/none.map'],
        'a directory' => [fn ($work) => $work],
        'a relative path' => [fn () => 'tests/Fixtures/source-maps/one/assets/app-Ab12Cd34.js.map'],
        'an address' => [fn () => 'https://app.example.com/app.js.map'],
        'an ftp address' => [fn () => 'ftp://app.example.com/app.js.map'],
        'a file address' => [fn ($work) => 'file://'.$work.'/builds/one/assets/app-Ab12Cd34.js.map'],
        'a device' => [fn () => '/dev/zero'],
        'an error' => [fn () => new RuntimeException('no')],
    ]);
});

describe('a map that cannot be used', function () {
    it('leaves the stack as it arrived', function (array|string $map) {
        writeMap($this->work.'/maps/app.js.map', $map);
        $stack = frameStack('https://app.example.com/app.js', 1, 1);

        expect(mappedLine(['stack' => $stack], ['observability-log.client.source_maps' => $this->work.'/maps']))
            ->toMatchArray(['exception.stacktrace' => $stack, 'source_mapped' => false]);
    })->with([
        'empty' => '',
        'no json' => '{"version":3,',
        'not an object' => '"x"',
        'version 2' => [smallMap(['version' => 2])],
        'no version' => [array_diff_key(smallMap(), ['version' => 1])],
        'an indexed map' => [['version' => 3, 'sections' => [['offset' => ['line' => 0, 'column' => 0], 'map' => smallMap()]]]],
        'mappings of another type' => [smallMap(['mappings' => []])],
        'sources of another type' => [smallMap(['sources' => 'a'])],
        'a character outside the alphabet' => [smallMap(['mappings' => 'AA*A'])],
        'a value cut short' => [smallMap(['mappings' => 'AAAg'])],
        'a value without end' => [smallMap(['mappings' => str_repeat('g', 50).'A'])],
        'two fields' => [smallMap(['mappings' => 'AA'])],
        'columns out of order' => [smallMap(['mappings' => 'EAAA,DAAA'])],
        'a column below zero' => [smallMap(['mappings' => 'DAAA'])],
        'a source that is not there' => [smallMap(['mappings' => 'ACAA'])],
        'a source below zero' => [smallMap(['mappings' => 'ADAA'])],
        'a line below zero' => [smallMap(['mappings' => 'AADA'])],
        'a segment with no source' => [smallMap(['mappings' => 'A'])],
        'a source with no name' => [smallMap(['sources' => [null]])],
    ]);

    it('ignores a name that is not there', function () {
        writeMap($this->work.'/maps/app.js.map', smallMap(['mappings' => 'AAAAE']));

        $line = mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], ['observability-log.client.source_maps' => $this->work.'/maps']);

        expect($line['exception.stacktrace'])->toBe("RangeError: x\n    at src/a.ts:1:1");
    });

    it('never follows a sourceMappingURL or an address in the map', function () {
        writeMap($this->work.'/maps/app.js', "x\n//# sourceMappingURL=https://app.example.com/app.js.map");
        $line = mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], ['observability-log.client.source_maps' => $this->work.'/maps']);

        expect($line['source_mapped'])->toBeFalse();
        Http::assertNothingSent();

        foreach (File::allFiles(dirname(__DIR__).'/src/SourceMaps') as $file) {
            expect($file->getContents())->not->toMatch('/sourceMappingURL|curl_|Http::|fsockopen|stream_socket/i');
        }
    });
});

describe('what a line and a lookup may hold', function () {
    it('keeps nothing of the source code', function () {
        mappedLine();
        $lookup = file_get_contents(builtLookups()[0]);

        expect(file_get_contents($this->work.'/builds/one/assets/app-Ab12Cd34.js.map'))->toContain('globalThis')
            ->and($lookup)->toContain('src/lib/club.ts')->toContain('findMembers')
            ->not->toContain('globalThis')->not->toContain('No club');
    });

    it('normalises the path of a source', function (string $path, string $expected) {
        expect(LookupBuilder::normalisePath($path))->toBe($expected);
    })->with([
        ['../../resources/js/pages/club/Show.tsx', 'resources/js/pages/club/Show.tsx'],
        ['./../resources/js/pages/club/Show.tsx', 'resources/js/pages/club/Show.tsx'],
        ['../../../../Users/jane/app/src/a.ts', 'src/a.ts'],
        ['/Users/jane/app/src/a.ts', 'src/a.ts'],
        ['file:///home/jane/app/a.ts', 'app/a.ts'],
        ['C:\\Users\\jane\\app\\src\\a.ts', 'src/a.ts'],
        ['../../C:/Users/jane/app/src/a.ts', 'src/a.ts'],
        ['Users/jane/app/src/a.ts', 'src/a.ts'],
        ['../../users/jane/app/src/a.ts', 'src/a.ts'],
        ['../../HOME/jane/app/src/a.ts', 'src/a.ts'],
        ['../../Builds/jane/app/src/a.ts', 'src/a.ts'],
        ['/Users/jane/a.ts', 'a.ts'],
        ['/users/jane/a.ts', 'a.ts'],
        ['/HOME/jane/a.ts', 'a.ts'],
        ['../../home/jane/a.ts', 'a.ts'],
        ['C:\\Users\\jane\\a.ts', 'a.ts'],
        ['/mnt/c/Users/jane/a.ts', 'a.ts'],
        ['/home/jane/app/a.ts', 'app/a.ts'],
        ['/Users/a.ts', 'Users/a.ts'],
        ['/Users/jane/node_modules/a/index.js', 'node_modules/a/index.js'],
        ['../../jane/app/src/a.ts', 'jane/app/src/a.ts'],
        ['../../../builds/jane/app/node_modules/a/lib/index.js', 'node_modules/a/lib/index.js'],
        ['../../resources/js/users/home/Show.tsx', 'resources/js/users/home/Show.tsx'],
        ['/Users/jane/app/src/club.ts', 'src/club.ts'],
        ['file:///home/jane/app/club.ts', 'app/club.ts'],
        ['file:/home/jane/app/src/club.ts', 'src/club.ts'],
        ['../../../../Users/jane/app/club.ts', 'app/club.ts'],
        ['src/../../../home/jane/app/club.ts', 'app/club.ts'],
        ['webpack:///Users/jane/app/src/club.ts', 'src/club.ts'],
        ['webpack://shop//Users/jane/app/src/club.ts', 'src/club.ts'],
        ['webpack://shop/C:/Users/jane/app/src/club.ts', 'src/club.ts'],
        ['/@fs/Users/jane/app/src/club.ts', 'src/club.ts'],
        ['//server/jane/app/src/club.ts', 'src/club.ts'],
        ['/Users/jane/app/node_modules/a/node_modules/@b/c/index.js', 'node_modules/@b/c/index.js'],
        ['../../node_modules/a/lib/deep/index.js', 'node_modules/a/lib/deep/index.js'],
        ['src/node_modules/a/lib/index.js', 'src/node_modules/a/lib/index.js'],
        ['src/lib/deep/er/club.ts', 'src/lib/deep/er/club.ts'],
        ['/club.ts', 'club.ts'],
        ['./src/club.ts', 'src/club.ts'],
        ['webpack://my-app/./src/club.ts?a1b2', 'src/club.ts'],
        ['webpack:///./src/club.ts', 'src/club.ts'],
        ['webpack:///src/pages/club/a.ts', 'src/pages/club/a.ts'],
        ['webpack://app/./src/pages/club/a.ts', 'src/pages/club/a.ts'],
        ['webpack://app/src/pages/club/a.ts', 'src/pages/club/a.ts'],
        ['webpack-internal:///./src/pages/club/a.ts', 'src/pages/club/a.ts'],
        ['webpack-internal:///(app-pages-browser)/./src/pages/club/a.ts', 'src/pages/club/a.ts'],
        ['webpack:///./home/jane/app/src/a.ts', 'src/a.ts'],
        ['webpack://app/./C:/Users/jane/a.ts', 'a.ts'],
        ['/%55sers/jane/a.ts', 'a.ts'],
        ['%2FUsers%2Fjane%2Fa.ts', 'a.ts'],
        ['%2e%2e/%2e%2e/resources/js/pages/club/a.ts', 'resources/js/pages/club/a.ts'],
        ['resources/js/my%20page/club/a.ts', 'resources/js/my%20page/club/a.ts'],
        ['resources/js/100%2525/club/a.ts', 'resources/js/100%25/club/a.ts'],
        ['@fs/data/jane/app/src/a.ts', 'src/a.ts'],
        ['../../@fs/data/jane/app/src/a.ts', 'src/a.ts'],
        ['./@fs/C:/Users/jane/a.ts', 'a.ts'],
        ['http://localhost:5173/@fs/data/jane/app/src/a.ts', 'src/a.ts'],
        ['webpack:///../node_modules/a/index.js', 'node_modules/a/index.js'],
        ['https://user:secret@cdn.example.com/src/club.ts?token=x#y', 'src/club.ts'],
        ['C:\\Users\\jane\\app\\src\\club.ts', 'src/club.ts'],
        ['\\\\server\\jane\\src\\club.ts', 'src/club.ts'],
        ['src/lib/../club.ts', 'src/club.ts'],
        ['app/(group)/my page.tsx', 'app/%28group%29/my%20page.tsx'],
        ["src/a\nat x (b.ts:1:1)", 'src/a%0Aat%20x%20%28b.ts%3A1%3A1%29'],
        ['../..', ''],
        [str_repeat('a', 501), ''],
    ]);

    it('takes a configured root off the front of a source path', function (string $path, array $roots, string $expected) {
        expect(LookupBuilder::normalisePath($path, $roots))->toBe($expected);
    })->with([
        ['/home/ci/app/resources/js/lib/club.ts', ['/home/ci/app'], 'resources/js/lib/club.ts'],
        ['/home/ci/app/resources/js/lib/club.ts', ['/home/ci/app/', '/home'], 'resources/js/lib/club.ts'],
        ['file:///home/ci/app/resources/js/lib/club.ts', ['/home/ci/app'], 'resources/js/lib/club.ts'],
        ['c:\\ci\\app\\resources\\js\\club.ts', ['C:\\ci\\app'], 'resources/js/club.ts'],
        ['../../resources/js/lib/club.ts', ['../..'], 'resources/js/lib/club.ts'],
        ['../../../resources/js/lib/club.ts', ['../..'], 'resources/js/lib/club.ts'],
        ['../../../home/jane/js/lib/club.ts', ['../..'], 'lib/club.ts'],
        ['/srv/ci/app/home/pages/club/Show.tsx', ['/srv/ci/app'], 'home/pages/club/Show.tsx'],
        ['/home/ci/application/js/lib/club.ts', ['/home/ci/app'], 'lib/club.ts'],
        ['/home/ci/app/../jane/js/lib/club.ts', ['/home/ci/app'], 'lib/club.ts'],
        ['src/lib/club.ts', ['/home/ci/app', '', '/'], 'src/lib/club.ts'],
        ['../../../home/ci/app/src/deep/x/a.ts', ['/home/ci/app'], 'src/deep/x/a.ts'],
        ['../../../home/ci/app/src/deep/x/a.ts', ['home/ci/app'], 'src/deep/x/a.ts'],
        ['/home/ci/app/src/deep/x/a.ts', ['home/ci/app'], 'src/deep/x/a.ts'],
        ['../../../home/ci/app/src/deep/x/a.ts', ['../..', '/home/ci/app'], 'src/deep/x/a.ts'],
        ['../../../home/ci/application/src/deep/x/a.ts', ['/home/ci/app'], 'x/a.ts'],
        ['../../c:/ci/app/src/deep/x/a.ts', ['C:\\ci\\app'], 'src/deep/x/a.ts'],
        ['webpack:///home/ci/app/src/deep/x/a.ts', ['/home/ci/app'], 'src/deep/x/a.ts'],
        ['../../@fs/home/ci/app/src/deep/x/a.ts', ['/home/ci/app'], 'src/deep/x/a.ts'],
        ['/home/ci/my%20app/src/deep/x/a.ts', ['/home/ci/my app'], 'src/deep/x/a.ts'],
    ]);

    it('writes no path of the machine that built the script, and gives two machines one fingerprint', function (array $first, array $second) {
        $line = function (array $overrides) {
            writeMap($this->work.'/maps/app.js.map', smallMap($overrides));

            return mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], [
                'observability-log.client.source_maps' => $this->work.'/maps',
                'observability-log.client.source_map_roots' => [],
            ]);
        };
        [$a, $b] = [$line($first), $line($second)];

        expect($a['exception.stacktrace'])->toBe("RangeError: x\n    at src/a.ts:1:1")->toBe($b['exception.stacktrace'])
            ->and($a['fingerprint'])->toBe($b['fingerprint'])
            ->and(file_get_contents(builtLookups()[0]).file_get_contents(builtLookups()[1]))->not->toContain('jane')->not->toContain('runner');
    })->with([
        'absolute' => [['sources' => ['/Users/jane/app/src/a.ts']], ['sources' => ['/home/runner/work/app/src/a.ts']]],
        'by address' => [['sources' => ['file:///Users/jane/app/src/a.ts']], ['sources' => ['C:\\runner\\app\\src\\a.ts']]],
        'climbing out' => [['sources' => ['../../../Users/jane/app/src/a.ts']], ['sources' => ['../../runner/src/a.ts']]],
        'in the source root' => [['sourceRoot' => '/Users/jane/app', 'sources' => ['src/a.ts']], ['sourceRoot' => '/home/runner/', 'sources' => ['src/a.ts']]],
        'encoded beside a source root' => [['sourceRoot' => 'resources', 'sources' => ['%2FUsers%2Fjane%2Fapp%2Fsrc%2Fa.ts']], ['sourceRoot' => 'resources', 'sources' => ['@fs/home/runner/src/a.ts']]],
        'beside a source root' => [['sourceRoot' => 'resources', 'sources' => ['/Users/jane/app/src/a.ts']], ['sourceRoot' => 'resources', 'sources' => ['file:///home/runner/src/a.ts']]],
    ]);

    it('treats every machine folder as the start of an absolute path', function (string $folder) {
        expect(LookupBuilder::normalisePath("../../../{$folder}/jane/app/src/a.ts"))->toBe('src/a.ts');
    })->with(['Users', 'home', 'root', 'var', 'private', 'tmp', 'opt', 'mnt', 'srv', 'usr', 'workspace', 'builds', 'github', 'runner']);

    it('gives two machines with roots of their own one full path and one fingerprint', function () {
        $line = function (string $root) {
            writeMap($this->work.'/maps/app.js.map', smallMap(['sources' => [$root.'/resources/js/pages/club/Show.tsx']]));

            return mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], [
                'observability-log.client.source_maps' => $this->work.'/maps',
                'observability-log.client.source_map_roots' => [$root],
            ]);
        };
        [$a, $b] = [$line('/Users/jane/app'), $line('/home/runner/work/app')];

        expect($a['exception.stacktrace'])->toContain('at resources/js/pages/club/Show.tsx:1:1')->toBe($b['exception.stacktrace'])
            ->and($a['fingerprint'])->toBe($b['fingerprint']);
    });

    it('builds a lookup again when the roots change', function () {
        expect(mappedLine()['exception.stacktrace'])->toContain('src/lib/club.ts')
            ->and(mappedLine(config: ['observability-log.client.source_map_roots' => ['../../../src']])['exception.stacktrace'])->toContain('(lib/club.ts')->not->toContain('src/lib');
    });

    it('puts the source root before the source', function () {
        writeMap($this->work.'/maps/app.js.map', smallMap(['sourceRoot' => 'webpack://shop/resources/']));

        $line = mappedLine(['stack' => frameStack('https://app.example.com/app.js', 1, 1)], ['observability-log.client.source_maps' => $this->work.'/maps']);

        expect($line['exception.stacktrace'])->toBe("RangeError: x\n    at resources/src/a.ts:1:1");
    });

    it('writes only function, file name, line and column under the strict preset', function (string $naming, string $field) {
        $config = [
            'observability-log.naming' => $naming,
            'observability-log.fields.enforce' => true,
            'observability-log.fields.preset' => 'strict',
            'observability-log.fields.unlisted' => 'throw',
        ];
        $line = mappedLine(config: $config);

        expect($line[$field])->toBe("    at findMembers (club.ts:11:15)\n    at loadClub (club.ts:4:21)\n    at Object.m [as open] (main.ts:4:23)")
            ->and($line['source_mapped'])->toBeTrue()
            ->and(json_encode($line))->not->toContain('src')->not->toContain('No club');

        ClientSensor::extend(fn ($request, $kind, $entry) => ['source_mapped' => 'Ann Smith'] + $entry);

        expect(mappedLine(config: $config))->not->toHaveKey('source_mapped');
    })->with([['otel', 'exception.stacktrace'], ['legacy', 'stack']]);

    it('holds the mapped paths to the deny rules', function (array $rule, string $naming, string $field) {
        $line = mappedLine(config: ['observability-log.naming' => $naming, ...$rule]);

        expect($line)->not->toHaveKey($field)->and($line['fingerprint'])->toMatch('/\A[0-9a-f]{16}\z/');
    })->with([
        'value' => [['observability-log.fields.never.values' => ['/lib\/club/']]],
        'field' => [['observability-log.fields.never.fields' => ['exception.stacktrace']]],
        'older field' => [['observability-log.fields.never.lines' => ['client.error' => ['stack']]]],
    ])->with([['otel', 'exception.stacktrace'], ['legacy', 'stack']]);

    it('drops a stack that holds a denied value rather than mapping it away', function () {
        $line = mappedLine(
            ['stack' => str_replace('.js:1:118', '.js?u=ann@example.test:1:118', FIRST_STACK).str_repeat('x', 5000)],
            ['observability-log.fields.never.values' => ['/ann@example/']],
        );

        expect($line)->not->toHaveKey('exception.stacktrace');
    });

    it('can have source_mapped denied', function (string $naming) {
        expect(mappedLine(config: ['observability-log.naming' => $naming, 'observability-log.fields.never.fields' => ['source_mapped']]))->not->toHaveKey('source_mapped');
    })->with(['otel', 'legacy']);
});

describe('observability-log:source-maps', function () {
    it('says so and succeeds while source maps are off', function (mixed $value) {
        config(['observability-log.client.source_maps' => $value]);

        $this->artisan('observability-log:source-maps')->expectsOutputToContain('Source maps are off')->assertExitCode(0);

        expect(builtLookups())->toBe([]);
    })->with([null, '', false]);

    it('builds the lookups of the configured directory once', function () {
        $this->artisan('observability-log:source-maps')->expectsOutput('Built 1 source map lookup, 0 already built.')->assertExitCode(0);
        $this->artisan('observability-log:source-maps')->expectsOutput('Built 0 source map lookups, 1 already built.')->assertExitCode(0);

        [$lookup] = builtLookups();
        touch($lookup, $time = time() - 3600);

        expect(mappedLine()['source_mapped'])->toBeTrue()->and(builtLookups())->toBe([$lookup])->and(filemtime($lookup))->toBe($time);
    });

    it('builds a directory given to it, and names the maps it cannot use', function () {
        writeMap($this->work.'/maps/a/good.js.map', smallMap());
        writeMap($this->work.'/maps/broken.js.map', '{');
        writeMap($this->work.'/maps/large.js.map', str_repeat(' ', 2000));
        writeMap($this->work.'/maps/readme.txt', 'x');
        config(['observability-log.client.source_maps' => RecordingResolver::class, 'observability-log.client.source_map_max_bytes' => 1000]);

        $this->artisan('observability-log:source-maps', ['directory' => $this->work.'/maps'])
            ->expectsOutputToContain('Not usable: '.$this->work.'/maps/broken.js.map')
            ->expectsOutputToContain('Not usable: '.$this->work.'/maps/large.js.map (over client.source_map_max_bytes)')
            ->expectsOutput('Built 1 source map lookup, 0 already built.')
            ->assertExitCode(0);
    });

    it('asks for a directory when a resolver class is set', function () {
        config(['observability-log.client.source_maps' => RecordingResolver::class]);

        $this->artisan('observability-log:source-maps')->expectsOutputToContain('Give the directory')->assertExitCode(0);
    });

    it('fails on a directory that is not there', function () {
        $this->artisan('observability-log:source-maps', ['directory' => $this->work.'/none'])->expectsOutputToContain('There is no directory')->assertExitCode(1);
    });

    it('keeps a lookup whose map is still there, however old', function () {
        $this->artisan('observability-log:source-maps')->assertExitCode(0);
        [$lookup] = builtLookups();
        touch($lookup, $old = time() - 31 * 86400);

        $this->artisan('observability-log:source-maps')->expectsOutput('Built 0 source map lookups, 1 already built.')->assertExitCode(0);
        clearstatcache();

        expect(builtLookups())->toBe([$lookup])->and(filemtime($lookup))->toBeGreaterThan($old);
    });

    it('keeps a lookup that requests still read', function () {
        mappedLine();
        [$lookup] = builtLookups();
        touch($lookup, time() - 31 * 86400);
        mappedLine();
        config(['observability-log.client.source_maps' => $this->work.'/builds/two']);

        $this->artisan('observability-log:source-maps')->assertExitCode(0);

        expect(builtLookups())->toHaveCount(2)->toContain($lookup);
    });

    it('removes lookups not used for 30 days', function () {
        $this->artisan('observability-log:source-maps')->assertExitCode(0);
        touch(builtLookups()[0], time() - 31 * 86400);
        config(['observability-log.client.source_maps' => $this->work.'/builds/two']);

        $this->artisan('observability-log:source-maps')->assertExitCode(0);

        expect(builtLookups())->toHaveCount(1);
    });
});

it('reads the settings and falls back to the defaults', function () {
    config(['observability-log.client.source_map_max_bytes' => 0, 'observability-log.client.source_map_max_frames' => 'x']);

    expect(SourceMapSettings::maxBytes())->toBe(16777216)->and(SourceMapSettings::maxFrames())->toBe(20)
        ->and(Lookup::open($this->work.'/none'))->toBeNull();
});
