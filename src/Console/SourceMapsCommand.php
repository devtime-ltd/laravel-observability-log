<?php

namespace DevtimeLtd\LaravelObservabilityLog\Console;

use DevtimeLtd\LaravelObservabilityLog\SourceMaps\DirectoryResolver;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\LookupStore;
use DevtimeLtd\LaravelObservabilityLog\SourceMaps\SourceMapSettings;
use FilesystemIterator;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Formatter\OutputFormatter;

class SourceMapsCommand extends Command
{
    protected $signature = 'observability-log:source-maps
                            {directory? : The directory of maps to read, instead of the one in client.source_maps}';

    protected $description = 'Build the lookups for the source maps of client errors ahead of time';

    public function handle(): int
    {
        if (! SourceMapSettings::enabled()) {
            $this->info('Source maps are off: client.source_maps is not set. Nothing was built.');

            return self::SUCCESS;
        }

        $argument = $this->argument('directory');
        $directory = is_string($argument) && $argument !== '' ? SourceMapSettings::absolute($argument) : SourceMapSettings::directory();

        if ($directory === null) {
            $this->warn('client.source_maps names a resolver class. Give the directory of the maps to build them ahead of time. Nothing was built.');

            return self::SUCCESS;
        }

        $root = realpath($directory);

        if ($root === false || ! is_dir($root)) {
            $this->error(OutputFormatter::escape('There is no directory at '.$directory.'.'));

            return self::FAILURE;
        }

        $built = $already = 0;

        foreach (self::maps($root) as $map) {
            if (LookupStore::isBuilt($map, SourceMapSettings::maxBytes())) {
                $already++;

                continue;
            }

            $lookup = LookupStore::for($map, SourceMapSettings::maxBytes());

            if ($lookup === null || $lookup->isEmpty()) {
                $this->warn(OutputFormatter::escape('Not usable: '.$map.(filesize($map) > SourceMapSettings::maxBytes() ? ' (over client.source_map_max_bytes)' : '')));

                continue;
            }

            $built++;
        }

        LookupStore::prune();

        $this->info(sprintf('Built %d source map %s, %d already built.', $built, $built === 1 ? 'lookup' : 'lookups', $already));

        return self::SUCCESS;
    }

    /** @return list<string> */
    private static function maps(string $root): array
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );

        $maps = [];

        foreach ($files as $file) {
            $real = str_ends_with($file->getFilename(), '.map') ? realpath($file->getPathname()) : false;

            if ($real !== false && DirectoryResolver::isInside($real, $root) && is_file($real)) {
                $maps[] = $real;
            }
        }

        sort($maps);

        return $maps;
    }
}
