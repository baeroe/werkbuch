<?php

namespace App\Domain\Views;

use App\Domain\Filter\Field;
use App\Domain\Filter\InvalidInput;
use App\Domain\Filter\PropertyCatalog;

/**
 * The schema of a display, `{group_by, sort, fields, show_sub_items}`, all four required, the optional `hide_empty` (a
 * board leaves out its empty columns; missing reads as `false`, WEBU-79) and the optional `hidden_groups` (the keys of
 * the columns a board leaves out, any texts of 1 to `MAX_GROUP_KEY` characters, at most `MAX_HIDDEN_GROUPS`; a key no
 * group has is no error, doubles are dropped; missing reads as none, WEBU-140) and the optional `show_deferred` (items
 * deferred past today show; missing reads as `false`, WEBU-141) and the optional `hide_blocked` (items an open blocker
 * holds up stay out; missing reads as `false`, WEBU-196): `parse` checks input
 * strictly, `read` reads a stored display without ever refusing it. A `layout` of an older client is passed over, of
 * any value (WEBU-68: the layout belongs to each list in the browser, no view stores one, A75).
 *
 * Codes, at paths relative to the display: `shape` (no object, or a key it does not know; at `''`), `invalid` (at
 * `group_by`, `sort`, `fields`, `fields.<n>`, `show_sub_items`, `hide_empty`, `show_deferred`, `hide_blocked`, `hidden_groups`, `hidden_groups.<n>`: missing or of the
 * wrong form), `too_many` (more than `MAX_FIELDS` fields, at `fields`), `too_many_hidden` (more than
 * `MAX_HIDDEN_GROUPS` keys, at `hidden_groups`). A field is one of `FIELDS` or `property:<key>` of any property of the
 * catalog; doubles are dropped, the order stays.
 */
final class DisplaySchema
{
    /** The fields of every item a row, card or column can show. */
    public const FIELDS = ['key', 'title', 'state', 'assignee', 'priority', 'labels', 'start_date', 'due_date', 'project', 'created_at', 'updated_at'];

    public const MAX_FIELDS = 30;

    /** How many columns a display hides at most, and how long a key of a group may be (a ULID has 26 characters). */
    public const MAX_HIDDEN_GROUPS = 100;

    public const MAX_GROUP_KEY = 64;

    /** The fields a list shows when a stored display has none to read (`DEFAULT_FIELDS` of `viewState.ts`, a test compares them, T2-M1). */
    public const DEFAULT_FIELDS = ['key', 'state', 'priority', 'labels', 'due_date', 'assignee'];

    private const KEYS = ['layout', 'group_by', 'sort', 'fields', 'show_sub_items', 'hide_empty', 'hidden_groups', 'show_deferred', 'hide_blocked'];

    /**
     * @throws InvalidInput
     */
    public static function parse(mixed $raw, PropertyCatalog $catalog): Display
    {
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw)) || array_diff(array_keys($raw), self::KEYS) !== []) {
            throw new InvalidInput(['' => 'shape']);
        }

        $errors = [];

        $groupBy = is_string($raw['group_by'] ?? null) ? GroupBy::tryFrom($raw['group_by']) : null;
        if ($groupBy === null) {
            $errors['group_by'] = 'invalid';
        }

        $sort = null;
        try {
            $sort = SortSpec::parse($raw['sort'] ?? null, $catalog);
        } catch (InvalidInput) {
            $errors['sort'] = 'invalid';
        }

        $fields = $raw['fields'] ?? null;
        if (! is_array($fields) || ! array_is_list($fields)) {
            $errors['fields'] = 'invalid';
        } elseif (count($fields) > self::MAX_FIELDS) {
            $errors['fields'] = 'too_many';
        } else {
            foreach ($fields as $index => $field) {
                if (! self::known($field, $catalog)) {
                    $errors["fields.{$index}"] = 'invalid';
                }
            }
        }

        $showSubItems = $raw['show_sub_items'] ?? null;
        if (! is_bool($showSubItems)) {
            $errors['show_sub_items'] = 'invalid';
        }

        $hideEmpty = $raw['hide_empty'] ?? false;
        if (! is_bool($hideEmpty)) {
            $errors['hide_empty'] = 'invalid';
        }

        $showDeferred = $raw['show_deferred'] ?? false;
        if (! is_bool($showDeferred)) {
            $errors['show_deferred'] = 'invalid';
        }

        $hideBlocked = $raw['hide_blocked'] ?? false;
        if (! is_bool($hideBlocked)) {
            $errors['hide_blocked'] = 'invalid';
        }

        $hidden = $raw['hidden_groups'] ?? [];
        if (! is_array($hidden) || ! array_is_list($hidden)) {
            $errors['hidden_groups'] = 'invalid';
        } elseif (count($hidden) > self::MAX_HIDDEN_GROUPS) {
            $errors['hidden_groups'] = 'too_many_hidden';
        } else {
            foreach ($hidden as $index => $key) {
                if (! self::groupKey($key)) {
                    $errors["hidden_groups.{$index}"] = 'invalid';
                }
            }
        }

        if ($errors !== [] || $groupBy === null || $sort === null || ! is_array($fields) || ! is_bool($showSubItems) || ! is_bool($hideEmpty) || ! is_bool($showDeferred) || ! is_bool($hideBlocked) || ! is_array($hidden)) {
            throw new InvalidInput($errors);
        }

        return new Display($groupBy, $sort, self::fields($fields, $catalog), $showSubItems, $hideEmpty, self::hidden($hidden), $showDeferred, $hideBlocked);
    }

    /**
     * A stored display: unknown fields and properties that are gone drop out, so do hidden keys of the wrong form (and
     * those past `MAX_HIDDEN_GROUPS`); a grouping, sort or switch that does
     * not fit (any more) reads as the plain list (no grouping, the manual order, sub-items shown); a `layout` stored
     * before WEBU-68 is passed over.
     *
     * @param  array<mixed>  $stored
     */
    public static function read(array $stored, PropertyCatalog $catalog): Display
    {
        $groupBy = is_string($stored['group_by'] ?? null) ? GroupBy::tryFrom($stored['group_by']) : null;
        $sort = is_array($stored['sort'] ?? null) ? SortSpec::read($stored['sort'], $catalog) : SortSpec::manual();
        $fields = is_array($stored['fields'] ?? null) && array_is_list($stored['fields']) ? self::fields($stored['fields'], $catalog) : self::DEFAULT_FIELDS;
        $showSubItems = $stored['show_sub_items'] ?? null;

        $hidden = is_array($stored['hidden_groups'] ?? null) ? self::hidden($stored['hidden_groups']) : [];

        return new Display($groupBy ?? GroupBy::None, $sort, $fields, is_bool($showSubItems) ? $showSubItems : true, ($stored['hide_empty'] ?? false) === true, array_slice($hidden, 0, self::MAX_HIDDEN_GROUPS), ($stored['show_deferred'] ?? false) === true, ($stored['hide_blocked'] ?? false) === true);
    }

    /**
     * The keys of hidden columns that are texts of the right length, each once in the order given.
     *
     * @param  array<mixed>  $keys
     * @return list<string>
     */
    private static function hidden(array $keys): array
    {
        /** @var list<string> $known */
        $known = array_values(array_unique(array_filter($keys, self::groupKey(...))));

        return $known;
    }

    private static function groupKey(mixed $key): bool
    {
        return is_string($key) && $key !== '' && mb_strlen($key) <= self::MAX_GROUP_KEY;
    }

    /**
     * The known fields, each once in the order given.
     *
     * @param  array<mixed>  $fields
     * @return list<string>
     */
    private static function fields(array $fields, PropertyCatalog $catalog): array
    {
        $known = [];
        foreach ($fields as $field) {
            if (self::known($field, $catalog) && ! in_array($field, $known, true)) {
                $known[] = $field;
            }
        }

        /** @var list<string> $known */
        return $known;
    }

    private static function known(mixed $field, PropertyCatalog $catalog): bool
    {
        if (! is_string($field)) {
            return false;
        }

        return in_array($field, self::FIELDS, true)
            || (str_starts_with($field, Field::PROPERTY_PREFIX) && Field::named($field, $catalog) !== null);
    }
}
