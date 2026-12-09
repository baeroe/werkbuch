<?php

use App\Domain\Filter\InvalidInput;
use App\Domain\Views\Display;
use App\Domain\Views\DisplaySchema;
use App\Domain\Views\GroupBy;
use App\Domain\Views\SortSpec;
use Tests\Support\FixedPropertyCatalog;

/** The display of the board "Sprint-Board" with the fields given. */
$board = fn (array $fields = ['key', 'title', 'assignee', 'property:customer']): array => [
    'group_by' => 'state',
    'sort' => ['field' => 'priority', 'direction' => 'asc'],
    'fields' => $fields,
    'show_sub_items' => false,
];

$refusal = function (mixed $raw): array {
    try {
        DisplaySchema::parse($raw, new FixedPropertyCatalog);
    } catch (InvalidInput $refused) {
        return $refused->errors;
    }

    return [];
};

it('parses the display of a view', function () use ($board) {
    $display = DisplaySchema::parse($board(), new FixedPropertyCatalog);

    expect($display->groupBy)->toBe(GroupBy::State)
        ->and($display->sort)->toEqual(new SortSpec('priority', false))
        ->and($display->fields)->toBe(['key', 'title', 'assignee', 'property:customer'])
        ->and($display->showSubItems)->toBeFalse()
        ->and($display->toArray())->toBe($board());
});

it('takes every field a row can show and every property, once each in the order sent', function () use ($board) {
    $fields = [...DisplaySchema::FIELDS, 'property:notes', 'property:approved', 'key', 'property:notes'];

    expect(DisplaySchema::parse($board($fields), new FixedPropertyCatalog)->fields)
        ->toBe([...DisplaySchema::FIELDS, 'property:notes', 'property:approved'])
        ->and(DisplaySchema::parse($board([]), new FixedPropertyCatalog)->fields)->toBe([]);
});

it('takes thirty fields', function () use ($board) {
    $fields = array_map(fn (int $n) => DisplaySchema::FIELDS[$n % 11], range(0, 29));

    expect(DisplaySchema::parse($board($fields), new FixedPropertyCatalog)->fields)->toBe(DisplaySchema::FIELDS);
});

it('passes over a layout of an older client, of any value (WEBU-68)', function () use ($board) {
    foreach (['board', 'gantt', 7] as $layout) {
        expect(DisplaySchema::parse([...$board(), 'layout' => $layout], new FixedPropertyCatalog)->toArray())->toBe($board());
    }
});

it('takes hide_empty, reads a display without it as false and writes it only when set (WEBU-79)', function () use ($board) {
    $catalog = new FixedPropertyCatalog;

    expect(DisplaySchema::parse($board(), $catalog)->hideEmpty)->toBeFalse()
        ->and(DisplaySchema::parse([...$board(), 'hide_empty' => false], $catalog)->toArray())->toBe($board())
        ->and(DisplaySchema::parse([...$board(), 'hide_empty' => true], $catalog)->hideEmpty)->toBeTrue()
        ->and(DisplaySchema::parse([...$board(), 'hide_empty' => true], $catalog)->toArray())->toBe([...$board(), 'hide_empty' => true])
        ->and(DisplaySchema::read($board(), $catalog)->hideEmpty)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'hide_empty' => 'yes'], $catalog)->hideEmpty)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'hide_empty' => true], $catalog)->hideEmpty)->toBeTrue();
});

it('takes hide_blocked, reads a display without it as false and writes it only when set (WEBU-196)', function () use ($board) {
    $catalog = new FixedPropertyCatalog;

    expect(DisplaySchema::parse($board(), $catalog)->hideBlocked)->toBeFalse()
        ->and(DisplaySchema::parse([...$board(), 'hide_blocked' => false], $catalog)->toArray())->toBe($board())
        ->and(DisplaySchema::parse([...$board(), 'hide_blocked' => true], $catalog)->toArray())->toBe([...$board(), 'hide_blocked' => true])
        ->and(DisplaySchema::read($board(), $catalog)->hideBlocked)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'hide_blocked' => 1], $catalog)->hideBlocked)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'hide_blocked' => true], $catalog)->hideBlocked)->toBeTrue();
});

it('takes show_deferred, reads a display without it as false and writes it only when set (WEBU-141)', function () use ($board) {
    $catalog = new FixedPropertyCatalog;

    expect(DisplaySchema::parse($board(), $catalog)->showDeferred)->toBeFalse()
        ->and(DisplaySchema::parse([...$board(), 'show_deferred' => false], $catalog)->toArray())->toBe($board())
        ->and(DisplaySchema::parse([...$board(), 'show_deferred' => true], $catalog)->toArray())->toBe([...$board(), 'show_deferred' => true])
        ->and(DisplaySchema::read($board(), $catalog)->showDeferred)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'show_deferred' => 1], $catalog)->showDeferred)->toBeFalse()
        ->and(DisplaySchema::read([...$board(), 'show_deferred' => true], $catalog)->showDeferred)->toBeTrue();
});

it('takes hidden_groups, drops doubles, reads a display without it as none and writes it only with keys (WEBU-140)', function () use ($board) {
    $catalog = new FixedPropertyCatalog;
    $key = str_repeat('k', DisplaySchema::MAX_GROUP_KEY);

    expect(DisplaySchema::parse($board(), $catalog)->hiddenGroups)->toBe([])
        ->and(DisplaySchema::parse([...$board(), 'hidden_groups' => []], $catalog)->toArray())->toBe($board())
        ->and(DisplaySchema::parse([...$board(), 'hidden_groups' => ['backlog', $key, 'backlog', 'gone']], $catalog)->toArray())
        ->toBe([...$board(), 'hidden_groups' => ['backlog', $key, 'gone']])
        ->and(DisplaySchema::parse([...$board(), 'hidden_groups' => array_fill(0, DisplaySchema::MAX_HIDDEN_GROUPS, 'none')], $catalog)->hiddenGroups)->toBe(['none'])
        ->and(DisplaySchema::read($board(), $catalog)->hiddenGroups)->toBe([])
        ->and(DisplaySchema::read([...$board(), 'hidden_groups' => 'backlog'], $catalog)->hiddenGroups)->toBe([])
        ->and(DisplaySchema::read([...$board(), 'hidden_groups' => ['backlog', 7, '', $key.'k', 'backlog', 'none']], $catalog)->hiddenGroups)->toBe(['backlog', 'none'])
        ->and(DisplaySchema::read([...$board(), 'hidden_groups' => array_map(fn (int $n) => "k{$n}", range(1, 101))], $catalog)->hiddenGroups)
        ->toHaveCount(DisplaySchema::MAX_HIDDEN_GROUPS);
});

it('refuses an unknown grouping or field and too many fields', function (array $change, array $errors) use ($board, $refusal) {
    expect($refusal([...$board(), ...$change]))->toBe($errors);
})->with([
    'an unknown grouping' => [['group_by' => 'milestone'], ['group_by' => 'invalid']],
    'a grouping that is no text' => [['group_by' => null], ['group_by' => 'invalid']],
    'an unknown sort' => [['sort' => ['field' => 'title', 'direction' => 'asc']], ['sort' => 'invalid']],
    'an unknown field' => [['fields' => ['key', 'estimate']], ['fields.1' => 'invalid']],
    'an unknown property' => [['fields' => ['property:gone']], ['fields.0' => 'invalid']],
    'a field that is no text' => [['fields' => ['key', 7]], ['fields.1' => 'invalid']],
    'fields no list' => [['fields' => ['a' => 'key']], ['fields' => 'invalid']],
    'too many fields' => [['fields' => array_fill(0, 31, 'key')], ['fields' => 'too_many']],
    'sub items as text' => [['show_sub_items' => 'yes'], ['show_sub_items' => 'invalid']],
    'hide_empty as a number' => [['hide_empty' => 1], ['hide_empty' => 'invalid']],
    'hidden_groups no list' => [['hidden_groups' => ['a' => 'backlog']], ['hidden_groups' => 'invalid']],
    'hidden_groups as text' => [['hidden_groups' => 'backlog'], ['hidden_groups' => 'invalid']],
    'a hidden key of the wrong form' => [['hidden_groups' => ['backlog', '', 7, str_repeat('k', 65)]], ['hidden_groups.1' => 'invalid', 'hidden_groups.2' => 'invalid', 'hidden_groups.3' => 'invalid']],
    'show_deferred as text' => [['show_deferred' => 'yes'], ['show_deferred' => 'invalid']],
    'hide_blocked as text' => [['hide_blocked' => 'yes'], ['hide_blocked' => 'invalid']],
    'too many hidden keys' => [['hidden_groups' => array_fill(0, 101, 'none')], ['hidden_groups' => 'too_many_hidden']],
    'everything at once' => [
        ['group_by' => 'milestone', 'sort' => 'rank', 'fields' => ['estimate'], 'show_sub_items' => 1],
        ['group_by' => 'invalid', 'sort' => 'invalid', 'fields.0' => 'invalid', 'show_sub_items' => 'invalid'],
    ],
]);

it('refuses a display that misses a part or has more', function (mixed $raw, array $errors) use ($refusal) {
    expect($refusal($raw))->toBe($errors);
})->with([
    'no object' => ['board', ['' => 'shape']],
    'a list' => [['board', 'state'], ['' => 'shape']],
    'an unknown key' => [[...$board(), 'density' => 'compact'], ['' => 'shape']],
    'nothing' => [[], ['group_by' => 'invalid', 'sort' => 'invalid', 'fields' => 'invalid', 'show_sub_items' => 'invalid']],
    'no fields' => [array_diff_key($board(), ['fields' => true]), ['fields' => 'invalid']],
]);

it('drops unknown fields of a stored display', function () use ($board) {
    $stored = $board(['key', 'estimate', 'property:gone', 7, 'property:customer', 'key']);

    expect(DisplaySchema::read($stored, new FixedPropertyCatalog))
        ->toEqual(new Display(GroupBy::State, new SortSpec('priority', false), ['key', 'property:customer'], false));
});

it('reads what it cannot use of a stored display as the plain list', function () {
    expect(DisplaySchema::read(['layout' => 'board', 'group_by' => 'milestone', 'sort' => ['field' => 'property:gone', 'direction' => 'asc'], 'fields' => 'key', 'show_sub_items' => 'yes'], new FixedPropertyCatalog))
        ->toEqual(new Display(GroupBy::None, SortSpec::manual(), DisplaySchema::DEFAULT_FIELDS, true))
        ->and(DisplaySchema::read([], new FixedPropertyCatalog))
        ->toEqual(new Display(GroupBy::None, SortSpec::manual(), DisplaySchema::DEFAULT_FIELDS, true))
        ->and(DisplaySchema::read(['fields' => ['a' => 'key']], new FixedPropertyCatalog)->fields)
        ->toBe(DisplaySchema::DEFAULT_FIELDS);
});

it('keeps an empty list of fields as the empty list: only a stored non-list takes the default', function () {
    expect(DisplaySchema::read(['fields' => []], new FixedPropertyCatalog)->fields)->toBe([]);
});

it('takes the default fields of the browser (T2-M1)', function () {
    preg_match('/export const DEFAULT_FIELDS = \[(.*?)\];/', (string) file_get_contents(repo_path('resources/js/domain/viewState.ts')), $match);

    expect(array_map(fn (string $field): string => trim($field, " '"), explode(',', $match[1])))->toBe(DisplaySchema::DEFAULT_FIELDS);
});
