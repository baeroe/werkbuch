<?php

use App\Actions\Agents\HandleAgentPullRequest;
use App\Actions\Agents\HandleRunResult;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * Spec Agenten 7.3: what werkbuch does when a run fails for good, runs out of time or is lost, when a person cancels a
 * run, when a PR is closed without a merge, and what „Erneut starten“ undoes. The strand holds with `needs_person` (7.4).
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
        'working' => $this->states['In Progress'], 'review' => $this->states['In Review'], 'merged' => $this->states['Done'],
        'blocked' => $this->states['Pending'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => ($this->mara = User::factory()->admin()->create(['name' => 'Mara']))->id])->save();
});

/** Mara gives a new item to Kira; Kira set it to In Progress. Answers the run of the strand. */
$begun = function ($test): AgentRun {
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $test->kira->id]);
    $item->fresh()->forceFill(['state_id' => $test->states['In Progress']])->save();

    return AgentRun::query()->sole();
};

$where = fn (AgentRun $run) => [$run->workItem->fresh()->state_id, $run->workItem->fresh()->assignee_id, AgentThread::query()->sole()->pause_reason];

it('holds the strand for the responsible person when a run fails for good, runs out of time or is lost', function (RunStatus $status, string $error) use ($begun, $where) {
    $run = $begun($this);
    $run->forceFill(['status' => $status, 'error' => $error, 'finished_at' => now()])->save();

    expect(HandleRunResult::run(actor($this->kira), $run))->toBe('failed')
        ->and($where($run))->toBe([$this->states['Pending'], $this->mara->id, 'needs_person'])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::PAUSED)
        ->and(Comment::query()->where('work_item_id', $run->work_item_id)->sole()->body_text)->toContain($error)
        ->and(AgentRun::query()->count())->toBe(1);
})->with([
    'failed' => [RunStatus::Failed, 'claude: not logged in'],
    'timed out' => [RunStatus::TimedOut, 'timed_out'],
    'lost' => [RunStatus::Lost, 'lost'],
]);

it('only comments when a run without a strand fails', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);
    $run = AgentWorld::run($this->kira, $item, 'comment', ['status' => RunStatus::Failed, 'error' => 'claude: overloaded', 'finished_at' => now()]);

    expect(HandleRunResult::run(actor($this->kira), $run))->toBe('failed')
        ->and($item->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id])
        ->and(Comment::query()->where('work_item_id', $item->id)->sole()->body_text)->toContain('claude: overloaded');
});

it('sets the item to Pending with the agent when a person cancels its run, and starting it again goes on', function () use ($begun, $where) {
    $run = $begun($this);
    $this->actingAs($this->mara);

    $this->postJson("/api/v1/runs/{$run->id}/cancel")->assertOk();
    expect($where($run))->toBe([$this->states['Pending'], $this->kira->id, 'needs_person'])
        ->and(Comment::query()->where('work_item_id', $run->work_item_id)->count())->toBe(0);

    // „Erneut starten“: the strand goes on, the item is at work again with the agent
    $retry = $this->postJson("/api/v1/runs/{$run->id}/retry")->assertCreated()->json('data.id');
    expect($where($run))->toBe([$this->states['In Progress'], $this->kira->id, null])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::OPEN)
        ->and(AgentRun::query()->findOrFail($retry)->thread_id)->toBe($run->thread_id);
});

it('gives the item back to the bot when a person starts a failed run again: a review to In Review, work to In Progress', function () use ($begun, $where) {
    $run = $begun($this);
    $review = AgentWorld::run($this->kira, $run->workItem, 'review', ['thread_id' => $run->thread_id, 'status' => RunStatus::Failed, 'error' => 'claude: overloaded', 'finished_at' => now()]);
    $run->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    HandleRunResult::run(actor($this->kira), $review);
    expect($where($run))->toBe([$this->states['Pending'], $this->mara->id, 'needs_person']);

    $this->actingAs($this->mara);
    $this->postJson("/api/v1/runs/{$review->id}/retry")->assertCreated();
    expect($where($run))->toBe([$this->states['In Review'], $this->kira->id, null]);

    // a run whose strand holds for no person (it went on meanwhile) starts again without moving the item
    $this->postJson("/api/v1/runs/{$review->id}/retry")->assertCreated();
    expect($where($run))->toBe([$this->states['In Review'], $this->kira->id, null]);
});

it('ends the strand of a PR closed without a merge and sets the item to Pending with the agent', function () use ($begun) {
    $run = $begun($this);
    $thread = AgentThread::query()->sole();
    $thread->forceFill(['pr_number' => 12, 'repository_github_id' => 700_000_001, 'branch' => 'agent/x'])->save();

    expect(HandleAgentPullRequest::run(actor($this->kira), FakeGitHub::pullRequest('closed', 12, ['state' => 'closed', 'head' => ['ref' => 'agent/x', 'sha' => str_repeat('a', 40)]])))->toBe('closed')
        ->and($thread->fresh()->status)->toBe(AgentThread::CLOSED)
        ->and($run->workItem->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])
        ->and(Comment::query()->where('work_item_id', $run->work_item_id)->sole()->body_text)->toContain('#12');
});

it('wakes the agent once with unfinished when a session ends without a state, then sets the item to Pending with its person (spec Agenten 7.2, 15)', function () use ($begun, $where) {
    $run = $begun($this);
    $run->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();

    expect(HandleRunResult::run(actor($this->kira), $run))->toBe('unfinished');
    $again = AgentRun::query()->wokeBy('unfinished')->sole();
    expect($again->causes)->toBe([['kind' => 'unfinished', 'reason' => 'open']])
        ->and($run->workItem->fresh()->state_id)->toBe($this->states['In Progress']);

    $again->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    expect(HandleRunResult::run(actor($this->kira), $again))->toBe('needs_person')
        ->and($where($run))->toBe([$this->states['Pending'], $this->mara->id, 'needs_person'])
        ->and(AgentRun::query()->count())->toBe(2);
});
