<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

/** The browser's track() line, and the older names an application's config or an already loaded page may still use for it. */
class ClientAction
{
    public const LINE = 'client.action';

    public const FIELD = 'action';

    public const OLD_LINE = 'client.event';

    public const OLD_FIELD = 'event';

    public static function message(): string
    {
        $messages = config('observability-log.client.messages');

        foreach ([self::FIELD => self::LINE, self::OLD_FIELD => self::OLD_LINE] as $key => $default) {
            $message = is_array($messages) ? ($messages[$key] ?? null) : null;

            if (is_string($message) && $message !== '' && $message !== $default) {
                return $message;
            }
        }

        return self::LINE;
    }

    public static function currentKind(mixed $kind): mixed
    {
        return $kind === self::OLD_FIELD ? self::FIELD : $kind;
    }
}
