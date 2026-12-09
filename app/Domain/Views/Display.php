<?php

namespace App\Domain\Views;

/**
 * How a view shows its items (spec 4.11, P20): grouping, order, the fields of a row or card, and whether sub-items
 * show under their parent, whether a board leaves out its empty columns (`hideEmpty`, WEBU-79) and which of its columns somebody hid by hand
 * (`hiddenGroups`, group keys of `POST /work-items/groups`, WEBU-140) and whether items deferred past today show
 * (`showDeferred`, WEBU-141; missing is hidden) and whether items an open blocker holds up stay out (`hideBlocked`, WEBU-196;
 * missing is shown). The layout is no part of it any more (WEBU-68): each list remembers its own in the browser.
 */
final readonly class Display
{
    /**
     * @param  list<string>  $fields  of `DisplaySchema::FIELDS` and `property:<key>`, in the order they show
     * @param  list<string>  $hiddenGroups  the keys of the columns a board leaves out, each once
     */
    public function __construct(
        public GroupBy $groupBy,
        public SortSpec $sort,
        public array $fields,
        public bool $showSubItems,
        public bool $hideEmpty = false,
        public array $hiddenGroups = [],
        public bool $showDeferred = false,
        public bool $hideBlocked = false,
    ) {}

    /**
     * The normal form, as views store it. `hide_empty` only when set (WEBU-79) and `hidden_groups` only with keys
     * (WEBU-140) and `show_deferred` and `hide_blocked` only when set (WEBU-141, WEBU-196): a view stored before them stays the same, so sending its own answer back changes nothing.
     *
     * @return array{group_by: string, sort: array{field: string, direction: 'asc'|'desc'}, fields: list<string>, show_sub_items: bool, hide_empty?: true, hidden_groups?: non-empty-list<string>, show_deferred?: true, hide_blocked?: true}
     */
    public function toArray(): array
    {
        return [
            'group_by' => $this->groupBy->value,
            'sort' => $this->sort->toArray(),
            'fields' => $this->fields,
            'show_sub_items' => $this->showSubItems,
            ...($this->hideEmpty ? ['hide_empty' => true] : []),
            ...($this->hiddenGroups !== [] ? ['hidden_groups' => $this->hiddenGroups] : []),
            ...($this->showDeferred ? ['show_deferred' => true] : []),
            ...($this->hideBlocked ? ['hide_blocked' => true] : []),
        ];
    }
}
