<?php

namespace DevtimeLtd\LaravelObservabilityLog\Export;

use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;

final class ResourceAttributes
{
    /** @var list<string> */
    public const LINE_FIELDS = [
        'service.name',
        'service.version',
        'deployment.environment.name',
    ];

    public const UNKNOWN_SERVICE = 'unknown_service:php';

    private const INSTANCE_NAMESPACE = '4d63009a-8d0f-11ee-aad7-4c796ed8e320';

    /** @var array<string, string> */
    private readonly array $base;

    /**
     * @param  array<array-key, mixed>  $configured  further attributes, by name
     */
    public function __construct(array $configured = [])
    {
        $service = config('observability-log.service');
        $service = is_array($service) ? $service : [];
        $host = gethostname();

        $this->base = self::present([
            'service.name' => $service['name'] ?? null,
            'service.version' => $service['version'] ?? null,
            'deployment.environment.name' => $service['environment'] ?? null,
            'service.instance.id' => $service['instance_id'] ?? null,
        ]) + self::present(
            array_filter($configured, static fn (int|string $name) => is_string($name) && $name !== '', ARRAY_FILTER_USE_KEY)
        ) + self::present([
            'service.name' => self::UNKNOWN_SERVICE,
            'service.instance.id' => $host === false || $host === '' ? null : self::instanceId($host),
        ]);
    }

    /**
     * The resource for one line, after the deny rules.
     *
     * @param  array<array-key, mixed>  $fields  the line's own fields, already through the field list
     * @return array<string, string>
     */
    public function for(string $message, array $fields = [], ?string $kind = null): array
    {
        $own = self::present(array_intersect_key($fields, array_flip(self::LINE_FIELDS)));

        return FieldList::filterResource($message, $own + $this->base, $kind);
    }

    public static function instanceId(string $host): string
    {
        $hash = substr(sha1(hex2bin(str_replace('-', '', self::INSTANCE_NAMESPACE)).$host, true), 0, 16);
        $hash[6] = chr(ord($hash[6]) & 0x0F | 0x50);
        $hash[8] = chr(ord($hash[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($hash), 4));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, string>
     */
    private static function present(array $values): array
    {
        $strings = array_map(
            static fn (mixed $value) => is_bool($value) ? var_export($value, true) : (string) $value,
            array_filter($values, is_scalar(...)),
        );

        return array_filter($strings, static fn (string $value) => $value !== '');
    }
}
