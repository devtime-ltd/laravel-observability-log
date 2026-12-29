<?php

use DevtimeLtd\LaravelObservabilityLog\Deny\DenyRules;
use DevtimeLtd\LaravelObservabilityLog\Support\FieldList;
use DevtimeLtd\LaravelObservabilityLog\Support\ForbiddenField;
use DevtimeLtd\LaravelObservabilityLog\Support\Pipeline;
use DevtimeLtd\LaravelObservabilityLog\Support\UnlistedField;

const CLUB_SHAPE = '/\Aclub_[0-9a-z]{4}\z/';

beforeEach(fn () => DenyRules::flush());

dataset('rules', [
    'enforce' => [['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['m' => ['data', 'self', 'twin', 'kept']]]],
    'shapes only' => [['observability-log.fields.shapes' => ['club_id' => CLUB_SHAPE]]],
    'never only' => [['observability-log.fields.never.fields' => ['email']]],
]);

describe('depth', function () {
    it('stops at an array that contains itself', function (array $rules) {
        config($rules);
        $data = ['kept' => 'yes'];
        $data['self'] = &$data;
        $data['twin'] = &$data;
        $start = hrtime(true);

        $fields = FieldList::filter('m', $data);

        expect((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0)
            ->and($fields['kept'])->toBe('yes')
            ->and($fields['self']['self'])->toBe('[nested too deeply]')
            ->and($fields['self']['twin'])->toBe('[nested too deeply]')
            ->and($data['self']['self']['kept'])->toBe('yes');
    })->with('rules');

    it('writes nothing from below the depth cap', function (array $rules) {
        config($rules);
        $data = ['value' => 'BELOW'];

        for ($i = 0; $i < 100; $i++) {
            $data = ['n' => $data, 'level' => 99 - $i];
        }

        $start = hrtime(true);
        $written = json_encode(FieldList::filter('m', ['data' => $data]));

        expect((hrtime(true) - $start) / 1e6)->toBeLessThan(500.0)
            ->and($written)->toContain('"level":10')->toContain('"[nested too deeply]"')
            ->not->toContain('BELOW')->not->toContain('"level":20');
    })->with('rules');

    it('leaves the variables behind a reference as they were', function (array $rules) {
        config($rules);
        $when = now();
        $data = ['when' => &$when];

        FieldList::filter('m', ['data' => $data]);

        expect($when)->toBeInstanceOf(DateTimeInterface::class);
    })->with('rules');
});

describe('flat and nested forms of one field', function () {
    it('holds both to the shape', function (bool $enforce) {
        config([
            'observability-log.fields.enforce' => $enforce,
            'observability-log.fields.lines' => ['m' => ['club.id', 'a.b.c']],
            'observability-log.fields.shapes' => ['club.id' => CLUB_SHAPE, 'a.b.c' => CLUB_SHAPE],
        ]);

        expect(json_encode(FieldList::filter('m', ['club.id' => 'club_ab12', 'club' => ['id' => 'personal@example.com']])))->toContain('club_ab12')->not->toContain('personal')
            ->and(json_encode(FieldList::filter('m', ['club' => ['id' => 'club_ab12'], 'club.id' => 'personal@example.com'])))->toContain('club_ab12')->not->toContain('personal')
            ->and(json_encode(FieldList::filter('m', ['a.b' => ['c' => 'bad'], 'a' => ['b.c' => 'bad', 'b' => [['c' => 'bad'], ['c' => 'club_ab12']]]])))->toContain('club_ab12')->not->toContain('bad');

        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => FieldList::filter('m', ['club.id' => 'club_ab12', 'club' => ['id' => 'personal@example.com']]))->toThrow(UnlistedField::class, 'club.id');
    })->with(['enforce off' => false, 'enforce on' => true]);

    it('denies both, by name, by path and by parent', function (array $never) {
        config($never);

        expect(FieldList::filter('m', [
            'baby.name' => 'x', 'baby' => ['name' => 'x'], 'a.b' => ['c' => 'x', 'd' => 1], 'a' => ['b.c' => 'x', 'b' => ['c' => 'x', 'd' => 1]], 'deep' => ['baby.name.first' => 'x'], 'babysitter.name' => 1,
        ]))->toBe(['a.b' => ['d' => 1], 'a' => ['b' => ['d' => 1]], 'deep' => [], 'babysitter.name' => 1]);

        config(['observability-log.fields.unlisted' => 'throw']);

        expect(fn () => FieldList::filter('m', ['baby.name' => 'x']))->toThrow(ForbiddenField::class, 'baby.name');
    })->with([
        'never.fields' => [['observability-log.fields.never.fields' => ['Baby', 'a.b.c']]],
        'never.lines' => [['observability-log.fields.never.lines' => ['m' => ['Baby', 'a.b.c']]]],
    ]);

    it('keeps the otel neighbours of a denied legacy name', function (string $denied, array $kept) {
        config(['observability-log.naming' => 'otel', 'observability-log.fields.never.fields' => [$denied]]);

        expect(array_keys(Pipeline::process('error.exception', 'error.exception', ['url' => 'u', 'scheme' => 's', 'path' => '/p', 'code' => 1, 'file' => 'f', 'line' => 2])))->toBe($kept);
    })->with([
        ['url', ['url.scheme', 'url.path', 'laravel.exception.code', 'code.file.path', 'code.line.number']],
        ['code', ['url.full', 'url.scheme', 'url.path', 'code.file.path', 'code.line.number']],
    ]);

    it('holds both to the allow list', function (array $rules) {
        config(['observability-log.fields.enforce' => true, ...$rules]);

        $written = ['c' => 1, 'd' => 'stray'];

        expect(FieldList::filter('m', ['a.b' => $written]))->toBe(['a.b' => ['c' => 1]])
            ->and(FieldList::filter('m', ['a' => ['b' => $written]]))->toBe(['a' => ['b' => ['c' => 1]]])
            ->and(FieldList::filter('m', ['a' => ['b.c' => 1, 'b.d' => 'stray']]))->toBe(['a' => ['b.c' => 1]])
            ->and(FieldList::filter('m', ['a.b.c' => 1, 'a.b.d' => 'stray']))->toBe(['a.b.c' => 1]);
    })->with([
        'lines' => [['observability-log.fields.lines' => ['m' => ['a.b', 'a.b.c']]]],
        'add' => [['observability-log.fields.lines' => ['m' => ['a.b']], 'observability-log.fields.add' => ['m' => ['a.b.c']]]],
        'always' => [['observability-log.fields.always' => ['a.b', 'a.b.c']]],
    ]);

    it('reads an integer key as an index, in a list or not', function (bool $enforce, array $rows) {
        config([
            'observability-log.fields.enforce' => $enforce,
            'observability-log.fields.lines' => ['m' => ['clubs.id', 'clubs.name']],
            'observability-log.fields.add' => ['m' => ['clubs.size']],
            'observability-log.fields.always' => ['clubs.kept'],
            'observability-log.fields.shapes' => ['clubs.id' => CLUB_SHAPE],
            'observability-log.fields.never.fields' => ['clubs.name'],
            'observability-log.fields.never.lines' => ['m' => ['clubs.owner.name']],
        ]);

        $row = ['id' => 'march-2027', 'name' => 'x', 'size' => 3, 'kept' => 1, 'owner' => [5 => ['name' => 'x']]];
        $good = ['id' => 'club_ab12', ...$row, 'stray' => 1];
        $good['id'] = 'club_ab12';
        [$first, $second] = $rows;

        $written = FieldList::filter('m', ['clubs' => [$first => $row, $second => $good]]);

        expect($written)->toBe(['clubs' => [
            $first => $enforce ? ['size' => 3, 'kept' => 1] : ['size' => 3, 'kept' => 1, 'owner' => [5 => []]],
            $second => $enforce ? ['id' => 'club_ab12', 'size' => 3, 'kept' => 1] : ['id' => 'club_ab12', 'size' => 3, 'kept' => 1, 'owner' => [5 => []], 'stray' => 1],
        ]]);
    })->with(['enforce off' => false, 'enforce on' => true])->with([
        'a list' => [[0, 1]],
        'gaps' => [[3, 7]],
        'numeric strings' => [['3', '7']],
    ]);

    it('reads integer keys beside string keys, and at several levels', function (bool $enforce) {
        config([
            'observability-log.fields.enforce' => $enforce,
            'observability-log.fields.lines' => ['m' => ['a.b.c', 'a.b.d', 'a.x']],
            'observability-log.fields.shapes' => ['a.b.c' => CLUB_SHAPE],
            'observability-log.fields.never.fields' => ['a.b.d'],
        ]);

        expect(FieldList::filter('m', ['a' => ['x' => 1, 4 => ['b' => [9 => [2 => ['c' => 'bad', 'd' => 'x']], 11 => ['c' => 'club_ab12']]]]]))
            ->toBe(['a' => ['x' => 1, 4 => ['b' => $enforce ? [11 => ['c' => 'club_ab12']] : [9 => [2 => []], 11 => ['c' => 'club_ab12']]]]]);
    })->with(['enforce off' => false, 'enforce on' => true]);

    it('throws for a field reached through an integer key', function (array $rules, string $exception, string $path) {
        config(['observability-log.fields.unlisted' => 'throw', ...$rules]);

        expect(fn () => FieldList::filter('m', ['clubs' => [3 => ['id' => 'bad']]]))->toThrow($exception, $path);
    })->with([
        'shape' => [['observability-log.fields.shapes' => ['clubs.id' => CLUB_SHAPE]], UnlistedField::class, 'clubs.id'],
        'deny name' => [['observability-log.fields.never.fields' => ['clubs.id']], ForbiddenField::class, 'clubs.id'],
        'per-line deny' => [['observability-log.fields.never.lines' => ['m' => ['clubs.id']]], ForbiddenField::class, 'clubs.id'],
        'allow list' => [['observability-log.fields.enforce' => true, 'observability-log.fields.lines' => ['m' => ['clubs.name']]], UnlistedField::class, 'clubs.id'],
    ]);

    it('drops an integer key at the top of a line under enforce', function () {
        config(['observability-log.fields.enforce' => true]);

        expect(FieldList::filter('m', [3 => ['trace_id' => 'free text'], 4 => 'x', 'trace_id' => 't']))->toBe(['trace_id' => 't']);
    });

    it('blanks through integer keys', function () {
        config(['observability-log.fields.never.query_parameters' => ['token']]);

        expect(json_encode(FieldList::filter('m', ['url' => [3 => ['full' => '?token=x9'], 4 => '?token=x9'], 'referer' => [6 => '?token=x9']])))->not->toContain('x9');
    });

    it('blanks the query parameters of both, at any depth', function () {
        config(['observability-log.fields.never.query_parameters' => ['token']]);

        expect(json_encode(FieldList::filter('m', ['url.full' => '?token=x9', 'url' => ['full' => '?token=x9'], 'deep' => ['url.full' => '?token=x9', 'url' => ['query' => 'token=x9']]])))
            ->not->toContain('x9');
    });
});
