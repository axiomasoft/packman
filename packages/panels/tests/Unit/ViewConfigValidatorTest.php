<?php

declare(strict_types=1);

use Packman\Panels\SavedViews\Data\ViewField;
use Packman\Panels\SavedViews\Data\ViewSchema;
use Packman\Panels\SavedViews\Internal\ViewConfigValidator;

it('rejects an unsafe saved-view filter before a consumer can map it to SQL', function (): void {
    $validator = new ViewConfigValidator;
    $schema = new ViewSchema('neutral/1', 'lab.sample', [
        new ViewField('name', 'string', ['eq', 'ne', 'in', 'is_null'], true, true, true, true, 'name'),
    ]);

    expect(fn (): array => $validator->validate([
        'version' => 'saved-view/1',
        'filters' => ['field' => 'name', 'op' => 'raw_sql', 'value' => 'select 1'],
        'sorts' => [],
        'columns' => ['name'],
        'groupBy' => null,
        'presentation' => [],
    ], $schema))->toThrow(InvalidArgumentException::class);
});

it('rejects malformed field keys with the configuration error before indexing the schema', function (array $config): void {
    $schema = new ViewSchema('neutral/1', 'lab.sample', [
        new ViewField('name', 'string', ['eq'], true, true, true, true, 'name'),
    ]);

    expect(fn (): array => (new ViewConfigValidator)->validate(['version' => 'saved-view/1', ...$config], $schema))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'projection' => [['columns' => [['name']]]],
    'sort' => [['sorts' => [['field' => ['name'], 'direction' => 'asc']]]],
    'filter' => [['filters' => ['field' => ['name'], 'op' => 'eq', 'value' => 'Ada']]],
    'numeric filter property' => [['filters' => ['field' => 'name', 'op' => 'eq', 'value' => 'Ada', 10 => 'extra']]],
    'numeric child property' => [['filters' => ['op' => 'and', 'args' => [['field' => 'name', 'op' => 'eq', 'value' => 'Ada', 10 => 'extra']]]]],
]);

it('validates sorts strictly, rejects extra keys, and validates presentation, filter args lists, and is_null values', function (): void {
    $schema = new ViewSchema('neutral/1', 'lab.sample', [
        new ViewField('name', 'string', ['eq', 'is_null'], true, true, true, true, 'name'),
    ]);
    $sort = ['field' => 'name', 'direction' => 'asc'];
    $validated = (new ViewConfigValidator)->validate([
        'version' => 'saved-view/1',
        'sorts' => [$sort],
        'presentation' => ['density' => 'compact', 'widths' => ['name' => 240]],
        'filters' => ['field' => 'name', 'op' => 'is_null', 'value' => null],
    ], $schema);

    expect($validated['sorts'])->toBe([$sort]);

    // Extra keys in sorts[] must be rejected.
    expect(fn (): array => (new ViewConfigValidator)->validate([
        'version' => 'saved-view/1',
        'sorts' => [['field' => 'name', 'direction' => 'asc', 'label' => 'Display name']],
    ], $schema))->toThrow(InvalidArgumentException::class, 'sort');

    // Non-list args in filter groups must be rejected.
    expect(fn (): array => (new ViewConfigValidator)->validate([
        'version' => 'saved-view/1',
        'filters' => ['op' => 'and', 'args' => ['a' => ['field' => 'name', 'op' => 'eq', 'value' => 'Ada']]],
    ], $schema))->toThrow(InvalidArgumentException::class, 'filter group');

    // Non-null value on is_null filter must be rejected.
    expect(fn (): array => (new ViewConfigValidator)->validate([
        'version' => 'saved-view/1',
        'filters' => ['field' => 'name', 'op' => 'is_null', 'value' => 'unexpected'],
    ], $schema))->toThrow(InvalidArgumentException::class, 'filter');

    // Malformed presentation payloads (non-array, list root, too deep, non-finite float, too many keys) must be rejected.
    foreach ([
        'string presentation' => 'compact',
        'list presentation' => ['a', 'b'],
        'too deep presentation' => ['a' => ['b' => ['c' => ['d' => 1]]]],
        'non-finite float' => ['scale' => INF],
        'too many keys' => array_fill_keys(array_map(static fn (int $i): string => 'k'.$i, range(1, 51)), true),
    ] as $badPresentation) {
        expect(fn (): array => (new ViewConfigValidator)->validate([
            'version' => 'saved-view/1',
            'presentation' => $badPresentation,
        ], $schema))->toThrow(InvalidArgumentException::class, 'presentation');
    }

    $hidden = new ViewSchema('neutral/1', 'lab.sample', [
        new ViewField('secret', 'string', ['eq'], false, true, true, true, 'secret'),
    ]);

    expect(fn (): array => (new ViewConfigValidator)->validate([
        'version' => 'saved-view/1',
        'groupBy' => 'secret',
    ], $hidden))->toThrow(InvalidArgumentException::class, 'group');
});
