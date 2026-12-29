<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

class QueryMessage
{
    /** @param  Throwable|null  $outermost  the exception whose previous chain this one is read from */
    public static function for(Throwable $e, ?Throwable $outermost = null): string
    {
        $mode = QueryBindings::mode();

        if ($mode === QueryBindings::SHOW) {
            return OutgoingAddress::clean($e->getMessage());
        }

        $context = null;

        for ($above = $outermost; $above !== null && $above !== $e; $above = $above->getPrevious()) {
            $context = $above instanceof QueryException ? QueryBindings::sql($above, $mode)[1] : $context;
        }

        return OutgoingAddress::clean(self::clean($e, $mode, $context));
    }

    /** @param  QueryContext|null  $context  set for an exception beneath a failed query, whose text is the driver's */
    private static function clean(Throwable $e, string $mode, ?QueryContext $context = null): string
    {
        if ($e instanceof QueryException) {
            return self::rebuild($e, $mode);
        }

        $message = $e->getMessage();
        $copies = self::copies($e, $message, $mode, $context);

        if ($context === null && ! $e instanceof PDOException) {
            return $copies === [] ? $message : strtr($message, $copies);
        }

        return self::around($copies, $message, $mode, $context);
    }

    /**
     * What a message may repeat from the exceptions beneath it, longest first. Laravel copies a query's message into those that wrap it (DeadlockException, ViewException).
     *
     * @return array<array-key, string> each text and its cleaned form
     */
    private static function copies(Throwable $e, string $message, string $mode, ?QueryContext $context): array
    {
        $copies = [];

        for ($previous = $e->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            [$sql, $own] = $previous instanceof QueryException ? QueryBindings::sql($previous, $mode) : [null, $context];

            if ($previous instanceof PDOException || $context !== null) {
                $copies[$previous->getMessage()] ??= self::clean($previous, $mode, $context);
            }

            if ($previous instanceof PDOException && is_string($text = $previous->errorInfo[2] ?? null)) {
                $copies[$text] ??= DriverMessage::clean($text, $mode, $own);
            }

            if ($previous instanceof QueryException) {
                $copies[(string) $previous->getSql()] ??= $sql;
                $raw = self::rawSql($previous, strtr($message, array_fill_keys(array_filter(array_keys($copies), static fn (int|string $copy) => $copy !== ''), '')));
                $copies[$raw ?? ''] ??= $sql;
            }

            $context = $own;
        }

        unset($copies['']);
        uksort($copies, static fn (int|string $one, int|string $other) => strlen((string) $other) <=> strlen((string) $one));

        return $copies;
    }

    /** The query with its values in it, when the message seems to hold it. The framework may connect to the database to write them. */
    private static function rawSql(QueryException $e, string $message): ?string
    {
        $start = substr((string) $e->getSql(), 0, strcspn((string) $e->getSql(), '?'));

        if ($start === '' || ! str_contains($message, $start) || ! method_exists($e, 'getRawSql')) {
            return null;
        }

        try {
            return $e->getRawSql();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Cleans a message as the database's own text, apart from the copies in it.
     *
     * @param  array<array-key, string>  $copies  each message beneath and its cleaned form
     */
    private static function around(array $copies, string $message, string $mode, ?QueryContext $context): string
    {
        foreach ($copies as $copy => $cleaned) {
            if (str_contains($message, (string) $copy)) {
                return implode($cleaned, array_map(
                    static fn (string $part) => self::around($copies, $part, $mode, $context),
                    explode((string) $copy, $message),
                ));
            }
        }

        return DriverMessage::clean($message, $mode, $context);
    }

    private static function rebuild(QueryException $e, string $mode): string
    {
        [$sql, $context] = QueryBindings::sql($e, $mode);
        $previous = $e->getPrevious();

        $details = method_exists($e, 'formatConnectionDetails')
            ? (fn (): string => $this->formatConnectionDetails())->call($e)
            : '';

        return sprintf(
            '%s (Connection: %s%s, SQL: %s)',
            $previous === null ? '' : self::clean($previous, $mode, $context),
            $e->getConnectionName(),
            $details,
            $sql
        );
    }
}
