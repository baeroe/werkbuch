<?php

use App\Access\ProjectRole;
use App\Actions\WorkItems\ListHistory;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Automations\AutomationKey;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Events\EventType;
use App\Http\Resources\HistoryEntryResource;
use App\Models\AgentRun;
use App\Models\Automation;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTransition;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * "Kinder mit dem Epic aus dem Backlog holen" (WEBU-199): an epic that leaves the backlog for an open state takes its
 * children from the backlog to the first unstarted state their workflow lets them move to, as the default bot on
 * behalf of the person who moved the epic. In the transaction of the move, after it.
 */

/** WEB with Mara as its admin, the automation switched on (or off) and an epic in Backlog with children in these states. */
$world = function (bool $on = true, ?Workflow $workflow = null, array $children = ['Backlog', 'Backlog', 'In Progress']): array {
    $mara = User::factory()->create(['name' => 'Mara']);
    $web = Project::factory()->identifier('WEB')->member($mara, ProjectRole::Admin)
        ->create(['lead_id' => $mara->id] + ($workflow === null ? [] : ['workflow_id' => $workflow->id]));
    Automation::factory()->key(AutomationKey::ChildrenFromBacklog)->create(['enabled' => $on]);
    $epic = WorkItem::factory()->for($web)->epic()->inState('Backlog')->create(['created_by' => $mara->id]);
    $kids = array_map(fn (string $state) => WorkItem::factory()->childOf($epic)->inState($state)->create(['created_by' => $mara->id]), $children);

    return [$web, $mara, $epic, $kids];
};

$state = fn (Project $project, string $name): string => (string) $project->workflow()->firstOrFail()->states()->where('name', $name)->value('id');

$move = fn (User $user, WorkItem $item, string $to): WorkItem => TransitionWorkItem::run(actor($user), $item, ['to_state_id' => $to]);

$states = fn (array $items): array => array_map(fn (WorkItem $item) => $item->fresh()->state->name, $items);

it('takes the children in the backlog to Todo when the epic leaves the backlog', function () use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world();

    $move($mara, $epic, $state($web, 'Todo'));
    $moved = eventsOf(EventType::WorkItemStateChanged, $kids[0])->sole();
    $history = collect(ListHistory::run(actor($mara), $kids[1], [])->page->items())->map(fn ($e) => (new HistoryEntryResource($e))->resolve())->last();

    expect($states($kids))->toBe(['Todo', 'Todo', 'In Progress'])
        ->and(eventsOf(EventType::WorkItemStateChanged, $kids[2]))->toHaveCount(0)
        ->and($moved->actor_id)->toBe(User::defaultBot()->id)
        ->and($moved->meta)->toMatchArray(['via' => Actor::VIA_AUTOMATION, 'reason' => 'children_from_backlog', 'on_behalf_of' => $mara->id])
        ->and($history)->toMatchArray(['type' => 'work_item.state_changed', 'reason' => 'children_from_backlog', 'via' => 'automation']);
});

it('also when the epic starts straight away', function () use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world();

    $move($mara, $epic, $state($web, 'In Progress'));

    expect($states($kids))->toBe(['Todo', 'Todo', 'In Progress']);
});

it('moves no child when off', function () use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world(false);

    $move($mara, $epic, $state($web, 'Todo'));

    expect($states($kids))->toBe(['Backlog', 'Backlog', 'In Progress']);
});

it('moves no child when the epic goes from the backlog straight to Done or Cancelled', function (string $closed) use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world();

    $move($mara, $epic, $state($web, $closed));

    expect($states($kids))->toBe(['Backlog', 'Backlog', 'In Progress']);
})->with(['Done', 'Cancelled']);

it('takes nothing along on the way back, nor from another open state', function () use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world(children: ['Todo', 'Backlog']);

    $move($mara, $epic, $state($web, 'Todo'));
    $move($mara, $kids[0], $state($web, 'Backlog'));
    $move($mara, $epic->fresh(), $state($web, 'Backlog'));
    expect($states($kids))->toBe(['Backlog', 'Todo']);

    $epic->update(['state_id' => $state($web, 'Todo')]);
    $move($mara, $epic->fresh(), $state($web, 'In Progress'));
    expect($states($kids))->toBe(['Backlog', 'Todo']);
});

it('leaves an archived child where it is', function () use ($world, $state, $move, $states) {
    [$web, $mara, $epic, $kids] = $world(children: ['Backlog', 'Backlog']);
    $kids[1]->update(['archived_at' => now()]);

    $move($mara, $epic, $state($web, 'Todo'));

    expect($states($kids))->toBe(['Todo', 'Backlog']);
});

it('leaves a child its workflow does not let move, the others and the epic move', function () use ($world, $states) {
    // Backlog, Doing, Done; Todo (unstarted) and Icebox (backlog) added; Icebox may only go to Doing
    $workflow = Workflow::factory()->create(['is_free' => false]);
    $workflow->states()->create(['name' => 'Todo', 'icon' => StateIcon::Circle, 'category' => StateCategory::Unstarted, 'position' => 3]);
    $workflow->states()->create(['name' => 'Icebox', 'icon' => StateIcon::Dashed, 'category' => StateCategory::Backlog, 'position' => 4]);
    $ids = $workflow->states()->pluck('id', 'name');
    foreach ([['Backlog', 'Todo'], ['Icebox', 'Doing']] as [$from, $to]) {
        WorkflowTransition::query()->create(['workflow_id' => $workflow->id, 'from_state_id' => $ids[$from], 'to_state_id' => $ids[$to]]);
    }
    [, $mara, $epic, $kids] = $world(workflow: $workflow, children: ['Backlog', 'Icebox', 'Backlog']);

    TransitionWorkItem::run(actor($mara), $epic, ['to_state_id' => $ids['Todo']]);

    expect($epic->fresh()->state->name)->toBe('Todo')
        ->and($states($kids))->toBe(['Todo', 'Icebox', 'Todo']);
});

it('starts no agent for a child of a bot it takes to Todo, where a person would', function () use ($world, $state, $move, $states) {
    consumers(AgentConsumer::class);
    $workflow = Workflow::default();
    $ids = $workflow->states()->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $ids['In Progress'], 'review' => $ids['Pending'], 'merged' => $ids['Done'], 'ready' => $ids['Todo']]])->save();
    [$web, $mara, $epic, $kids] = $world(children: ['Backlog']);
    FakeGitHub::connected();
    FakeGitHub::link($web);
    $kira = AgentWorld::agent([$web]);
    $other = WorkItem::factory()->for($web)->inState('Backlog')->create();
    foreach ([$kids[0], $other] as $item) {
        UpdateWorkItem::run(actor($mara), $item, ['assignee_id' => $kira->id]);
    }

    $move($mara, $epic->fresh(), $state($web, 'Todo'));
    expect($states($kids))->toBe(['Todo'])
        ->and(AgentRun::query()->count())->toBe(0);

    $move($mara, $other, $state($web, 'Todo'));
    expect(AgentRun::query()->where('work_item_id', $other->id)->count())->toBe(1);
});
