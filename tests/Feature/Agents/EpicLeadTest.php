<?php

use App\Actions\Agents\AdvanceEpic;
use App\Actions\Agents\CompleteThread;
use App\Actions\Agents\EndClosedThread;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\MergeThread;
use App\Actions\Agents\ReadyEpic;
use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\CreateWorkItem;
use App\Actions\WorkItems\DeleteWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemRelation;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * Spec Agenten 8 (WEBU-121): the agent leads an epic. It starts the children itself, werkbuch wakes it at the epic
 * (`epic`) when a child changes, the epic gets its branch, draft PR, ready PR, review and merge from werkbuch.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->github = FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'In Review', 'icon' => StateIcon::Circle, 'category' => StateCategory::Started, 'position' => 9]);
    $this->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['In Review'],
        'blocked' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $this->system = Actor::system($this->kira, 'test');
});

/** The runner claims; the run as the protocol gives it (work with a place to write sets its ticket to `working`). */
$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

/** The runner reports the end of a run. */
$finish = fn (TestCase $test, array $run, array $result = []) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

/** A delivery of a PR of the agent on the branch of a strand. */
$pr = function (TestCase $test, AgentThread $thread, string $action, string $sha, int $number, array $more = []): void {
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'title' => 'Change things', 'body' => 'Fixes',
        'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch], 'base' => ['ref' => $thread->base_branch, 'sha' => str_repeat('c', 40)], ...$more,
    ]))->assertStatus(202);
    $test->github->pulls[$number] = ['head' => ['sha' => $sha, 'ref' => $thread->branch], 'base' => ['ref' => $thread->base_branch], 'draft' => $more['draft'] ?? false];
};

/** A green check run at a commit. */
$green = fn (TestCase $test, string $sha, int $id) => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', 'success', $id))->assertStatus(202);

/** The runs that wait or run at an item. */
$open = fn (WorkItem $item) => AgentRun::query()->where('work_item_id', $item->id)->whereIn('status', ['queued', 'waiting', 'running'])->get();

it('lets the agent lead an epic with three children from the plan to the merge', function () use ($claim, $finish, $pr, $green, $open) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo'], 'rank' => 'a0']);
    $map = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Map', 'state_id' => $this->states['Todo'], 'rank' => 'a1']);
    $copy = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Copy', 'state_id' => $this->states['Backlog'], 'rank' => 'a2']);
    WorkItemRelation::factory()->blocks()->create(['source_id' => $form->id, 'target_id' => $map->id]);

    /** A child runs from its PR into the branch of the epic through CI and review to its merge. */
    $merge = function (array $task, WorkItem $child, int $number, string $sha) use ($claim, $finish, $pr, $green) {
        $strand = AgentThread::query()->where('work_item_id', $child->id)->sole();
        $pr($this, $strand, 'opened', $sha, $number);
        AgentWorld::sets($task, $child, $this->states['In Review']);
        $finish($this, $task, ['commit' => $sha]);
        $green($this, $sha, 3_000_000 + $number);
        $review = $claim($this);
        // the runner diffs the review against the branch of the epic, not main: else it holds the children merged before (WEBU-326)
        expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($sha)->and($review['base_branch'])->toBe($strand->base_branch)->not->toBe('main');
        $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
        expect($child->fresh()->state_id)->toBe($this->states['Done'])->and($strand->fresh()->status)->toBe(AgentThread::MERGED);
    };

    // Mara gives the epic to Kira: a light run at the epic, it reads and plans; werkbuch starts no child
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);
    $plan = $claim($this);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect($plan['item']['key'])->toBe($epic->key)->and($plan['light'])->toBeTrue()
        ->and($epicStrand->only(['per_child', 'base_branch']))->toBe(['per_child' => true, 'base_branch' => 'main'])
        ->and($plan['prompt'])->toContain('The children of the epic')->toContain("{$form->key} · Todo · nobody · Form")->toContain("{$copy->key} · Backlog")
        ->and(AgentThread::query()->count())->toBe(1);

    // it starts the form itself (the map waits for it, the copy is parked) and ends: the epic plans, a clear end
    AgentWorld::sets($plan, $epic, $this->states['In Progress']);
    AgentWorld::acts($plan, $form, ['assignee_id' => $this->kira->id]);
    $finish($this, $plan);
    expect(AgentRun::query()->findOrFail($plan['id'])->status->value)->toBe('succeeded')
        ->and($open($form))->toHaveCount(1)->and($open($epic))->toHaveCount(0);

    // the form: its own strand into the branch of the epic; the branch comes from main at the claim
    $task = $claim($this);
    expect($task['item']['key'])->toBe($form->key)->and($task['light'])->toBeFalse()->and($task['thread']['base_branch'])->toBe($epicStrand->branch)
        ->and($this->github->createdBranches)->toBe([['branch' => $epicStrand->branch, 'sha' => $this->github->branches['main']]]);
    $merge($task, $form, 12, str_repeat('a', 40));

    // its merge: the draft PR of the epic, and the agent wakes at the epic (light while the PR is a draft)
    expect($this->github->openedPulls)->toBe([['number' => 100, 'head' => $epicStrand->branch, 'base' => 'main', 'title' => "{$epic->key}: Contact page", 'body' => "Fixes {$epic->key}", 'draft' => true]]);
    $woke = $claim($this);
    expect($woke['item']['key'])->toBe($epic->key)->and($woke['light'])->toBeTrue()
        ->and(AgentRun::query()->findOrFail($woke['id'])->causes)->toBe([['kind' => 'epic', 'keys' => [$form->key]]])
        ->and($woke['prompt'])->toContain("Children of your epic changed ({$form->key}): read their proof and latest comments first");
    AgentWorld::acts($woke, $map, ['assignee_id' => $this->kira->id]);
    $finish($this, $woke);

    // the map waits for a person: Pending wakes the epic at once
    $task = $claim($this);
    expect($task['item']['key'])->toBe($map->key);
    AgentWorld::sets($task, $map, $this->states['Pending']);
    $finish($this, $task, ['summary' => 'I need the API key of the map service.']);
    $woke = $claim($this);
    expect(AgentRun::query()->findOrFail($woke['id'])->causes)->toBe([['kind' => 'epic', 'keys' => [$map->key]]]);
    $finish($this, $woke);
    expect(AgentThread::query()->where('work_item_id', $map->id)->sole()->status)->toBe(AgentThread::OPEN)
        ->and($open($epic))->toHaveCount(0);

    // Mara answers at the map: it goes on and merges
    AddComment::run(actor($this->mara), $map->fresh(), ['body' => 'The key is in the vault.']);
    $merge($claim($this), $map, 13, str_repeat('d', 40));

    // the copy is parked in the backlog: the agent asks at the epic and ends; nothing can begin, a clear end
    $finish($this, $claim($this), ['summary' => "Does {$copy->key} belong to the epic?"]);
    expect($open($epic))->toHaveCount(0)->and(AgentRun::query()->wokeBy('unfinished')->exists())->toBeFalse();

    // Mara cancels the copy: every child is closed, the agent checks the whole and sets the epic to review
    UpdateWorkItem::run(actor($this->mara), $copy->fresh(), ['state_id' => $this->states['Cancelled']]);
    $last = $claim($this);
    expect(AgentRun::query()->findOrFail($last['id'])->causes)->toBe([['kind' => 'epic', 'keys' => [$copy->key]]]);
    AgentWorld::sets($last, $epic, $this->states['In Review']);
    expect($this->github->ready)->toBe([]);
    $finish($this, $last);
    expect($this->github->ready)->toBe(['PR_fake100'])->and($epicStrand->fresh()->ready_requested_at)->not->toBeNull();

    // ready for review: CI and the review of the whole epic PR, then the merge into main
    $head = str_repeat('f', 40);
    $pr($this, $epicStrand->fresh(), 'ready_for_review', $head, 100, ['title' => "{$epic->key}: Contact page", 'body' => "Fixes {$epic->key}"]);
    $green($this, $head, 3_000_100);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['prompt'])->toContain('#100')->toContain('base branch `main`');
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect(collect($this->github->merges)->pluck('number')->all())->toBe([12, 13, 100])
        ->and($epic->fresh()->state_id)->toBe($this->states['Done'])
        ->and($epicStrand->fresh()->status)->toBe(AgentThread::MERGED)
        ->and(AgentRun::query()->where('work_item_id', $epic->id)->where('type', 'work')->pluck('light')->all())->toBe([true, true, true, true, true]);
});

it('remembers a change of someone else while the session at the epic runs and wakes the epic after it', function () use ($claim, $finish) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);
    $plan = $claim($this);
    AgentWorld::sets($plan, $epic, $this->states['In Progress']);

    // own changes of the session never wake, Mara's change waits at the strand for its end
    AgentWorld::sets($plan, $form, $this->states['Backlog']);
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['state_id' => $this->states['Cancelled']]);
    $strand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect($strand->pending_causes)->toHaveCount(1)->and($strand->pending_causes[0]['cause'])->toBe(['kind' => 'epic', 'keys' => [$form->key]]);

    $finish($this, $plan);
    $woke = AgentRun::query()->where('work_item_id', $epic->id)->where('status', 'queued')->sole();
    expect($woke->causes)->toBe([['kind' => 'epic', 'keys' => [$form->key]]])->and($woke->light)->toBeTrue();
});

it('wakes the epic for a quiet change only while no child is at work', function () {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->kira->id]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true]);
    $child = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $form->id, 'parent_thread_id' => $strand->id]);

    // a new child while the form is at work: nothing
    $new = CreateWorkItem::run(actor($this->mara), ['project_id' => $this->project->id, 'type_id' => $form->type_id, 'title' => 'Imprint', 'parent_id' => $epic->id]);
    expect(AgentRun::query()->where('work_item_id', $epic->id)->count())->toBe(0);

    // the form is no longer at work: a move into the epic, a new rank, a removed blocker wake it
    $child->forceFill(['status' => AgentThread::MERGED])->save();
    $other = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $other, ['parent_id' => $epic->id]);
    expect(AgentRun::query()->where('work_item_id', $epic->id)->sole()->causes)->toBe([['kind' => 'epic', 'keys' => [$other->key]]]);
    UpdateWorkItem::run(actor($this->mara), $new->fresh(), ['rank' => 'a6']);
    UpdateWorkItem::run(actor($this->mara), $new->fresh(), ['title' => 'Imprint and privacy']);
    expect(AgentRun::query()->where('work_item_id', $epic->id)->sole()->causes)->toBe([['kind' => 'epic', 'keys' => [$other->key]], ['kind' => 'epic', 'keys' => [$new->key]]]);
});

it('ends a session at an epic in planning clearly only while a child is at work or none can begin, else unfinished', function () use ($claim, $finish) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);

    // the agent plans but starts nothing, though the form could begin: unfinished, once
    $plan = $claim($this);
    AgentWorld::sets($plan, $epic, $this->states['In Progress']);
    $finish($this, $plan);
    $again = $claim($this);
    expect(AgentRun::query()->findOrFail($again['id'])->causes)->toBe([['kind' => 'unfinished', 'reason' => 'epic']])
        ->and($again['prompt'])->toContain('Your last session at the epic ended without it being clear how it goes on');

    // again: the epic waits for a person
    $finish($this, $again);
    expect($epic->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->mara->id]);
});

it('puts an epic still on Todo to work when its session ends with a child at work, without unfinished (WEBU-195)', function () use ($claim, $finish, $open) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);

    // the agent starts the form, but the epic stays on Todo (its move failed): the child is at work, the epic plans
    $plan = $claim($this);
    AgentWorld::acts($plan, $form, ['assignee_id' => $this->kira->id]);
    $finish($this, $plan);

    expect(AgentRun::query()->wokeBy('unfinished')->exists())->toBeFalse()
        ->and($open($form))->toHaveCount(1)->and($open($epic))->toHaveCount(0)
        ->and($epic->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
});

it('takes a state the agent put the epic on on purpose, and waits on Pending while the only child is with a person', function () use ($claim, $finish) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);

    $plan = $claim($this);
    AgentWorld::sets($plan, $epic, $this->states['Pending']);
    $finish($this, $plan);
    expect(AgentRun::query()->wokeBy('unfinished')->exists())->toBeFalse();

    // Backlog (the initial state) is a state the agent may set: nothing either
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['assignee_id' => null]);
    $woke = $claim($this);
    AgentWorld::sets($woke, $epic, $this->states['Backlog']);
    $finish($this, $woke);
    expect(AgentRun::query()->wokeBy('unfinished')->exists())->toBeFalse();
});

it('gives an epic of nobody whose children are all closed to the bot of its strand and wakes it', function () {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $map = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);

    // a child given alone makes the strand of the epic for its branch; the epic stays nobody's
    UpdateWorkItem::run(actor($this->mara), $form, ['assignee_id' => $this->kira->id]);
    $strand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect($epic->fresh()->assignee_id)->toBeNull()->and(AgentThread::query()->where('work_item_id', $form->id)->sole()->parent_thread_id)->toBe($strand->id);

    // the form closes, the map is still open: nothing
    AgentRun::query()->update(['status' => 'canceled']);
    AgentThread::query()->where('work_item_id', $form->id)->update(['status' => AgentThread::MERGED]);
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['state_id' => $this->states['Done']]);
    expect($epic->fresh()->assignee_id)->toBeNull();

    // the map closes: the epic goes to Kira, who wakes at it
    UpdateWorkItem::run(actor($this->mara), $map->fresh(), ['state_id' => $this->states['Done']]);
    expect($epic->fresh()->assignee_id)->toBe($this->kira->id)
        ->and(AgentRun::query()->where('work_item_id', $epic->id)->sole()->causes)->toBe([['kind' => 'epic', 'keys' => [$map->key]]]);

    // an epic of a person is hers: nothing
    $other = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    $child = WorkItem::factory()->for($this->project)->childOf($other)->create(['state_id' => $this->states['Todo']]);
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $other->id, 'per_child' => true]);
    UpdateWorkItem::run(actor($this->mara), $child, ['state_id' => $this->states['Done']]);
    expect(AgentRun::query()->where('work_item_id', $other->id)->exists())->toBeFalse()->and($other->fresh()->assignee_id)->toBe($this->mara->id);
});

it('holds the move of an epic with open children to review until the last child is closed, and never merges it before', function () {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => 'agent/epic', 'pr_number' => 100, 'pr_draft' => true]);

    // Mara moves the epic to review: it waits for the form, which wakes the agent as before
    UpdateWorkItem::run(actor($this->mara), $epic, ['state_id' => $this->states['In Review']]);
    expect($strand->fresh()->ready_requested_at)->toBeNull()->and(ReadyEpic::run($this->system, $strand))->toBe('waiting');
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['rank' => 'a5']);
    $woke = AgentRun::query()->where('work_item_id', $epic->id)->sole();

    // the last child closes while a run of the epic waits: the run ends first, then the epic gets ready
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['state_id' => $this->states['Done']]);
    expect($strand->fresh()->ready_requested_at)->toBeNull();
    $woke->forceFill(['status' => 'succeeded', 'finished_at' => now()])->save();
    expect(HandleRunResult::run($this->system, $woke))->toBe('ready')->and($strand->fresh()->ready_requested_at)->not->toBeNull();

    // a child opened after that holds the merge (spec Agenten 8, „nie zu früh“)
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $strand->forceFill(['merge_sha' => str_repeat('a', 40), 'head_sha' => str_repeat('a', 40)])->save();
    $this->github->pulls[100] = ['head' => ['sha' => str_repeat('a', 40), 'ref' => 'agent/epic'], 'base' => ['ref' => 'main'], 'mergeable' => true, 'mergeable_state' => 'clean'];
    $this->github->checkRuns[str_repeat('a', 40)] = [];
    expect(MergeThread::run($this->system, $strand->id, str_repeat('a', 40)))->toBe('held')->and($this->github->merges)->toBe([]);
});

it('merges an epic on review once a child added after it got ready closes, leaves or is deleted without a commit', function (string $how) use ($claim, $finish, $pr, $green) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Review'], 'assignee_id' => $this->kira->id]);
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Done']]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => 'agent/epic', 'pr_number' => 100, 'ready_requested_at' => now()]);
    $head = str_repeat('a', 40);
    $pr($this, $strand, 'opened', $head, 100, ['title' => "{$epic->key}: Epic", 'body' => "Fixes {$epic->key}"]);

    // a child comes after the epic got ready: CI and review pass, the merge holds for it
    $late = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $green($this, $head, 3_000_100);
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([])->and($strand->fresh()->merge_sha)->toBeNull();

    // it closes, leaves the epic or is deleted without a commit: the epic merges
    if ($how === 'deleted') {
        DeleteWorkItem::run(actor($this->mara), $late->fresh());
    } elseif ($how !== 'closes' && $how !== 'leaves') {
        // Kira closes it at work (done or canceled), its strand ends after that without a PR
        $child = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $late->id, 'parent_thread_id' => $strand->id]);
        UpdateWorkItem::run(actor($this->kira), $late->fresh(), ['state_id' => $this->states[$how === 'agent cancels' ? 'Cancelled' : 'Done']]);
        expect($this->github->merges)->toBe([]);
        $how === 'agent cancels' ? EndClosedThread::run($this->system, $child) : CompleteThread::run($this->system, $child, 'merged');
    } else {
        UpdateWorkItem::run(actor($this->mara), $late->fresh(), $how === 'closes' ? ['state_id' => $this->states['Done']] : ['parent_id' => null]);
    }
    expect(collect($this->github->merges)->pluck('number')->all())->toBe([100])
        ->and($strand->fresh()->status)->toBe(AgentThread::MERGED);
})->with(['closes', 'leaves', 'deleted', 'agent', 'agent cancels']);

it('counts a deleted child for its epic like a closed one: the agent wakes, an epic on review gets ready (WEBU-171)', function () {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $map = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => 'agent/epic', 'pr_number' => 100, 'pr_draft' => true]);
    // a child at work: its strand goes with it
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $form->id, 'parent_thread_id' => $strand->id]);

    // Mara deletes the form: the agent at the epic wakes with its key
    $key = $form->key;
    DeleteWorkItem::run(actor($this->mara), $form->fresh());
    expect(AgentRun::query()->where('work_item_id', $epic->id)->sole()->causes)->toBe([['kind' => 'epic', 'keys' => [$key]]]);

    // on review, she deletes the last open child: the epic gets ready
    AgentRun::query()->update(['status' => 'canceled', 'finished_at' => now()]);
    UpdateWorkItem::run(actor($this->mara), $epic->fresh(), ['state_id' => $this->states['In Review']]);
    expect($strand->fresh()->ready_requested_at)->toBeNull();
    DeleteWorkItem::run(actor($this->mara), $map->fresh());
    expect($strand->fresh()->ready_requested_at)->not->toBeNull();
});

it('opens the PR of the epic before it gets ready when its first merged child closed it on review', function () {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Review'], 'assignee_id' => $this->kira->id]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => 'agent/epic']);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Done']]);
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $form->id, 'parent_thread_id' => $strand->id,
        'status' => AgentThread::MERGED, 'pr_number' => 12]);

    // the PR is awaited: no pause for a missing PR; AdvanceEpic opens it and the epic gets ready
    expect(ReadyEpic::run($this->system, $strand))->toBe('waiting')
        ->and(AdvanceEpic::run($this->system, $strand->id))->toBe('ready')
        ->and($strand->fresh()->only(['pr_number', 'pr_draft']))->toBe(['pr_number' => 100, 'pr_draft' => true])
        ->and($this->github->ready)->toBe(['PR_fake100']);
});

it('waits on review for the last child and asks again when every child is closed but the epic stays at work', function () use ($claim, $finish) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    UpdateWorkItem::run(actor($this->mara), $epic, ['assignee_id' => $this->kira->id]);

    // Mara moves the epic to review while the session runs and her child is open: it waits, no unfinished
    $plan = $claim($this);
    UpdateWorkItem::run(actor($this->mara), $epic->fresh(), ['state_id' => $this->states['In Review']]);
    $finish($this, $plan);
    expect(AgentRun::query()->wokeBy('unfinished')->exists())->toBeFalse();

    // she closes her child: the agent wakes; it leaves the epic at work though every child is closed: unfinished
    UpdateWorkItem::run(actor($this->mara), $epic->fresh(), ['state_id' => $this->states['In Progress']]);
    UpdateWorkItem::run(actor($this->mara), $form->fresh(), ['state_id' => $this->states['Done']]);
    $finish($this, $claim($this));
    expect(AgentRun::query()->wokeBy('unfinished')->sole()->causes)->toBe([['kind' => 'unfinished', 'reason' => 'epic']]);
});

it('counts the green CI of the head of the epic PR once GitHub marks it ready without a new commit', function () use ($pr, $green) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Review'], 'assignee_id' => $this->kira->id]);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => AgentThread::branchFor($epic)]);
    $head = str_repeat('a', 40);

    // the draft PR with green CI: nothing counts while the epic is not ready
    $pr($this, $strand, 'opened', $head, 100, ['draft' => true, 'body' => "Fixes {$epic->key}"]);
    $green($this, $head, 3_000_100);
    $strand->fresh()->forceFill(['ready_requested_at' => now()])->save();
    expect(AgentRun::query()->where('type', 'review')->exists())->toBeFalse();

    // ready for review at the same head: its green CI counts now, the review of the whole epic starts
    $pr($this, $strand, 'ready_for_review', $head, 100, ['body' => "Fixes {$epic->key}"]);
    expect($strand->fresh()->pr_draft)->toBeFalse()
        ->and(AgentRun::query()->where('type', 'review')->sole()->head_sha)->toBe($head);
});

it('wakes the agent at an epic whose PR conflicts with its base once the epic gets ready (WEBU-183)', function (bool $draft) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Done']]);
    $head = str_repeat('a', 40);
    $strand = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => 'agent/epic', 'pr_number' => 100, 'pr_draft' => $draft, 'head_sha' => $head]);
    // main moved while the children ran: GitHub runs no CI for the PR any more
    $this->github->pulls[100] = ['head' => ['sha' => $head, 'ref' => 'agent/epic'], 'base' => ['ref' => 'main'], 'mergeable' => false, 'mergeable_state' => 'dirty'];

    UpdateWorkItem::run(actor($this->mara), $epic, ['state_id' => $this->states['In Review']]);

    expect($strand->fresh()->ready_requested_at)->not->toBeNull()
        ->and(AgentRun::query()->where('work_item_id', $epic->id)->sole()->causes)
        ->toBe([['kind' => 'pull_request', 'reason' => 'conflict', 'pr_number' => 100, 'head_sha' => $head]]);
})->with(['draft PR' => true, 'ready PR' => false]);
