<?php

use App\Access\ProjectRole;
use App\Actions\WorkItems\AddRelation;
use App\Actions\WorkItems\GroupWorkItems;
use App\Actions\WorkItems\ListWorkItems;
use App\Actions\WorkItems\QueryWorkItems;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Models\Project;
use App\Models\RelationType;
use App\Models\View;
use App\Models\WorkItem;

/*
 * The switch „Blockierte ausblenden“ of a display (WEBU-196): with `hide_blocked` a list, its groups and their numbers
 * leave out the items an open blocker holds up; the blocker itself and every other item stay. Missing is off.
 */

/** WEB with Mara as member: `blocker` blocks `held`, `free` is on its own. */
$world = function (): array {
    $web = Project::factory()->identifier('WEB')->public()->create();
    $mara = memberOf($web, ProjectRole::Member, ['name' => 'Mara']);
    $blocker = WorkItem::factory()->for($web)->create(['assignee_id' => $mara->id]);
    $held = WorkItem::factory()->for($web)->create(['assignee_id' => $mara->id]);
    $free = WorkItem::factory()->for($web)->create();
    $blocks = RelationType::query()->where('built_in', 'blocks')->firstOrFail();
    AddRelation::run(actor($mara), $blocker, ['type_id' => $blocks->id, 'target_id' => $held->id]);

    return compact('web', 'mara', 'blocker', 'held', 'free');
};

$keys = fn ($result): array => collect($result->page->items())->map(fn (WorkItem $item) => $item->key)->sort()->values()->all();

$display = fn (array $more = []): array => ['group_by' => 'none', 'sort' => ['field' => 'rank', 'direction' => 'asc'], 'fields' => [], 'show_sub_items' => true, ...$more];

it('leaves the blocked items out of a list, its groups and their numbers only when it hides them', function () use ($world, $keys, $display) {
    $w = $world();
    $mara = actor($w['mara']);
    $all = collect([$w['blocker']->key, $w['held']->key, $w['free']->key])->sort()->values()->all();
    $free = collect([$w['blocker']->key, $w['free']->key])->sort()->values()->all();
    $hiding = View::factory()->create(['display' => $display(['hide_blocked' => true])]);
    $plain = View::factory()->create(['display' => $display()]);

    expect($keys(QueryWorkItems::run($mara, ['hide_blocked' => true])))->toBe($free)
        ->and(QueryWorkItems::run($mara, ['hide_blocked' => true])->total)->toBe(2)
        ->and($keys(QueryWorkItems::run($mara, [])))->toBe($all)
        ->and(QueryWorkItems::run($mara, [])->total)->toBe(3)
        // the view says it, the request over the view
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $hiding->id])))->toBe($free)
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $plain->id])))->toBe($all)
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $hiding->id, 'hide_blocked' => false])))->toBe($all)
        ->and($keys(QueryWorkItems::run($mara, ['hide_blocked' => true, 'show_sub_items' => false])))->toBe($free)
        ->and($keys(ListWorkItems::run($mara, ['view' => $hiding->id])))->toBe($free)
        ->and($keys(ListWorkItems::run($mara, [])))->toBe($all);

    $groups = GroupWorkItems::run($mara, ['group_by' => 'assignee', 'hide_blocked' => true]);
    expect($groups->total)->toBe(2)
        ->and(collect($groups->groups)->map(fn ($group) => [$group->key, $group->count])->all())->toBe([[$w['mara']->id, 1], ['none', 1]])
        ->and(GroupWorkItems::run($mara, ['group_by' => 'assignee'])->total)->toBe(3);

    // the blocker is done: the item is free again
    $done = (string) $w['web']->workflow()->firstOrFail()->states()->where('category', 'completed')->value('id');
    TransitionWorkItem::run($mara, $w['blocker'], ['to_state_id' => $done]);
    expect($keys(QueryWorkItems::run($mara, ['hide_blocked' => true])))->toBe($all);
});
