<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as ContextRepository;
use Illuminate\Support\Facades\Context;

class Identity
{
    /** @var list<string> */
    public const SLOTS = ['session_id', 'pseudonym_id'];

    public static function set(?string $sessionId = null, ?string $pseudonymId = null): void
    {
        foreach (['session_id' => $sessionId, 'pseudonym_id' => $pseudonymId] as $slot => $value) {
            if ($value !== null && self::valid($slot, $value)) {
                Context::add($slot, $value);
            }
        }
    }

    public static function forget(): void
    {
        foreach (self::SLOTS as $slot) {
            Context::forget($slot);
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function stamp(array $entry): array
    {
        foreach (self::SLOTS as $slot) {
            if (self::pattern($slot) === null) {
                continue;
            }

            $value = Context::get($slot);

            if (self::valid($slot, $value)) {
                $entry[$slot] = $value;

                continue;
            }

            Context::forget($slot);

            if (array_key_exists($slot, $entry) && ! self::valid($slot, $entry[$slot])) {
                unset($entry[$slot]);
            }
        }

        return $entry;
    }

    public static function dehydrating(ContextRepository $context): void
    {
        foreach (self::SLOTS as $slot) {
            if (self::enabled($slot) && ! self::valid($slot, $context->get($slot))) {
                $context->forget($slot);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<array-key, mixed>
     */
    public static function scrub(array $fields): array
    {
        foreach (self::SLOTS as $slot) {
            if (array_key_exists($slot, $fields) && self::pattern($slot) !== null && ! self::valid($slot, $fields[$slot])) {
                unset($fields[$slot]);
            }
        }

        return $fields;
    }

    public static function anyEnabled(): bool
    {
        foreach (self::SLOTS as $slot) {
            if (self::enabled($slot)) {
                return true;
            }
        }

        return false;
    }

    public static function enabled(string $slot): bool
    {
        return self::pattern($slot) !== null;
    }

    public static function valid(string $slot, mixed $value): bool
    {
        $pattern = self::pattern($slot);

        if ($pattern === null || ! is_string($value) || $value === '') {
            return false;
        }

        if (@preg_match($pattern, $value) !== 1) {
            return false;
        }

        return $slot !== 'session_id' || ! self::isLaravelSessionId($value);
    }

    private static function isLaravelSessionId(string $value): bool
    {
        $request = app()->bound('request') ? app('request') : null;

        return $request instanceof Request
            && $request->hasSession()
            && $request->session()->getId() === $value;
    }

    private static function pattern(string $slot): ?string
    {
        $pattern = config('observability-log.identity.'.$slot);

        return is_string($pattern) && $pattern !== '' ? $pattern : null;
    }
}
