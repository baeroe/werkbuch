<?php

use App\Actions\Templates\RunTemplate;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\Template;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Support\ItemAgentState;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * WEBU-44: with the step `ready` (Todo) an agent begins an item only when it stands there (A772); Backlog waits.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'Reopened', 'icon' => StateIcon::Circle, 'category' => StateCategory::Unstarted, 'position' => 9]);
    $this->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
        'ready' => $this->states['Todo'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
});

it('begins the item of a template in Todo with the bot as its assignee at once (A809)', function () {
    $template = Template::factory()->create(['project_id' => $this->project->id]);
    $template->update(['payload' => [...$template->payload, 'assignee_id' => $this->kira->id, 'state_id' => $this->states['Todo']]]);
    $waits = Template::factory()->create(['project_id' => $this->project->id]);
    $waits->update(['payload' => [...$waits->payload, 'assignee_id' => $this->kira->id]]);

    ['item' => $item] = RunTemplate::run(actor($this->mara), $template->fresh());
    ['item' => $backlog] = RunTemplate::run(actor($this->mara), $waits->fresh());

    expect($item?->fresh()?->state_id)->toBe($this->states['Todo'])
        ->and(AgentRun::query()->where('work_item_id', $item?->id)->count())->toBe(1)
        ->and($backlog?->fresh()?->state_id)->toBe($this->states['Backlog'])
        ->and(AgentRun::query()->where('work_item_id', $backlog?->id)->count())->toBe(0);
});

$move = fn ($test, WorkItem $item, string $state) => UpdateWorkItem::run(actor($test->mara), $item, ['state_id' => $test->states[$state]]);

it('starts nothing when an item in the backlog is assigned, and says why', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Backlog']]);

    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);

    expect(AgentRun::query()->count())->toBe(0)
        ->and(ItemAgentState::of($item->fresh())['ready_state'])->toBe('Todo');
});

it('starts the task when a person moves the item to Todo, and when it is assigned there', function () use ($move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Backlog']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $move($this, $item, 'Todo');

    $other = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $other, ['assignee_id' => $this->kira->id]);

    expect(AgentRun::query()->where('work_item_id', $item->id)->count())->toBe(1)
        ->and(AgentRun::query()->where('work_item_id', $other->id)->count())->toBe(1)
        ->and(ItemAgentState::of($item->fresh())['ready_state'])->toBeNull();
});

it('begins like before without the step ready', function () {
    Workflow::default()->forceFill(['agent_states' => [...Workflow::default()->agentStates(), 'ready' => null]])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Backlog']]);

    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);

    expect(AgentRun::query()->count())->toBe(1)->and(ItemAgentState::of($item->fresh())['ready_state'])->toBeNull();
});

it('leaves an item of the bot in Reopened waiting: no step makes it ready any more (WEBU-126)', function () use ($move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Reopened']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);

    $moved = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Backlog'], 'assignee_id' => $this->kira->id]);
    $move($this, $moved, 'Reopened');

    expect(AgentRun::query()->where('work_item_id', $item->id)->count())->toBe(0)
        ->and(AgentRun::query()->where('work_item_id', $moved->id)->count())->toBe(0);
});

it('wakes the strand with a PR when a person moves the item back to Todo, and nothing on Reopened (spec Agenten 4.1, 1)', function () use ($move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $thread = AgentThread::query()->sole();
    $thread->forceFill(['pr_number' => 7])->save();
    AgentRun::query()->update(['status' => 'succeeded']);

    $move($this, $item, 'Reopened');
    expect(AgentRun::query()->count())->toBe(1);

    $move($this, $item->fresh(), 'Todo');
    expect(AgentRun::query()->wokeBy('assigned')->count())->toBe(2)
        ->and(AgentRun::query()->latest('id')->first()->thread_id)->toBe($thread->id)
        ->and(AgentThread::query()->count())->toBe(1);
});

it('leaves an item with a running task and no PR alone when it is moved back to Todo', function () use ($move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $move($this, $item, 'In Progress');
    $move($this, $item, 'Todo');

    expect(AgentRun::query()->count())->toBe(1);
});

it('starts no child of an epic itself: a child without assignee that comes to Todo wakes the epic (spec Agenten 8)', function () use ($move) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $first = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Backlog']]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect($epicStrand->per_child)->toBeTrue()->and(AgentRun::query()->sole()->only(['thread_id', 'light']))->toBe(['thread_id' => $epicStrand->id, 'light' => true]);

    $move($this, $first, 'Todo');
    expect(AgentRun::query()->where('work_item_id', $first->id)->exists())->toBeFalse()
        ->and(AgentRun::query()->sole()->causes)->toBe([['kind' => 'assigned'], ['kind' => 'epic', 'keys' => [$first->key]]]);
});

it('says it waits for Todo only before the start, never at an item done or at work without a strand (WEBU-91)', function () {
    $done = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Done'], 'assignee_id' => $this->kira->id]);
    AgentThread::query()->create([
        'work_item_id' => $done->id, 'bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'status' => AgentThread::MERGED,
    ]);
    $working = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $backlog = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Backlog'], 'assignee_id' => $this->kira->id]);

    expect(ItemAgentState::of($done->fresh())['ready_state'])->toBeNull()
        ->and(ItemAgentState::of($working->fresh())['ready_state'])->toBeNull()
        ->and(ItemAgentState::of($backlog->fresh())['ready_state'])->toBe('Todo');
});
