<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Closure;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use Throwable;

class ParameterNames
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function apply(Throwable $e, ?int $limit = null): array
    {
        $frames = $e->getTrace();
        $named = array_slice($frames, 0, $limit);

        foreach ($named as $index => $frame) {
            if (! is_array($frame['args'] ?? null) || $frame['args'] === []) {
                continue;
            }

            try {
                $names = self::forFrame($frames, $index, $e);
            } catch (Throwable) {
                continue;
            }

            $args = [];

            foreach ($frame['args'] as $position => $value) {
                $args[$names[$position] ?? $position] = $value;
            }

            $named[$index]['args'] = $args;
        }

        return $named;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return array<int, string>
     */
    private static function forFrame(array $frames, int $index, Throwable $e): array
    {
        $function = $frames[$index]['function'];

        if (str_contains($function, '{closure')) {
            return self::forClosure($frames, $index, $e);
        }

        return self::names(isset($frames[$index]['class'])
            ? new ReflectionMethod($frames[$index]['class'], $function)
            : new ReflectionFunction($function));
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return array<int, string>
     */
    private static function forClosure(array $frames, int $index, Throwable $e): array
    {
        $function = $frames[$index]['function'];
        $file = $index === 0 ? $e->getFile() : ($frames[$index - 1]['file'] ?? null);
        $line = $index === 0 ? $e->getLine() : ($frames[$index - 1]['line'] ?? 0);

        // Before PHP 8.4 every closure has the same name, so only the internal function that called it identifies it.
        $holders = match (true) {
            str_contains($function, '{closure:') => $frames,
            isset($frames[$index]['file']) => [],
            default => array_slice($frames, $index + 1, 1),
        };

        $matches = [];

        foreach (self::closures($holders) as $closure) {
            $reflection = new ReflectionFunction($closure);

            if ($reflection->getName() === $function
                && $reflection->getFileName() === $file
                && $reflection->getStartLine() <= $line
                && $reflection->getEndLine() >= $line) {
                $names = self::names($reflection);
                $matches[implode(',', $names)] = $names;
            }
        }

        return count($matches) === 1 ? reset($matches) : [];
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     * @return list<Closure>
     */
    private static function closures(array $frames): array
    {
        $closures = [];

        foreach ($frames as $frame) {
            foreach ($frame['args'] ?? [] as $arg) {
                foreach (is_array($arg) ? $arg : [$arg] as $value) {
                    if ($value instanceof Closure) {
                        $closures[] = $value;
                    }
                }
            }
        }

        return $closures;
    }

    /**
     * @return array<int, string>
     */
    private static function names(ReflectionFunctionAbstract $function): array
    {
        $names = [];

        foreach ($function->getParameters() as $parameter) {
            if (! $parameter->isVariadic()) {
                $names[$parameter->getPosition()] = $parameter->getName();
            }
        }

        return $names;
    }
}
