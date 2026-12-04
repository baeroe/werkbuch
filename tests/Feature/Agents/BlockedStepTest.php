<?php

use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\ReadyEpic;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Models\AgentConfig;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemRelation;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * Spec Agenten 7.2, the row `blocked`: the agent set its ticket to Pending itself and waits for a person; werkbuch does
 * nothing but post its final text (it never comments twice) and wakes it at once when a blocker closed during the
 * session (4.1 to 3). At a child of an epic by rule A the next child goes on and the epic is not ready while one waits.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'In Review', 'icon' => StateIcon::Circle, 'category' => StateCategory::Started, 'position' => 9]);
    $this->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['In Review'], 'correction' => $this->states['Backlog'], 'merged' => $this->states['Done'],
        'blocked' => $this->states['Pending'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => ($this->mara = User::factory()->admin()->create(['name' => 'Mara']))->id])->save();
});

/** The run of Kira at the item ends after it set the item to Pending itself. */
$finishBlocked = function ($test, AgentRun $run, array $result = ['summary' => 'No access to the production database.']) {
    AgentWorld::sets($run, $run->workItem, $test->states['Pending']);
    $run->forceFill(['status' => 'succeeded', 'started_at' => now()->subMinute(), 'finished_at' => now(), 'result' => $result])->save();

    return HandleRunResult::run(actor($test->kira), $run);
};

it('leaves an item the agent set to Pending where it is, with its final text as a comment', function () use ($finishBlocked) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();

    expect($finishBlocked($this, $run))->toBe('blocked');

    $comment = Comment::query()->where('work_item_id', $item->id)->sole();
    expect($item->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])
        ->and(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and($comment->body_text)->toBe('No access to the production database.')->and($comment->run_id)->toBe($run->id)
        ->and(AgentRun::query()->count())->toBe(1);
});

it('comments the full answer of a runner that sends it, beyond the summary of 2 000 characters (WEBU-89)', function () use ($finishBlocked) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $answer = str_repeat('Tried a lot. ', 400).'What I need: access to the staging database.';

    expect($finishBlocked($this, AgentRun::query()->sole(), ['summary' => mb_substr($answer, 0, 1999).'…', 'text' => $answer]))->toBe('blocked')
        ->and(Comment::query()->where('work_item_id', $item->id)->sole()->body_text)->toContain('What I need: access to the staging database.');
});

it('wakes the agent at once when the last blocker closed during its session (spec Agenten 4.1)', function () use ($finishBlocked) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $key = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();
    WorkItemRelation::factory()->blocks()->create(['source_id' => $key->id, 'target_id' => $item->id]);

    // the blocker is still open: the item waits
    $run->forceFill(['started_at' => now()->subMinute()])->save();
    expect($finishBlocked($this, $run))->toBe('blocked')->and(AgentRun::query()->count())->toBe(1);

    // Mara closed it before the agent set Pending: the agent wakes with `unblocked` (switched off, it waits)
    $again = AgentWorld::run($this->kira, $item, 'task', ['thread_id' => AgentThread::query()->sole()->id]);
    UpdateWorkItem::run(actor($this->mara), $key->fresh(), ['state_id' => $this->states['Done']]);
    AgentConfig::query()->where('bot_id', $this->kira->id)->update(['enabled' => false]);
    expect($finishBlocked($this, $again))->toBe('blocked');
    AgentConfig::query()->where('bot_id', $this->kira->id)->update(['enabled' => true]);
    expect($finishBlocked($this, $again))->toBe('unblocked')
        ->and(AgentRun::query()->wokeBy('unblocked')->sole()->causes)->toBe([['kind' => 'unblocked', 'keys' => [$key->key]]]);
});

it('goes on with the next child of an epic and does not make the epic ready while a child waits', function () use ($finishBlocked) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $first = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $second = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $thread = AgentWorld::ruleAEpic($this->kira, $epic);
    $first->forceFill(['assignee_id' => $this->kira->id])->save();

    expect($finishBlocked($this, AgentRun::query()->sole()))->toBe('next_child');
    expect($first->fresh()->state_id)->toBe($this->states['Pending'])->and($thread->fresh()->status)->toBe(AgentThread::OPEN)
        ->and(AgentRun::query()->where('work_item_id', $second->id)->count())->toBe(1);

    // the second ends fine: the epic still waits for the blocked child
    AgentRun::query()->where('work_item_id', $second->id)->update(['status' => 'succeeded']);
    $second->forceFill(['state_id' => $this->states['Todo']])->save();
    expect(ReadyEpic::run(actor($this->mara), $thread))->toBe('waiting');
});

it('keeps the epic from being ready also without the step blocked, while a child the agent did is with a person', function () {
    $workflow = Workflow::default();
    $workflow->forceFill(['agent_states' => [...$workflow->agentStates(), 'blocked' => null]])->save();
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $first = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $thread = AgentWorld::ruleAEpic($this->kira, $epic);

    // the agent gives the child to Mara with a comment and ends (spec Agenten 5.3, a workflow without `blocked`)
    $run = AgentRun::query()->sole();
    $first->forceFill(['assignee_id' => $this->mara->id])->save();
    $run->forceFill(['status' => 'succeeded', 'finished_at' => now()])->save();
    HandleRunResult::run(actor($this->kira), $run);

    expect($first->fresh()->state_id)->toBe($this->states['Todo'])
        ->and(ReadyEpic::run(actor($this->mara), $thread))->toBe('waiting');
});
