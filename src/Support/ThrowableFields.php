<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Throwable;

class ThrowableFields
{
    /**
     * @return array<string, mixed>
     */
    public static function for(Throwable $e): array
    {
        $fields = self::one($e);
        $max = config('observability-log.exceptions.previous_max_depth', 3);
        $max = is_numeric($max) ? (int) $max : PHP_INT_MAX;
        $chain = [];

        for ($previous = $e->getPrevious(); $previous !== null && count($chain) < $max; $previous = $previous->getPrevious()) {
            $chain[] = self::one($previous, $e);
        }

        return $chain === [] ? $fields : [...$fields, 'previous' => $chain];
    }

    /**
     * @return array{class: string, message: string, code: mixed, file: string, line: int, trace: list<string>}
     */
    private static function one(Throwable $e, ?Throwable $outermost = null): array
    {
        return [
            'class' => get_class($e),
            'message' => QueryMessage::for($e, $outermost),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => self::trace($e),
        ];
    }

    /**
     * @return list<string>
     */
    private static function trace(Throwable $e): array
    {
        $max = config('observability-log.exceptions.trace_args_max_frames', 50);
        $max = is_numeric($max) && (int) $max > 0 ? (int) $max : null;
        $frames = $e->getTrace();
        $trace = [];

        foreach (array_slice($frames, 0, $max) as $frame) {
            if (isset($frame['file'])) {
                $trace[] = $frame['file'].':'.($frame['line'] ?? 0);
            }
        }

        if ($max !== null && count($frames) > $max) {
            $trace[] = sprintf('... [truncated after %d frames]', $max);
        }

        return $trace;
    }
}
