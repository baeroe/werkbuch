<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\PauseThread;
use App\Actions\Manager\QueueManagerRound;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * Held strands go to the manager first (WEBU-257, spec Klaus 8.3): werkbuch notes why it held a strand for a person
 * (Hold); the token of a round starts it again for a passing or a GitHub reason, `unfinished` and `stuck`, through
 * „Erneut starten“ and „Weitermachen“; a brake, a cancel by a person and any other cause stay 409, as for every other bot.
 */

$queue = fn () => QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
$as = fn (AgentRun $round) => test()->withToken(AgentWorld::token($round));

// an item of Bob whose strand werkbuch held for his person (or a person stopped), with a failed run at the strand
$held = function (?Hold $cause, Pause $how = Pause::Person): array {
    $item = WorkItem::factory()->create(['project_id' => test()->project->id, 'assignee_id' => test()->bob->id, 'state_id' => test()->states['Todo']]);
    $thread = AgentThread::factory()->create(['bot_id' => test()->bob->id, 'work_item_id' => $item->id, 'repository_github_id' => 700_000_001, 'branch' => 'agent/WEB-1-form', 'pr_number' => 24]);
    $run = AgentWorld::run(test()->bob, $item, 'task', ['status' => RunStatus::Failed, 'finished_at' => now(), 'thread_id' => $thread->id]);
    PauseThread::run(Actor::system(User::defaultBot(), 'test'), $thread, $how, 'Angehalten.', cause: $cause);

    return [$item->refresh(), $thread->refresh(), $run];
};

beforeEach(function () {
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $this->bob = AgentWorld::agent([$this->project], [], 'Bob');
    app(RoleAssignments::class)->setProjectRole(User::query()->findOrFail($this->bob->owner_id), $this->project, ProjectRole::Member);
    $workflow = Workflow::query()->findOrFail($this->project->workflow_id);
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'], 'blocked' => null,
    ]])->save();
});

it('notes why a failed run held its strand: lost, or a transient last failure, is transient, anything else failed', function (array $run, string $cause) use ($held) {
    [$item, $thread] = $held(null, Pause::Stopped);
    $thread->forceFill(['status' => AgentThread::OPEN, 'pause_reason' => null])->save();
    $failed = AgentWorld::run($this->bob, $item, 'task', ['finished_at' => now(), 'thread_id' => $thread->id, ...$run]);

    HandleRunResult::run(Actor::system(User::defaultBot(), 'test'), $failed);

    expect($thread->fresh()->only(['status', 'pause_reason', 'pause_kind', 'pause_cause']))
        ->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'pause_kind' => 'person', 'pause_cause' => $cause]);
})->with([
    'lost twice' => [['status' => RunStatus::Lost], 'transient'],
    'failed transiently after its retries' => [['status' => RunStatus::Failed, 'retries' => Protocol::MAX_RETRIES, 'error_kind' => 'transient'], 'transient'],
    'failed for another reason after its retries' => [['status' => RunStatus::Failed, 'retries' => Protocol::MAX_RETRIES, 'error_kind' => 'permanent'], 'failed'],
    'failed without a kind after its retries' => [['status' => RunStatus::Failed, 'retries' => Protocol::MAX_RETRIES], 'failed'],
    'failed otherwise' => [['status' => RunStatus::Failed, 'retries' => 1], 'failed'],
    'timed out' => [['status' => RunStatus::TimedOut], 'failed'],
    'timed out after its retries' => [['status' => RunStatus::TimedOut, 'retries' => Protocol::MAX_RETRIES, 'error_kind' => 'transient'], 'failed'],
]);

it('lets the round start a held run again only for a cause it may lift', function (?Hold $cause, Pause $how, bool $lifts) use ($queue, $as, $held) {
    [$item, $thread, $run] = $held($cause, $how);

    $response = $as($queue())->postJson("/api/v1/runs/{$run->id}/retry");

    if ($lifts) {
        $response->assertCreated()->assertJsonPath('data.thread_id', $thread->id);
        expect($thread->fresh()->status)->toBe(AgentThread::OPEN)
            ->and($item->fresh()->only(['assignee_id', 'state_id']))->toBe(['assignee_id' => $this->bob->id, 'state_id' => $this->states['In Progress']]);
    } else {
        $response->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
        expect($thread->fresh()->status)->toBe(AgentThread::PAUSED)->and(AgentRun::query()->where('thread_id', $thread->id)->count())->toBe(1);
    }
})->with([
    'transient' => [Hold::Transient, Pause::Person, true],
    'github' => [Hold::GitHub, Pause::Person, true],
    'unfinished' => [Hold::Unfinished, Pause::Person, true],
    'stuck' => [Hold::Stuck, Pause::Person, true],
    'brake' => [Hold::Brake, Pause::Person, false],
    'failed' => [Hold::Failed, Pause::Person, false],
    'no push' => [Hold::NoPush, Pause::Person, false],
    'no pr' => [Hold::NoPr, Pause::Person, false],
    'held before the cause was noted' => [null, Pause::Person, false],
    'canceled by a person' => [null, Pause::Stopped, false],
]);

it('lets the round resume a held strand it may lift: back to the agent with what stopped it', function () use ($queue, $as, $held) {
    FakeGitHub::connected();
    FakeGitHub::link($this->project);
    [$item, $thread] = $held(Hold::Unfinished);
    expect($item->assignee_id)->toBe($this->bob->owner_id);

    $as($queue())->postJson("/api/v1/work-items/{$item->id}/agent/resume")->assertOk()->assertJsonPath('data.braked', false);

    $run = AgentRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
    expect($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and($item->fresh()->only(['assignee_id', 'state_id']))->toBe(['assignee_id' => $this->bob->id, 'state_id' => $this->states['In Progress']])
        ->and($run->context['findings'])->toStartWith(__('agents.findings.resume_held'));
});

it('refuses the round to resume a brake, an item a person took over, and people what waits for no connection', function () use ($queue, $as, $held) {
    FakeGitHub::connected();
    FakeGitHub::link($this->project);
    $round = $queue();

    [$braked, $brakedThread] = $held(Hold::Brake);
    $as($round)->postJson("/api/v1/work-items/{$braked->id}/agent/resume")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');

    // held for GitHub, then a person gave the item to someone else: that is the decision of a person
    [$taken, $takenThread, $run] = $held(Hold::GitHub);
    $taken->forceFill(['assignee_id' => memberOf($this->project, ProjectRole::Member)->id])->save();
    $as($round)->postJson("/api/v1/work-items/{$taken->id}/agent/resume")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    $as($round)->postJson("/api/v1/runs/{$run->id}/retry")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');

    // a person starts a held strand again at the run, „Weitermachen“ stays for GitHub disconnected
    [$own] = $held(Hold::Stuck);
    $this->actingAs(User::query()->findOrFail($this->bob->owner_id))->postJson("/api/v1/work-items/{$own->id}/agent/resume")
        ->assertConflict()->assertJsonPath('reason', 'thread_not_resumable');

    expect([$brakedThread->fresh()->status, $takenThread->fresh()->status])->toBe([AgentThread::PAUSED, AgentThread::PAUSED]);
});

it('refuses every other bot a held strand the manager may lift, and the round to assign or move it', function () use ($queue, $as, $held) {
    [$item, $thread, $run] = $held(Hold::Transient);

    // bots with a token of their own, switched on to wake agents or not
    foreach ([true, false] as $wakes) {
        $bot = User::factory()->bot(User::query()->findOrFail($this->bob->owner_id))->create(['wakes_agents' => $wakes]);
        app(RoleAssignments::class)->setProjectRole($bot, $this->project, ProjectRole::Member);
        app('auth')->forgetGuards();
        $this->withToken(apiToken($bot, ['read', 'write']))->postJson("/api/v1/runs/{$run->id}/retry")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    }

    // the round starts it again only at the run or the strand, never by assigning it or moving it on
    app('auth')->forgetGuards();
    $round = $queue();
    foreach ([['assignee_id' => $this->bob->id], ['state_id' => $this->states['In Progress']]] as $change) {
        $as($round)->patchJson("/api/v1/work-items/{$item->id}", $change)->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    }
    expect($thread->fresh()->status)->toBe(AgentThread::PAUSED);
});
