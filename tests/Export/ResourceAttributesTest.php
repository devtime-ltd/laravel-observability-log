<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Export\ResourceAttributes;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;

beforeEach(function () {
    DenyRules::flush();
    config([
        'observability-log.service' => ['name' => null, 'version' => null, 'environment' => null, 'instance_id' => null],
    ]);
});

describe('sources', function () {
    it('falls back to an unknown service and an id made from the host name', function () {
        expect((new ResourceAttributes)->for('http.request'))->toBe([
            'service.name' => 'unknown_service:php',
            'service.instance.id' => ResourceAttributes::instanceId(gethostname()),
        ]);
    });

    it('takes the service fields from the line, the service settings, then the map', function (string $attribute, string $option) {
        config(['observability-log.service.'.$option => 'package']);
        $value = static fn (array $fields = []) => (new ResourceAttributes([$attribute => 'map']))->for('m', $fields)[$attribute];

        expect($value([$attribute => 'line']))->toBe('line')
            ->and($value([$attribute => '']))->toBe('package');

        config(['observability-log.service.'.$option => '']);
        expect($value())->toBe('map');
    })->with([
        ['service.name', 'name'],
        ['service.version', 'version'],
        ['deployment.environment.name', 'environment'],
    ]);

    it('leaves out a version and an environment that nothing sets', function () {
        expect((new ResourceAttributes)->for('m'))->not->toHaveKeys(['service.version', 'deployment.environment.name']);
    });

    it('writes a scalar as a string, and leaves out nulls and arrays', function (mixed $value, ?string $expected) {
        config(['observability-log.service.environment' => $value]);

        $resource = (new ResourceAttributes)->for('m', ['service.version' => $value]);

        expect($resource['service.version'] ?? null)->toBe($expected)
            ->and($resource['deployment.environment.name'] ?? null)->toBe($expected);
    })->with([
        [42, '42'], [0, '0'], [1.5, '1.5'], [true, 'true'], [false, 'false'], ['3f2a', '3f2a'], ['', null], [null, null], [['a'], null],
    ]);

    it('takes nothing else from the line', function () {
        $resource = (new ResourceAttributes(['service.namespace' => 'shop']))
            ->for('m', ['service.namespace' => 'line', 'service.instance.id' => 'line', 'tenant' => 'acme']);

        expect($resource['service.namespace'])->toBe('shop')
            ->and($resource['service.instance.id'])->toBe(ResourceAttributes::instanceId(gethostname()))
            ->and($resource)->not->toHaveKey('tenant');
    });

    it('keeps the map beside its own attributes, with the field list enforced and under throw as well', function (array $settings) {
        config($settings);

        expect((new ResourceAttributes(['cloud.region' => 'eu-central-1']))->for('m'))->toBe([
            'cloud.region' => 'eu-central-1',
            'service.name' => 'unknown_service:php',
            'service.instance.id' => ResourceAttributes::instanceId(gethostname()),
        ]);
    })->with([
        'defaults' => [[]],
        'enforced' => [['observability-log.fields.enforce' => true, 'observability-log.fields.unlisted' => 'throw']],
    ]);

    it('casts a scalar in the map to a string', function (mixed $value, string $expected) {
        expect((new ResourceAttributes(['host.cpu' => $value]))->for('m')['host.cpu'])->toBe($expected);
    })->with([[42, '42'], [0, '0'], [1.5, '1.5'], [true, 'true'], [false, 'false']]);

    it('drops arrays, nulls and empty strings from the map', function (mixed $value) {
        expect((new ResourceAttributes(['cloud.region' => $value]))->for('m'))->not->toHaveKey('cloud.region');
    })->with([[['a']], [null], ['']]);

    it('drops an entry whose name is not text, or is empty', function () {
        $resource = (new ResourceAttributes(['cloud.region', 7 => 'seven', '' => 'nameless']))->for('m');

        expect(array_keys($resource))->toBe(['service.name', 'service.instance.id']);
    });
});

describe('instance id', function () {
    it('is the version 5 UUID of the host name', function () {
        expect(ResourceAttributes::instanceId('web-1.example.com'))->toBe('2f5ecf01-b682-5b4c-9e14-06a6220d559c');
    });

    it('can be set by the service settings, then by the map', function () {
        $resources = static fn () => new ResourceAttributes(['service.instance.id' => 'map']);

        config(['observability-log.service.instance_id' => 'package']);
        expect($resources()->for('m')['service.instance.id'])->toBe('package');

        config(['observability-log.service.instance_id' => '']);
        expect($resources()->for('m')['service.instance.id'])->toBe('map');
    });
});

it('reads its variables through the config file', function () {
    $variables = [
        'OBSERVABILITY_LOG_SERVICE_INSTANCE_ID' => 'web-1',
        'OBSERVABILITY_LOG_SERVICE_NAME' => 'shop-api',
        'OBSERVABILITY_LOG_SERVICE_VERSION' => '3f2a91c',
    ];
    $_SERVER = $variables + $_SERVER;
    $config = require __DIR__.'/../../config/observability-log.php';
    $_SERVER = array_diff_key($_SERVER, $variables);
    config(['observability-log' => $config]);

    expect((new ResourceAttributes)->for('m'))->toEqual([
        'service.name' => 'shop-api',
        'service.version' => '3f2a91c',
        'service.instance.id' => 'web-1',
    ]);
});

describe('filterResource', function () {
    $resource = ['service.name' => 'shop', 'service.version' => '3f2a91c'];

    it('keeps what nothing denies', function () use ($resource) {
        expect(FieldList::filterResource('m', $resource))->toBe($resource);
    });

    it('drops a denied name, under throw as well', function (string $mode) use ($resource) {
        config([
            'observability-log.fields.unlisted' => $mode,
            'observability-log.fields.never.fields' => ['service.version', 'cloud.region'],
        ]);

        expect(FieldList::filterResource('m', $resource + ['cloud.region' => 'eu-central-1']))->toBe(['service.name' => 'shop']);
    })->with(['drop', 'throw']);

    it('drops a denied value', function () use ($resource) {
        config(['observability-log.fields.never.values' => ['/\A3f2a/']]);

        expect(FieldList::filterResource('m', $resource))->toBe(['service.name' => 'shop']);
    });

    it('drops a value that fails its shape, under throw as well', function (string $mode) use ($resource) {
        config([
            'observability-log.fields.unlisted' => $mode,
            'observability-log.fields.shapes' => ['service.version' => '/\A\d+\z/', 'service.name' => '/\A[a-z]+\z/'],
        ]);

        expect(FieldList::filterResource('m', $resource))->toBe(['service.name' => 'shop']);
    })->with(['drop', 'throw']);

    it('applies a per-line deny to that line only, by name or by kind', function () use ($resource) {
        config(['observability-log.fields.never.lines' => ['http.request' => ['service.version']]]);

        expect(FieldList::filterResource('http.request', $resource))->toBe(['service.name' => 'shop'])
            ->and(FieldList::filterResource('GET /orders', $resource, 'http.request'))->toBe(['service.name' => 'shop'])
            ->and(FieldList::filterResource('job.attempt', $resource))->toHaveKey('service.version');
    });

    it('does not put a denied version back from the settings', function () {
        config([
            'observability-log.service.version' => '3f2a91c',
            'observability-log.fields.never.fields' => ['service.version'],
        ]);
        $fields = FieldList::filter('http.request', ['service.version' => '3f2a91c', 'status' => 200]);

        expect($fields)->toBe(['status' => 200])
            ->and((new ResourceAttributes(['service.version' => '3f2a91c']))->for('http.request', $fields))->not->toHaveKey('service.version');
    });
});
