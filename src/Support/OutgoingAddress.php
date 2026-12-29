<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use DevtimeLtd\LaravelObservabilityLog\OutgoingHttpSensor;

/** The addresses an application calls, without what must not be written. */
class OutgoingAddress
{
    private const WEB = '(?:https?|wss?):(?:\\\\?\/){2}';

    /** The end of any scheme, which is enough to find one. */
    private const SCHEME = '[a-z0-9+.-]:(?:\\\\?\/){2}';

    /** A password with a character in it that should have been encoded, such as a slash. What follows the colon is no port. */
    private const BROKEN_LOGIN = '[^\s"<>`\/?#@:\[]*:(?!\d*(?:[\/?#\\\\]|\z))[^\s"<>`@]*@';

    /**
     * The text with no user or password in its addresses, and no query string or fragment in a web address unless the outgoing HTTP sensor captures them.
     */
    public static function clean(string $text): string
    {
        $text = self::withoutLogin($text);

        return OutgoingHttpSensor::capturesQueryString()
            ? $text
            : (string) preg_replace('/('.self::WEB.'[^\s"<>`?#]*+)[?#][^\s"<>`]*+/i', '$1', $text);
    }

    public static function withoutLogin(string $text): string
    {
        $text = (string) preg_replace('/('.self::SCHEME.')[^\s"<>`\/?#\\\\]*@/i', '$1', $text);

        return (string) preg_replace('/('.self::SCHEME.')'.self::BROKEN_LOGIN.'/i', '$1', $text);
    }

    /** One address that may have another scheme, or none. */
    public static function addressWithoutLogin(string $address): string
    {
        $start = '/\A((?:(?:[a-z][a-z0-9+.-]*:)?\/\/)?)';
        $address = (string) preg_replace($start.'[^\s\/?#]*@/i', '$1', $address);

        return (string) preg_replace($start.self::BROKEN_LOGIN.'/i', '$1', $address);
    }
}
