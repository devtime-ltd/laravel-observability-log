<?php

namespace DevtimeLtd\LaravelObservabilityLog\Support;

use Closure;
use Throwable;

class ClientErrorClassifier
{
    /** @var list<string> */
    public const CLASSES = ['noise', 'chunk_load', 'network', 'third_party', 'app'];

    /** @var list<string> */
    public const EXTENSION_SCHEMES = ['chrome-extension:', 'moz-extension:', 'safari-extension:', 'safari-web-extension:', 'webkit-masked-url:'];

    private const MAX_LINES = 100;

    private const MAX_LINE_BYTES = 2048;

    private const MAX_MESSAGE_BYTES = 2048;

    private const MESSAGE_MAX = 200;

    private const NOISE = [
        '/\A\s*(?:uncaught\s+)?script error\W*\z/i',
        '/ResizeObserver loop/i',
        '/\A\s*(?:uncaught\s+(?:\(in promise\)\s*)?)?non-error (?:promise rejection|exception) captured(?: with (?:value|keys):\s*(?:undefined|null|\[object has no keys\]|\{\}|\[\])?)?\W*\z/i',
    ];

    private const EMPTY_REJECTIONS = ['unhandled rejection', 'undefined', 'null', '[object object]', '{}'];

    private const WHOLE_MESSAGE_PREFIX = '/\A\s*(?:Uncaught\s+(?:\(in promise\)\s*)?)?(?:[A-Za-z]*(?:Error|Exception):\s*)?(?:';

    private const WHOLE_MESSAGE_SUFFIX = ')\s*[.!]?\s*\z/i';

    private const CHUNK_LOAD = [
        'Loading (?:CSS )?chunk [\w\-~.]+ failed\.?(?:\s*\([^)]*\))?',
        'Failed to fetch dynamically imported module(?::\s*\S+)?',
        'error loading dynamically imported module(?::\s*\S+)?',
        'Importing a module script failed(?::\s*\S+)?',
        'Unable to preload CSS for \S+',
    ];

    private const NETWORK = [
        'Failed to fetch(?: \([^)]*\))?',
        'NetworkError when attempting to fetch resource',
        'Load failed(?: \([^)]*\))?',
        'Network request failed',
        'Network Error',
        'The Internet connection appears to be offline',
        'The network connection was lost',
        '(?:The|This) operation was aborted',
        'signal is aborted(?: without reason)?',
        'The user aborted a request',
        'Request aborted',
        'signal timed out',
        'The request timed out',
        'timeout of \d+\s*ms exceeded',
        'net::ERR_TIMED_OUT',
    ];

    private const NETWORK_TYPES = ['aborterror', 'timeouterror', 'networkerror'];

    private const UNNAMED_FUNCTIONS = ['<anonymous>', 'anonymous', 'global code', 'eval code', 'module code'];

    /**
     * What the line itself will not keep is read for the class and left out of the fingerprint, where a guess could be checked against it.
     *
     * @param  list<string>  $firstPartyHosts
     * @param  bool  $pageAddressKept  whether a frame in the page itself, rather than in a script file, may be told apart by its address
     * @return array{error_class: string, fingerprint: string}
     */
    public static function classify(
        ?string $message,
        ?string $type = null,
        ?string $source = null,
        ?string $stack = null,
        ?string $pageHost = null,
        array $firstPartyHosts = [],
        bool $messageKept = true,
        bool $typeKept = true,
        bool $pageAddressKept = true,
    ): array {
        try {
            $hosts = self::hostList($pageHost, $firstPartyHosts);
            $frames = self::frames($stack);
            $class = self::errorClass((string) $message, (string) $type, $source, $frames, $hosts);

            return ['error_class' => $class, 'fingerprint' => self::fingerprint($class, $typeKept ? (string) $type : '', $messageKept ? (string) $message : null, $frames, $hosts, $pageAddressKept)];
        } catch (Throwable) {
            return ['error_class' => 'app', 'fingerprint' => self::hash(['app', '', ''])];
        }
    }

    /**
     * @param  list<string>  $firstPartyHosts
     */
    public static function isOwnScript(string $file, ?string $pageHost, array $firstPartyHosts): bool
    {
        return self::inApp($file, self::hostList($pageHost, $firstPartyHosts));
    }

    /**
     * @param  list<array{function: ?string, file: string}>  $frames
     * @param  list<string>|null  $hosts
     */
    private static function errorClass(string $message, string $type, ?string $source, array $frames, ?array $hosts): string
    {
        $top = self::topUrlFrame($frames);

        if (self::isNoise($message, $type, $source, $top)) {
            return 'noise';
        }

        if (strcasecmp(trim($type), 'ChunkLoadError') === 0 || self::matchesWholeMessage(self::CHUNK_LOAD, $message)) {
            return 'chunk_load';
        }

        if (in_array(strtolower(trim($type)), self::NETWORK_TYPES, true) || self::matchesWholeMessage(self::NETWORK, $message)) {
            return 'network';
        }

        $location = $top !== null ? $top['file'] : self::locationFile((string) $source);

        if ($hosts !== null && $location !== null) {
            $host = self::hostOf($location);

            if ($host !== null && ! self::hostAllowed($host, $hosts)) {
                return 'third_party';
            }
        }

        return 'app';
    }

    /**
     * @return list<array{function: ?string, file: string}>
     */
    private static function frames(?string $stack): array
    {
        if ($stack === null || $stack === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $stack, self::MAX_LINES + 1);
        $frames = [];

        foreach (array_slice($lines === false ? [] : $lines, 0, self::MAX_LINES) as $line) {
            $frame = self::parseLine(substr($line, 0, self::MAX_LINE_BYTES));

            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @param  list<array{function: ?string, file: string}>  $frames
     * @param  list<string>|null  $hosts
     */
    private static function fingerprint(string $class, string $type, ?string $message, array $frames, ?array $hosts, bool $pageAddressKept): string
    {
        $parts = [$class, self::allowed(trim($type))];
        $function = '';

        $own = array_values(array_filter($frames, static fn (array $frame) => self::inApp($frame['file'], $hosts)));
        $written = array_values(array_filter($own, static fn (array $frame) => ! str_contains('/'.$frame['file'], '/node_modules/')));
        $frame = $written[0] ?? $own[0] ?? null;

        if ($frame !== null) {
            $parts[] = $pageAddressKept || BrowserStack::isScript($frame['file'])
                ? 'file:'.self::allowed(FieldList::blankField('source', $frame['file']), self::filePath(...))
                : 'file:inline';
            $function = self::allowed((string) $frame['function'], self::functionName(...));
        }

        if ($function !== '') {
            $parts[] = 'function:'.$function;
        } elseif ($message !== null) {
            $parts[] = 'message:'.self::allowed(FieldList::blankField('error_message', $message), self::normaliseMessage(...));
        }

        return self::hash($parts);
    }

    /** @param (Closure(string): string)|null $reduce */
    private static function allowed(string $value, ?Closure $reduce = null): string
    {
        if (FieldList::deniesValue($value)) {
            return RequestContext::REDACTED;
        }

        return $reduce === null ? $value : $reduce($value);
    }

    private static function normaliseMessage(string $message): string
    {
        $message = substr($message, 0, self::MAX_MESSAGE_BYTES);

        $replacements = [
            '/\b[a-z][a-z0-9+.\-]*:\/\/[^\s\'"<>()]+/i' => '<url>',
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '<uuid>',
            '/"[^"]{0,500}"|\'[^\']{0,500}\'|`[^`]{0,500}`/' => '<str>',
            '/\b0x[0-9a-f]+\b|\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b/i' => '<hex>',
            '/\d+(?:\.\d+)?/' => '0',
            '/\s+/' => ' ',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $message = preg_replace($pattern, $replacement, $message) ?? $message;
        }

        return substr(trim($message), 0, self::MESSAGE_MAX);
    }

    /** @return array{function: ?string, file: string}|null */
    private static function parseLine(string $line): ?array
    {
        $line = trim($line);

        if (preg_match('/\Aat\s+(.+)\z/', $line, $m) === 1) {
            $body = $m[1];

            if (str_ends_with($body, ')') && ($open = strpos($body, ' (')) !== false) {
                return self::frame(substr($body, 0, $open), substr($body, $open + 2, -1));
            }

            return self::frame(null, $body);
        }

        if (preg_match('/\A([^@\s:]*(?:\s[^@\s:]+)*)@(\S*[\/:].*)\z/', $line, $m) === 1) {
            return self::frame($m[1], $m[2]);
        }

        return null;
    }

    /** @return array{function: ?string, file: string}|null */
    private static function frame(?string $function, string $location): ?array
    {
        $file = self::locationFile($location);

        if ($file === null) {
            return null;
        }

        $function = $function !== null ? trim($function) : null;

        return ['function' => $function === '' ? null : $function, 'file' => $file];
    }

    private static function locationFile(string $location): ?string
    {
        $location = trim($location);

        if (preg_match('/\(([^()]*)\)/', $location, $m) === 1) {
            $location = $m[1];
        }

        if (($pos = strpos($location, ' line ')) !== false) {
            $location = substr($location, 0, $pos);
        }

        $location = preg_replace('/(?::\d+){1,2}\z/', '', trim($location)) ?? '';

        return $location === '' ? null : $location;
    }

    /**
     * @param  list<array{function: ?string, file: string}>  $frames
     * @return array{function: ?string, file: string}|null
     */
    private static function topUrlFrame(array $frames): ?array
    {
        foreach ($frames as $frame) {
            if (self::looksLikeFile($frame['file'])) {
                return $frame;
            }
        }

        return null;
    }

    private static function looksLikeFile(string $file): bool
    {
        if (in_array(strtolower($file), ['<anonymous>', 'native', '[native code]', 'eval', 'unknown', 'anonymous'], true)) {
            return false;
        }

        return strpbrk($file, '/.') !== false;
    }

    /** @param array{function: ?string, file: string}|null $top */
    private static function isNoise(string $message, string $type, ?string $source, ?array $top): bool
    {
        $origin = $top !== null ? $top['file'] : self::locationFile((string) $source);

        if ($origin !== null && self::isExtension($origin)) {
            return true;
        }

        if (preg_match(self::NOISE[1], $message) === 1) {
            return true;
        }

        if ($top !== null) {
            return false;
        }

        if (preg_match(self::NOISE[0], $message) === 1 || preg_match(self::NOISE[2], $message) === 1) {
            return true;
        }

        return in_array(strtolower(trim($type)), ['', 'unhandledrejection'], true)
            && in_array(strtolower(trim($message)), self::EMPTY_REJECTIONS, true);
    }

    private static function isExtension(string $file): bool
    {
        foreach (self::EXTENSION_SCHEMES as $scheme) {
            if (stripos(ltrim($file), $scheme) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $phrases */
    private static function matchesWholeMessage(array $phrases, string $message): bool
    {
        foreach ($phrases as $phrase) {
            if (preg_match(self::WHOLE_MESSAGE_PREFIX.$phrase.self::WHOLE_MESSAGE_SUFFIX, $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $firstPartyHosts
     * @return list<string>|null
     */
    private static function hostList(?string $pageHost, array $firstPartyHosts): ?array
    {
        $pageHost = strtolower(trim((string) $pageHost));

        if ($pageHost === '') {
            return null;
        }

        $hosts = [$pageHost];

        foreach ($firstPartyHosts as $host) {
            if (is_string($host) && ($host = strtolower(trim($host))) !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    private static function hostOf(string $file): ?string
    {
        if (stripos($file, 'blob:') === 0) {
            $file = substr($file, 5);
        }

        if (preg_match('/\Ahttps?:\/\//i', $file) !== 1) {
            return null;
        }

        $host = parse_url($file, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    /** @param list<string> $hosts */
    private static function hostAllowed(string $host, array $hosts): bool
    {
        foreach ($hosts as $allowed) {
            if ($allowed === $host) {
                return true;
            }

            if (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1))) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string>|null $hosts */
    private static function inApp(string $file, ?array $hosts): bool
    {
        if (! self::looksLikeFile($file)) {
            return false;
        }

        if (self::isExtension($file)) {
            return false;
        }

        $host = self::hostOf($file);

        return $host === null || $hosts === null || self::hostAllowed($host, $hosts);
    }

    private static function functionName(?string $function): string
    {
        if ($function === null) {
            return '';
        }

        if (preg_match('/\[as ([^\]]+)\]\z/', $function, $alias) === 1) {
            $function = $alias[1];
        }

        $function = preg_replace(['/\A(?:async|new)\s+/', '/[\/<*]+\z/'], '', trim($function)) ?? $function;

        if (in_array(strtolower($function), self::UNNAMED_FUNCTIONS, true)) {
            return '';
        }

        $segments = preg_split('/[.\/]/', $function) ?: [$function];
        $last = (string) end($segments);

        return strlen($last) <= 2 || in_array(strtolower($last), self::UNNAMED_FUNCTIONS, true) ? '' : $last;
    }

    private static function filePath(string $file): string
    {
        $file = preg_replace('/\A(?:blob:)?[a-z][a-z0-9+.\-]*:\/\/[^\/?#]*/i', '', $file) ?? $file;
        $file = preg_replace('/[?#].*\z/s', '', $file) ?? $file;
        $segments = explode('/', substr($file, 0, 500));
        $last = count($segments) - 1;

        foreach ($segments as $i => $segment) {
            $segments[$i] = $i === $last ? self::fileName($segment) : self::directory($segment);
        }

        return implode('/', $segments);
    }

    private static function directory(string $segment): string
    {
        if (strlen($segment) >= 8 && strlen($segment) <= 64
            && preg_match('/\A[A-Za-z0-9_\-]+\z/', $segment) === 1
            && preg_match('/\d/', $segment) === 1 && preg_match('/[A-Za-z]/', $segment) === 1) {
            return '[hash]';
        }

        return $segment;
    }

    private static function fileName(string $name): string
    {
        $name = preg_replace_callback(
            '/-([A-Za-z0-9_\-]{8})(?=\.[A-Za-z0-9]+\z)/',
            static fn (array $m) => preg_match('/[_\-]/', $m[1]) === 1 ? '-[hash]' : $m[0],
            $name
        ) ?? $name;

        $parts = preg_split('/([.\-_])/', $name, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$name];
        $first = true;

        foreach ($parts as $i => $part) {
            if ($part === '' || preg_match('/\A[.\-_]\z/', $part) === 1) {
                continue;
            }

            if (self::isHash($part, $first)) {
                $parts[$i] = '[hash]';
            }

            $first = false;
        }

        return implode('', $parts);
    }

    private static function isHash(string $token, bool $first): bool
    {
        if (strlen($token) < 8 || strlen($token) > 64 || ! ctype_alnum($token)) {
            return false;
        }

        $hex = ctype_xdigit($token);
        $digit = preg_match('/\d/', $token) === 1;

        if ($first) {
            return $hex && $digit;
        }

        return $hex || $digit || strlen($token) === 8 && preg_match('/\A.+[A-Z]/', $token) === 1 && preg_match('/[a-z]/', $token) === 1;
    }

    /** @param list<string> $parts */
    private static function hash(array $parts): string
    {
        return substr(hash('sha256', implode("\n", $parts)), 0, 16);
    }
}
