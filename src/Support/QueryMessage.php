<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Illuminate\Database\QueryException;
use Throwable;

class QueryMessage
{
    public static function for(Throwable $e): string
    {
        return FieldList::enforcing() || config('observability-log.exceptions.mask_query_bindings', false)
            ? self::masked($e)
            : $e->getMessage();
    }

    private static function masked(Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return self::rebuild($e);
        }

        $message = $e->getMessage();

        // Laravel copies a query's message into the exceptions that wrap it (DeadlockException, ViewException).
        for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            if ($previous instanceof QueryException) {
                $message = str_replace($previous->getMessage(), self::rebuild($previous), $message);
            }
        }

        return $message;
    }

    private static function rebuild(QueryException $e): string
    {
        $previous = $e->getPrevious();

        $details = method_exists($e, 'formatConnectionDetails')
            ? (fn (): string => $this->formatConnectionDetails())->call($e)
            : '';

        return sprintf(
            '%s (Connection: %s%s, SQL: %s)',
            $previous === null ? '' : self::masked($previous),
            $e->getConnectionName(),
            $details,
            $e->getSql()
        );
    }
}
