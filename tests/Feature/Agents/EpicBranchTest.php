<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Agents\AdvanceEpic;
use App\Actions\Agents\EnsureEpicBranch;
use App\Actions\Agents\SweepAgentThreads;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\GitHub\GitHubUnavailable;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * WEBU-71, the edges of an epic on its own branch: what AdvanceEpic leaves alone, how its PR fails, how the branch of the
 * epic is made, and a bot that takes over an epic strand while a child of it is at work (spec Agenten 8).
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->github = FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->system = Actor::system(User::defaultBot(), 'test');
    $this->epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $this->strand = fn (array $more = []) => AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $this->epic->id,
        'repository_github_id' => 700_000_001, 'branch' => 'agent/epic', 'base_branch' => 'main', 'per_child' => true, ...$more]);
});

it('leaves a strand alone that is no open epic strand or is ready already', function () {
    expect(AdvanceEpic::run($this->system, 'nope'))->toBe('stale')
        ->and(AdvanceEpic::run($this->system, ($this->strand)(['per_child' => false])->id))->toBe('stale')
        ->and(AdvanceEpic::run($this->system, ($this->strand)(['status' => AgentThread::PAUSED])->id))->toBe('stale')
        ->and(AdvanceEpic::run($this->system, ($this->strand)(['ready_requested_at' => now()])->id))->toBe('stale');
});

it('locks the child that begins before its epic (A592)', function () {
    $child = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Todo']]);
    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_starts_with($query->sql, 'select * from `work_items`') && str_ends_with($query->sql, 'for update')) {
            $locked[] = $query->bindings[0];
        }
    });

    UpdateWorkItem::run(actor($this->mara), $child, ['assignee_id' => $this->kira->id]);
    expect(array_values(array_unique($locked)))->toBe([$child->id, $this->epic->id]);
});

it('waits while a child strand is open, also on review', function () {
    $this->epic->forceFill(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])->save();
    $strand = ($this->strand)();
    $child = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Done']]);
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $child->id, 'parent_thread_id' => $strand->id]);

    expect(AdvanceEpic::run($this->system, $strand->id))->toBe('waiting');
});

it('opens no epic PR without a repo link and retries a PR GitHub refused', function () {
    $child = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Done']]);
    $strand = ($this->strand)();
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $child->id, 'parent_thread_id' => $strand->id, 'status' => AgentThread::MERGED, 'pr_number' => 7]);
    Exceptions::fake();
    // without a PR the strand waits for the responsible person of the bot (Agenten 7.3), who may get the epic
    app(RoleAssignments::class)->setProjectRole(User::query()->findOrFail($this->kira->owner_id), $this->project, ProjectRole::Member);

    $reopen = function () use ($strand) {
        $strand->fresh()->forceFill(['status' => AgentThread::OPEN, 'pause_reason' => null, 'ready_requested_at' => null])->save();
        $this->epic->fresh()->forceFill(['assignee_id' => null])->save();
    };

    // GitHub says there is no difference (422) and the branch has no open PR: silent, and the sweep asks again only after an hour
    $this->github->nothingToCompare = true;
    AdvanceEpic::run($this->system, $strand->id);
    $reopen();
    AdvanceEpic::run($this->system, $strand->id);
    Exceptions::assertNothingReported();
    expect($strand->fresh()->pr_number)->toBeNull();
    $this->travel(AdvanceEpic::RETRY_HOURS * 60 + 1)->minutes();
    $this->github->nothingToCompare = false;
    $reopen();
    $this->github->refuse = ['/repos/*/*/pulls' => 500];
    AdvanceEpic::run($this->system, $strand->id);
    Exceptions::assertReported(RuntimeException::class);
    expect($strand->fresh()->pr_number)->toBeNull();

    // the repo unlinked: nothing to open
    $reopen();
    $this->project->repository()->delete();
    $this->github->refuse = [];
    AdvanceEpic::run($this->system, $strand->id);
    expect($this->github->openedPulls)->toBe([]);
});

it('lets the sweep take an epic on review with every child merged to its PR and ready', function () {
    $this->epic->forceFill(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])->save();
    $child = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Done']]);
    $strand = ($this->strand)();
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $child->id, 'parent_thread_id' => $strand->id, 'status' => AgentThread::MERGED, 'pr_number' => 7]);

    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($strand->fresh()->only(['status', 'pause_reason']))->toBe(['status' => AgentThread::OPEN, 'pause_reason' => null])
        ->and($strand->fresh()->pr_number)->not->toBeNull()
        ->and($strand->fresh()->ready_requested_at)->not->toBeNull();
});

it('takes the open PR of the branch of the epic that a person opened', function () {
    $child = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Done']]);
    $strand = ($this->strand)();
    AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $child->id, 'parent_thread_id' => $strand->id, 'status' => AgentThread::MERGED, 'pr_number' => 7]);
    $this->github->pulls[55] = ['head' => ['ref' => 'agent/epic', 'sha' => str_repeat('7', 40)]];

    AdvanceEpic::run($this->system, $strand->id);

    expect($strand->fresh()->pr_number)->toBe(55)->and($this->github->openedPulls)->toBe([]);
});

it('makes the branch of an epic once, from its base, and gives up without a base', function () {
    $strand = ($this->strand)();
    $child = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'parent_thread_id' => $strand->id]);

    expect(EnsureEpicBranch::run($this->system, AgentThread::factory()->create(['bot_id' => $this->kira->id])))->toBe('none')
        ->and(EnsureEpicBranch::run($this->system, $child))->toBe('made')
        ->and(EnsureEpicBranch::run($this->system, $child))->toBe('there')
        ->and($this->github->createdBranches)->toBe([['branch' => 'agent/epic', 'sha' => $this->github->branches['main']]]);

    // made meanwhile by another claim (422): fine; any other refusal goes to the claim
    unset($this->github->branches['agent/epic']);
    $this->github->refuse = ['/repos/*/*/git/refs' => 422];
    expect(EnsureEpicBranch::run($this->system, $child))->toBe('made');
    $this->github->refuse = ['/repos/*/*/git/refs' => 403];
    expect(fn () => EnsureEpicBranch::run($this->system, $child))->toThrow(GitHubUnavailable::class);
    $this->github->refuse = ['/repos/*/*/git/ref/heads/*' => 500];
    expect(fn () => EnsureEpicBranch::run($this->system, $child))->toThrow(GitHubUnavailable::class);

    $this->github->refuse = [];
    unset($this->github->branches['main']);
    expect(fn () => EnsureEpicBranch::run($this->system, $child))->toThrow(GitHubUnavailable::class, 'no base branch main');
});

it('gives an epic strand to the bot the epic is assigned to, who wakes at the epic and starts no child itself', function () {
    $rita = AgentWorld::agent([$this->project], [], 'Rita');
    $form = WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Todo']]);
    WorkItem::factory()->for($this->project)->childOf($this->epic)->create(['state_id' => $this->states['Todo']]);

    // a child assigned alone: its strand is at work on the branch of the epic
    UpdateWorkItem::run(actor($this->mara), $form, ['assignee_id' => $rita->id]);
    $strand = AgentThread::query()->where('work_item_id', $this->epic->id)->sole();
    expect($strand->bot_id)->toBe($rita->id);

    UpdateWorkItem::run(actor($this->mara), $this->epic->fresh(), ['assignee_id' => $this->kira->id]);
    expect($strand->fresh()->bot_id)->toBe($this->kira->id)->and(AgentRun::query()->count())->toBe(2)
        ->and(AgentRun::query()->where('work_item_id', $this->epic->id)->sole()->only(['thread_id', 'light']))->toBe(['thread_id' => $strand->id, 'light' => true]);
});
