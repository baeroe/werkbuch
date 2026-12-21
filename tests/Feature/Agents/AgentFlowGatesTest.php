<?php

use App\Access\ProjectRole;
use App\Actions\Agents\ApproveAndMerge;
use App\Actions\Agents\GiveUpOnThread;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\MergeThread;
use App\Actions\Agents\PauseThread;
use App\Actions\Agents\PostReviewVerdict;
use App\Actions\Agents\SweepAgentThreads;
use App\Actions\Agents\WakeAgent;
use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunFlow;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Events\EventType;
use App\Events\Outbox;
use App\Jobs\MarkPullRequestReady;
use App\Jobs\MergeAgentPullRequest;
use App\Jobs\PostReviewVerdict as PostReviewVerdictJob;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Property;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemType;
use App\Support\Actor;
use App\Support\OwnMerges;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * The gates of the flow of the agents (review of PR #75): CI and review decide nothing while a run that changes code is
 * at work, a head counts green only from check runs (or from GitHub's word that there are none), an epic is reviewed
 * once it is ready, a person's PR that moved on gets no approve, the guard holds every merge, a merge whose answer got
 * lost finishes, and what a person does to an item of an agent ends what the agent does there.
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
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->system = Actor::system(User::defaultBot(), 'test');
});

$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

$assign = fn (TestCase $test, WorkItem $item, User $to) => UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $to->id]);

$pr = function (TestCase $test, string $action, string $sha, array $more = [], int $number = 12): void {
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'title' => 'Change things', 'body' => 'Fixes',
        'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch], ...$more,
    ]))->assertStatus(202);
    $test->github->pulls[$number] = ['head' => ['sha' => $sha, 'ref' => $thread->branch], 'draft' => $more['draft'] ?? false];
};

$ci = fn (TestCase $test, string $sha, string $conclusion, int $id = 3_000_001, string $name = 'tests') => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', $conclusion, $id, $name))->assertStatus(202);

/** A check run as GET /commits/{sha}/check-runs lists it. */
$listed = fn (string $sha, string $status, ?string $conclusion = null, int $id = 3_000_009, string $name = 'lint') => FakeGitHub::checkRun($sha, $status, $conclusion, $id, $name)['check_run'];

/** The heads of the runs of a step (`AgentWorld::step()`), oldest first. */
$heads = fn (string $step) => AgentRun::query()->orderBy('id')->get()->filter(fn (AgentRun $run) => AgentWorld::step($run) === $step)->pluck('head_sha')->values()->all();

it('decides nothing on the CI of a strand while its run that changes code is at work and looks at the head when it ends', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);

    // pushes in between: red and green CI start neither a correction nor a review
    $pr($this, 'opened', $a);
    $ci($this, $a, 'failure');
    $pr($this, 'synchronize', $b);
    $ci($this, $b, 'success', 3_000_002);
    expect($heads('correction'))->toBe([])->and($heads('review'))->toBe([])->and($item->fresh()->state_id)->toBe($this->states['In Progress']);

    // the end of the task looks at its head: green, a review
    $finish($this, $task, ['commit' => $b]);
    expect($heads('review'))->toBe([$b])->and($heads('correction'))->toBe([]);

    // a person asks the agent while the review runs: its approve merges nothing while the run of the strand waits
    $review = $claim($this);
    AddComment::run(actor($this->mara), $item->fresh(), ['body' => "@{$this->kira->handle} use the office number."]);
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    // held: no approve at the PR, the links keep no verdict, the item says why (A610)
    expect(collect($this->github->comments)->contains(fn (array $comment) => str_contains($comment['body'], "werkbuch-run:{$review['id']}")))->toBeFalse()
        ->and(WorkItemLink::query()->sole()->review)->toBeNull()
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('approved while work on the strand runs')
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->run_id)->toBe($review['id']);
    expect($this->github->merges)->toBe([])->and($heads('comment'))->toHaveCount(1)
        ->and(ApproveAndMerge::run($this->system, AgentThread::query()->sole()))->toBeFalse()
        ->and(WakeAgent::pullRequest($this->system, AgentThread::query()->sole(), 'ci', 'red', str_repeat('c', 40)))->not->toBeNull()
        ->and(AgentThread::query()->sole()->only(['review_sha', 'review_verdict']))->toBe(['review_sha' => null, 'review_verdict' => null]);

    // the correction ends without a commit (A606) and without a state that says how it goes on: the approve of before
    // merges nothing, the agent is woken once more (spec Agenten 7.2), its final text answers Mara
    $correction = $claim($this);
    expect(AgentRun::query()->findOrFail($correction['id'])->wokeBy('pull_request', 'ci'))->toBeTrue()->and(AgentRun::query()->findOrFail($correction['id'])->flow->startHead)->toBe($b);
    $finish($this, $correction, ['summary' => 'Nothing to change here.', 'text' => 'Nothing to change here.']);
    $thread = AgentThread::query()->sole();
    expect($this->github->merges)->toBe([])->and($thread->merge_sha)->toBeNull()->and($thread->status)->toBe('open')
        ->and($item->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id])
        ->and(Comment::query()->where('work_item_id', $item->id)->where('run_id', $correction['id'])->exists())->toBeTrue()
        ->and(AgentRun::query()->where('status', 'queued')->sole()->causes)->toBe([['kind' => 'unfinished', 'reason' => 'open']])
        ->and($heads('review'))->toBe([$b]);
});

it('takes no findings of CI or review while a run of the strand that changes code runs, and starts nothing for a run stopped by hand', function () use ($claim, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $thread = AgentThread::query()->sole();
    expect(WakeAgent::pullRequest($this->system, $thread, 'ci', 'red', str_repeat('a', 40)))->toBeNull()
        ->and(WakeAgent::pullRequest($this->system, $thread, 'review', 'Important: no test', str_repeat('a', 40)))->toBeNull()
        ->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->count())->toBe(0);

    // a run someone stops by hand: nothing starts again
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    expect(HandleRunResult::run($this->system, AgentRun::query()->findOrFail($task['id'])))->toBe('nothing')->and(AgentRun::query()->count())->toBe(1);
});

it('reads the check runs GitHub had of a head before the PR had it', function () use ($claim, $finish, $assign, $pr, $ci, $listed) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    // the CI of the next commit comes first: no PR has that head yet, the delivery finds nothing
    $ci($this, $b, 'failure');
    expect(WorkItemLink::query()->sole()->checks)->toHaveCount(0);

    $this->github->checkRuns[$b] = [$listed($b, 'completed', 'failure', 3_000_001, 'tests')];
    $pr($this, 'synchronize', $b);
    $correction = AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->sole();
    expect($this->github->checkRunCalls)->toContain($b)
        ->and($correction->head_sha)->toBe($b)->and($correction->context['findings'])->toContain('tests: failure')
        ->and(WorkItemLink::query()->sole()->ci())->toBe('failure');
});

it('counts a head without check runs green only once GitHub says it has none after the commit settled', function () use ($claim, $finish, $assign, $pr, $heads, $listed) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    // asked at once GitHub has none yet: not green
    expect(WorkItemLink::query()->sole()->checks_loaded_sha)->toBe($a)->and(SweepAgentThreads::run($this->system))->toBe(0)->and($heads('review'))->toBe([]);

    // two minutes later a check still runs: the sweep asks, the CI is pending
    $this->travel(3)->minutes();
    $this->github->checkRuns[$a] = [$listed($a, 'in_progress')];
    expect(SweepAgentThreads::run($this->system))->toBe(1)->and($heads('review'))->toBe([])
        ->and(SweepAgentThreads::run($this->system))->toBe(0);

    // another commit GitHub has no check of after it settled: green, a review
    $b = str_repeat('b', 40);
    $pr($this, 'synchronize', $b);
    $this->travel(3)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)->and($heads('review'))->toBe([$b])
        ->and(collect($this->github->checkRunCalls)->filter(fn (string $sha) => $sha === $b))->toHaveCount(2);
});

it('never merges on a CI that GitHub does not have green, whatever reached werkbuch', function () use ($claim, $finish, $assign, $pr, $ci, $listed, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');

    // GitHub has a red check werkbuch never heard of
    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests'), $listed($a, 'completed', 'failure')];
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect($this->github->merges)->toBe([])->and(AgentThread::query()->sole()->merge_sha)->toBeNull()
        ->and($heads('correction'))->toBe([$a])->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->sole()->context['findings'])->toContain('lint: failure');
});

/**
 * The strand of an approved PR whose CI reached werkbuch green while GitHub still lists its check as running (WEBU-184),
 * or lists an older attempt of it as red that the stored green one hides (WEBU-190); answers the head.
 */
$stuck = function (TestCase $test, string $status = 'in_progress', ?string $conclusion = null, int $delivered = 3_000_001) use ($claim, $finish, $assign, $pr, $ci, $listed): string {
    Queue::fake([MergeAgentPullRequest::class]);
    $test->kira->forceFill(['owner_id' => $test->mara->id])->save();
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($test, $item, $test->kira);
    $task = $claim($test);
    $pr($test, 'opened', $a);
    $finish($test, $task, ['commit' => $a]);
    $ci($test, $a, 'success', $delivered);
    $test->github->checkRuns[$a] = [$listed($a, $status, $conclusion, 3_000_001, 'tests')];
    $finish($test, $claim($test), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    Queue::assertPushed(MergeAgentPullRequest::class, 1);

    return $a;
};

/** An attempt of the merge job, the `$attempt`th of its tries. */
$attempt = function (string $sha, int $attempt): MergeAgentPullRequest {
    $job = (new MergeAgentPullRequest(AgentThread::query()->sole()->id, $sha))->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    $job->handle();

    return $job;
};

it('tries the merge of a head GitHub has no green CI for with pauses and then holds the strand for a person, instead of deciding it again and again', function () use ($stuck, $attempt) {
    Log::spy();
    $a = $stuck($this);
    $thread = AgentThread::query()->sole();
    $before = count(Http::recorded());

    foreach (range(1, 9) as $n) {
        $attempt($a, $n)->assertReleased(MergeAgentPullRequest::CI_DELAY);
    }
    expect(AgentThread::query()->sole()->merge_sha)->toBe($a);
    $attempt($a, 10)->assertNotReleased();

    // one job for the head, no merge, and the strand waits for Mara with the reason
    Queue::assertPushed(MergeAgentPullRequest::class, 1);
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    expect($this->github->merges)->toBe([])
        ->and($thread->fresh()->only(['merge_sha', 'status', 'pause_reason']))->toBe(['merge_sha' => null, 'status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($item->assignee_id)->toBe($this->mara->id)
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('#12')->toContain('aaaaaaa')
        ->and(count(Http::recorded()) - $before)->toBeLessThanOrEqual(50);
    Log::shouldHaveReceived('info')->with("Strand {$thread->id}: no merge at {$a} (ci_pending).")->times(10);
});

it('tries the merge of a head GitHub has red or cancelled while werkbuch keeps it green with pauses, then holds the strand for a person', function (string $conclusion) use ($stuck, $attempt) {
    $a = $stuck($this, 'completed', $conclusion, 3_000_005);
    $thread = AgentThread::query()->sole();

    foreach (range(1, 9) as $n) {
        $attempt($a, $n)->assertReleased(MergeAgentPullRequest::CI_DELAY);
    }
    expect($thread->fresh()->merge_sha)->toBe($a)->and(WorkItemLink::query()->sole()->ci())->toBe('success');
    $attempt($a, 10)->assertNotReleased();

    // no new decision and no correction for the head, no merge; the comment says GitHub has it red
    Queue::assertPushed(MergeAgentPullRequest::class, 1);
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    expect($this->github->merges)->toBe([])->and(AgentRun::query()->count())->toBe(2)
        ->and($thread->fresh()->only(['merge_sha', 'status', 'pause_reason']))->toBe(['merge_sha' => null, 'status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($item->assignee_id)->toBe($this->mara->id)
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toBe(__("agents.comment.gave_up.ci_{$conclusion}", ['pr' => '#12', 'sha' => 'aaaaaaa']));
})->with(['failure', 'cancelled']);

it('merges once GitHub has the CI green within the attempts', function () use ($stuck, $attempt, $listed) {
    $a = $stuck($this);
    $attempt($a, 1)->assertReleased(MergeAgentPullRequest::CI_DELAY);

    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests')];
    $attempt($a, 2)->assertNotReleased();
    expect($this->github->merges)->toHaveCount(1)->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED);
});

it('reviews and merges the PR of an epic only once werkbuch made it ready, also when the agent opened it as no draft', function () use ($pr, $ci, $heads) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $child = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $epic->id, 'per_child' => true,
        'repository_github_id' => 700_000_001, 'base_branch' => 'main', 'branch' => AgentThread::branchFor($epic)]);

    // the agent opened the PR of the epic as no draft: its green CI counts for nothing while the epic plans
    $pr($this, 'opened', $a);
    $ci($this, $a, 'success');
    expect($heads('review'))->toBe([])->and($thread->fresh()->ready_requested_at)->toBeNull();

    // Mara moves the epic to review: it waits for its child; the child closes: ready (a PR that is no draft is not
    // marked ready on GitHub), its green CI counts now
    UpdateWorkItem::run(actor($this->mara), $epic->fresh(), ['state_id' => $this->states['Pending']]);
    expect($thread->fresh()->ready_requested_at)->toBeNull();
    UpdateWorkItem::run(actor($this->mara), $child, ['state_id' => $this->states['Done']]);
    expect($thread->fresh()->ready_requested_at)->not->toBeNull()->and($this->github->ready)->toBe([])
        ->and($heads('review'))->toBe([$a]);
});

it('gives the PR of a person no approve of a commit it left, and cancels its review when it moves on', function () use ($claim, $ci) {
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $reviewer->id]);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$one, $two] = [str_repeat('7', 40), str_repeat('8', 40)];

    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $one]]))->assertStatus(202);
    $ci($this, $one, 'success');
    $review = AgentRun::query()->findOrFail($claim($this)['id']);

    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('synchronize', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $two], 'updated_at' => '2026-11-24T09:10:00Z']))->assertStatus(202);
    expect($review->fresh()->status)->toBe(RunStatus::Canceling);

    // its approve, should it still come: nothing at the PR, the links keep what they had
    $review->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now(), 'result' => ['verdict' => 'approve', 'text' => 'Verdict: approve']])->save();
    expect(HandleRunResult::run($this->system, $review))->toBe('stale')
        ->and(PostReviewVerdict::run($this->system, $review->id))->toBe('stale')
        ->and($this->github->reviews)->toBe([])
        ->and(WorkItemLink::query()->sole()->review)->toBeNull();
});

it('cancels the reviews of a PR of a person that is merged or closed, and only of it, not for a late close nor for the link of another project (WEBU-212)', function () use ($claim, $ci) {
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $reviewer->id]);
    $reviews = [];
    foreach ([57 => '7', 58 => '8', 59 => '9'] as $number => $digit) {
        $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
        FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', $number, ['body' => "Fixes {$item->key}", 'head' => ['ref' => "fix/{$number}", 'sha' => str_repeat($digit, 40)]]))->assertStatus(202);
        $ci($this, str_repeat($digit, 40), 'success', 3_000_000 + $number);
        $reviews[$number] = AgentRun::query()->where('pr_number', $number)->sole();
    }
    // the review of #57 runs, the others wait
    expect($claim($this)['id'])->toBe($reviews[57]->id);

    $closed = fn (int $number, bool $merged, string $at = '2026-11-24T09:10:00Z') => FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('closed', $number, [
        'body' => 'Fixes', 'head' => ['ref' => "fix/{$number}", 'sha' => $reviews[$number]->head_sha], 'state' => 'closed', 'merged' => $merged,
        'merged_at' => $merged ? $at : null, 'closed_at' => $at, 'updated_at' => $at,
    ]))->assertStatus(202);
    // #57 was linked to an item of a project the repo belonged to before: that link stays open, it counts nothing here
    WorkItemLink::factory()->create(['number' => 57, 'head_sha' => $reviews[57]->head_sha]);
    $closed(57, true);
    $closed(58, false);
    // #59 was closed and opened again before: the close comes late (GitHub sends out of order, and again), its PR stays open
    $closed(59, false, '2026-11-24T08:59:00Z');

    expect($reviews[57]->fresh()->status)->toBe(RunStatus::Canceling)
        ->and($reviews[58]->fresh()->status)->toBe(RunStatus::Canceled)
        ->and($reviews[59]->fresh()->status)->toBe(RunStatus::Queued)
        ->and($claim($this)['id'])->toBe($reviews[59]->id);
});

it('starts no review of a PR of a person again once it is merged, and cancels one that waits for it instead of handing it out (WEBU-213)', function () use ($claim, $ci) {
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $reviewer->id]);
    $reviews = [];
    foreach ([61 => 'a', 62 => 'b'] as $number => $digit) {
        $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
        FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', $number, ['body' => "Fixes {$item->key}", 'head' => ['ref' => "fix/{$number}", 'sha' => str_repeat($digit, 40)]]))->assertStatus(202);
        $ci($this, str_repeat($digit, 40), 'success', 3_000_000 + $number);
        $reviews[$number] = AgentRun::query()->where('pr_number', $number)->sole();
    }

    // #61 is merged: its review cancels, and „Erneut starten“ says why instead of queueing it again
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('closed', 61, [
        'body' => 'Fixes', 'head' => ['ref' => 'fix/61', 'sha' => $reviews[61]->head_sha], 'state' => 'closed', 'merged' => true,
        'merged_at' => '2026-11-24T09:10:00Z', 'closed_at' => '2026-11-24T09:10:00Z', 'updated_at' => '2026-11-24T09:10:00Z',
    ]))->assertStatus(202);
    $this->actingAs($this->mara)->postJson("/api/v1/runs/{$reviews[61]->id}/retry")->assertConflict()->assertJsonPath('reason', 'run_pull_request_closed')
        ->assertJsonPath('detail', __('problem.reason.run_pull_request_closed'));
    expect(AgentRun::query()->where('pr_number', 61)->sole()->status)->toBe(RunStatus::Canceled);

    // #62 closed while its delivery has not cancelled the review yet: the runner gets no review of it
    WorkItemLink::query()->where('number', 62)->update(['state' => WorkItemLink::CLOSED]);
    expect($claim($this))->toBeNull()
        ->and($reviews[62]->fresh()->status)->toBe(RunStatus::Canceled);
});

it('posts the verdict of a review once, also when the answer of GitHub got lost', function () {
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'repository_github_id' => 700_000_001, 'pr_number' => 12]);
    $run = AgentRun::factory()->step('review')->create([
        'bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'thread_id' => $thread->id, 'work_item_id' => $thread->work_item_id,
        'status' => RunStatus::Succeeded, 'finished_at' => now(), 'head_sha' => str_repeat('a', 40), 'repository_github_id' => 700_000_001, 'pr_number' => 12,
        'result' => ['verdict' => 'approve', 'text' => 'Fine.'],
    ]);

    expect(PostReviewVerdict::run($this->system, $run->id))->toBe('comment')
        ->and(PostReviewVerdict::run($this->system, $run->id, true))->toBe('posted')
        ->and($this->github->comments)->toHaveCount(1)->and($this->github->comments[0]['body'])->toContain(PostReviewVerdict::mark($run));

    // the job looks only on a later try
    $job = (new PostReviewVerdictJob($run->id))->withFakeQueueInteractions();
    $job->handle();
    expect($this->github->comments)->toHaveCount(2);
});

it('keeps the model of a label and the guidance of a type that a body leaves out, and clears them with null', function () {
    $this->actingAs($this->mara);
    $label = Label::factory()->create(['agent_model' => 'claude:haiku']);
    $this->putJson("/api/v1/labels/{$label->id}", ['name' => 'Copy', 'color' => 'moss'])->assertOk()->assertJsonPath('data.agent_model', 'claude:haiku');
    $this->putJson("/api/v1/labels/{$label->id}", ['name' => 'Copy', 'color' => 'moss', 'agent_model' => null])->assertOk()->assertJsonPath('data.agent_model', null);

    $type = WorkItemType::query()->where('name', 'Bug')->sole();
    $type->update(['agent_guidance' => 'Start with a failing test.']);
    $body = ['name' => 'Bug', 'icon' => $type->icon, 'tone' => $type->tone->value, 'is_epic' => false, 'properties' => []];
    $this->putJson("/api/v1/work-item-types/{$type->id}", $body)->assertOk()->assertJsonPath('data.agent_guidance', 'Start with a failing test.');
    $this->putJson("/api/v1/work-item-types/{$type->id}", [...$body, 'agent_guidance' => null])->assertOk()->assertJsonPath('data.agent_guidance', null);
});

it('merges nothing while the guard holds the project and keeps a strand assigned again paused for it', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');
    $review = $claim($this);

    // the guard holds the project when the approve comes
    ProjectRepository::query()->sole()->forceFill(['guard_detected_at' => now(), 'guard_sha' => str_repeat('6', 40), 'guard_branch' => 'main'])->save();
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    $thread = AgentThread::query()->sole();
    expect($this->github->merges)->toBe([])->and($thread->merge_sha)->toBeNull()
        ->and(MergeThread::run($this->system, $thread->id, 'x'))->toBe('stale');
    $thread->forceFill(['merge_sha' => $a])->save();
    expect(MergeThread::run($this->system, $thread->id, $a))->toBe('guarded')->and($thread->fresh()->merge_sha)->toBeNull();

    // a strand at its brake assigned again stays paused for the guard; its correction waits and runs after the confirmation
    $thread->forceFill(['status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person', 'corrections' => 3])->save();
    $assign($this, $item->fresh(), $this->mara);
    $assign($this, $item->fresh(), $this->kira);
    expect($thread->fresh()->only(['status', 'pause_reason', 'corrections']))->toBe(['status' => 'paused', 'pause_reason' => 'guard', 'corrections' => 0])
        ->and(AgentRun::query()->wokeBy('assigned')->latest('id')->first()->status)->toBe(RunStatus::Waiting)
        ->and($claim($this))->toBeNull();

    $this->actingAs($this->mara)->postJson('/api/v1/projects/WEBU/repository/confirm-guard')->assertOk();
    expect($thread->fresh()->status)->toBe('open')->and(AgentWorld::step(AgentRun::query()->findOrFail($claim($this)['id'])))->toBe('task');
});

it('finishes a merge whose answer got lost and settles it as werkbuch’s own', function () {
    $sha = str_repeat('a', 40);
    $merge = str_repeat('f', 40);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'repository_github_id' => 700_000_001, 'pr_number' => 12, 'head_sha' => $sha, 'merge_sha' => $sha, 'branch' => 'agent/x']);
    $repository = ProjectRepository::query()->sole();

    // the first attempt asked GitHub and never heard back; GitHub merged
    OwnMerges::expect($repository->repository_id, 12);
    $this->github->pulls[12] = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => $merge, 'head' => ['sha' => $sha]];
    expect(MergeThread::run($this->system, $thread->id, $sha))->toBe('merged')
        ->and($thread->fresh()->status)->toBe(AgentThread::MERGED)->and($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and($this->github->merges)->toBe([])->and($this->github->deletedBranches)->toBe(['agent/x'])
        ->and(OwnMerges::explain($repository->repository_id, $merge))->toBe(OwnMerges::OWN);

    // the push of that merge: werkbuch's own, the guard stays quiet
    FakeGitHub::deliver($this, 'push', FakeGitHub::push($merge))->assertStatus(202);
    expect($repository->fresh()->guard_detected_at)->toBeNull();

    // GitHub told of the merge first (the strand merged already): the next attempt still settles it
    $other = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'repository_github_id' => 700_000_001,
        'pr_number' => 13, 'head_sha' => $sha, 'merge_sha' => $sha, 'status' => AgentThread::MERGED, 'branch' => 'agent/y']);
    OwnMerges::expect($repository->repository_id, 13);
    $this->github->pulls[13] = ['state' => 'closed', 'merged' => true, 'merge_commit_sha' => str_repeat('e', 40), 'head' => ['sha' => $sha]];
    expect(MergeThread::run($this->system, $other->id, $sha))->toBe('merged')
        ->and(OwnMerges::explain($repository->repository_id, str_repeat('e', 40)))->toBe(OwnMerges::OWN);
    $this->github->pulls[13] = ['state' => 'closed', 'merged' => false, 'head' => ['sha' => $sha]];
    expect(MergeThread::run($this->system, $other->id, $sha))->toBe('moved');
});

it('settles a merge from the delivery that tells of it before the answer came', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    OwnMerges::expect(ProjectRepository::query()->sole()->repository_id, 12);

    $pr($this, 'closed', $a, ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-11-24T10:00:00Z', 'merge_commit_sha' => str_repeat('f', 40)]);
    expect(OwnMerges::explain(ProjectRepository::query()->sole()->repository_id, str_repeat('f', 40)))->toBe(OwnMerges::OWN)
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED);
});

it('gives up on a merge or a ready PR its job could not finish, and lets the next decide again', function () {
    $sha = str_repeat('a', 40);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'repository_github_id' => 700_000_001, 'pr_number' => 12, 'head_sha' => $sha, 'merge_sha' => $sha, 'ready_requested_at' => now()]);

    // GitHub refused the merge for good: the strand holds for the responsible person as after a failed run (spec Agenten 7.3)
    (new MergeAgentPullRequest($thread->id, $sha))->failed();
    expect($thread->fresh()->only(['merge_sha', 'status', 'pause_reason']))->toBe(['merge_sha' => null, 'status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(Comment::query()->where('work_item_id', $item->id)->sole()->body_text)->toContain('#12');

    $thread->fresh()->forceFill(['status' => AgentThread::OPEN, 'pause_reason' => null])->save(); // a person gave it back
    (new MarkPullRequestReady($thread->id))->failed();
    expect($thread->fresh()->ready_requested_at)->toBeNull()->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(2)
        ->and(GiveUpOnThread::run($this->system, $thread->id, 'ready'))->toBe('stale')
        ->and(GiveUpOnThread::run($this->system, $thread->id, 'merge', $sha))->toBe('stale')
        ->and(GiveUpOnThread::run($this->system, 'nope', 'merge', $sha))->toBe('stale')
        ->and((new MergeAgentPullRequest($thread->id, $sha))->middleware())->toHaveCount(1);
});

it('pauses the strand of an item a person cancels and leaves the item canceled when its PR is merged after all', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    UpdateWorkItem::run(actor($this->mara), $item->fresh(), ['state_id' => $this->states['Cancelled']]);
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    $pr($this, 'closed', $a, ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-11-24T10:00:00Z']);
    expect(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED)->and($item->fresh()->state_id)->toBe($this->states['Cancelled']);
});

it('holds the strand for a person when the review of an agent PR fails, and a run that ends after it moves nothing', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');
    $review = $claim($this);
    $this->postJson("/api/runner/runs/{$review['id']}/result", ['attempt' => 1, 'status' => 'failed', 'error' => 'claude: overloaded'], AgentWorld::headers($this->token))->assertOk();
    expect($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    // a correction that ends after that moves it nowhere: the strand holds
    $correction = AgentRun::factory()->step('correction')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => AgentThread::query()->sole()->id, 'status' => RunStatus::Succeeded, 'finished_at' => now()]);
    $item->fresh()->forceFill(['assignee_id' => $this->mara->id])->save();
    expect(HandleRunResult::run($this->system, $correction))->toBe('nothing')->and($item->fresh()->state_id)->toBe($this->states['Pending']);
});

it('answers only who may edit items', function () {
    $form = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);

    // a reader of the project asks the agent nothing (A603), who may edit items does
    $reader = memberOf($this->project, ProjectRole::Viewer, ['name' => 'Rita']);
    AddComment::run(actor($reader), $form, ['body' => "@{$this->kira->handle} why?"]);
    expect(AgentRun::query()->wokeBy('comment')->count())->toBe(0);
    AddComment::run(actor($this->mara), $form, ['body' => "@{$this->kira->handle} why?"]);
    expect(AgentRun::query()->wokeBy('comment')->count())->toBe(1);
});

it('consumes an event that comes twice once', function () {
    consumers();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    UpdateWorkItem::run(actor($this->mara), $item, ['assignee_id' => $this->kira->id]);
    $event = eventsOf(EventType::BotAssigned, $item)->sole();

    // the claim of the consumer: the second delivery of the event (a redispatch, a retry) does nothing
    expect(app(Outbox::class)->consume($event->id, AgentConsumer::class))->toBeTrue()
        ->and(app(Outbox::class)->consume($event->id, AgentConsumer::class))->toBeFalse()
        ->and(AgentRun::query()->count())->toBe(1);
});

it('keeps the findings of CI and a review that come while a correction runs and makes them a correction when it pushes nothing', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'failure');
    $correction = $claim($this);
    $thread = AgentThread::query()->sole();
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('correction')->and($thread->corrections)->toBe(1);

    // the review of the commit asks for changes and another check fails while the correction runs: kept, not dropped
    $review = AgentRun::factory()->step('review')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => $thread->id, 'head_sha' => $a, 'repository_github_id' => 700_000_001, 'pr_number' => 12,
        'status' => RunStatus::Succeeded, 'finished_at' => now(), 'result' => ['verdict' => 'changes', 'text' => 'Important: the form has no label.']]);
    expect(HandleRunResult::run($this->system, $review))->toBe('changes');
    $ci($this, $a, 'failure', 3_000_002, 'lint');
    $ci($this, $a, 'failure', 3_000_002, 'lint');
    expect(array_map(fn (array $entry) => [$entry['cause']['reason'], $entry['cause']['head_sha']], $thread->fresh()->pending_causes))->toBe([['review', $a], ['ci', $a]])
        ->and(substr_count((string) json_encode($thread->fresh()->pending_causes), 'lint: failure'))->toBe(1)
        ->and($heads('correction'))->toBe([$a]);

    // the correction pushes nothing: the kept findings make the next correction, the brake counts it
    $finish($this, $correction, []);
    $next = AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->latest('id')->firstOrFail();
    expect(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->count())->toBe(2)
        ->and($next->context['findings'])->toContain('Important: the form has no label.')->toContain('lint: failure')
        ->and($thread->fresh()->only(['corrections', 'pending_causes', 'status']))->toBe(['corrections' => 2, 'pending_causes' => null, 'status' => 'open'])
        ->and($item->fresh()->state_id)->toBe($this->states['In Progress']);

    // findings while the next correction runs, which pushes: dropped, the new commit is judged anew
    $run = $claim($this);
    $ci($this, $a, 'failure', 3_000_003, 'types');
    expect($thread->fresh()->pending_causes)->not->toBeNull();
    $finish($this, $run, ['commit' => $b]);
    expect($thread->fresh()->pending_causes)->toBeNull()->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->count())->toBe(2);
    $pr($this, 'synchronize', $b);
    $ci($this, $b, 'success', 3_000_004);
    expect($heads('review'))->toBe([$a, $b]);
});

it('drops findings a failed run of the strand leaves behind, and findings of another head', function () use ($claim, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $ci($this, $a, 'failure');
    $thread = AgentThread::query()->sole();
    // every cause waits at the strand while its run works (spec Agenten 4.2)
    expect($thread->fresh()->pending_causes[0]['cause']['head_sha'])->toBe($a)
        ->and(WakeAgent::pullRequest($this->system, $thread, 'ci', 'red at c', str_repeat('c', 40)))->toBeNull()
        ->and($thread->fresh()->pending_causes[1]['context'])->toMatchArray(['head_sha' => str_repeat('c', 40), 'findings' => 'red at c'])
        ->and(WakeAgent::pullRequest($this->system, $thread, 'comments', 'by hand', null))->toBeNull()
        ->and($thread->fresh()->pending_causes)->toHaveCount(3);

    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'failed', 'error' => 'crashed'], AgentWorld::headers($this->token))->assertOk();
    expect($thread->fresh()->pending_causes)->toBeNull();
});

it('reads workflow runs and commit statuses as CI: a waiting run is no green, a failed status is red', function () use ($claim, $finish, $assign, $pr, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    // a workflow waits for its concurrency group, without any check run: pending, no review
    $this->travel(3)->minutes();
    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'CI', 'status' => 'waiting', 'conclusion' => null, 'html_url' => 'https://github.com/feldwerk/website/actions/runs/91'], ['id' => 'x', 'name' => 'Malformed']];
    expect(SweepAgentThreads::run($this->system))->toBe(1)->and($heads('review'))->toBe([])
        ->and(WorkItemLink::query()->sole()->ci())->toBe('pending')
        ->and(WorkItemLink::query()->sole()->checks->pluck('kind')->all())->toBe(['workflow']);

    // no delivery tells when it ends: the sweep asks again; it passed, a commit status fails
    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'CI', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => null]];
    $this->github->statuses[$a] = [['id' => 501, 'context' => 'ci/jenkins', 'state' => 'error', 'target_url' => 'https://ci.example.com/501']];
    expect(SweepAgentThreads::run($this->system))->toBe(0);
    $this->travel(3)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->sole()->context['findings'])->toContain('ci/jenkins: failure (https://ci.example.com/501)')
        ->and(WorkItemLink::query()->sole()->checks->sortBy('kind')->pluck('kind')->values()->all())->toBe(['status', 'workflow']);
});

it('merges nothing while a workflow run waits or a commit status is pending, though the check runs are green', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');
    $this->github->statuses[$a] = [['id' => 502, 'context' => 'deploy/preview', 'state' => 'pending', 'target_url' => null]];

    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([])->and(AgentThread::query()->sole()->merge_sha)->toBeNull()
        ->and(WorkItemLink::query()->sole()->ci())->toBe('pending')
        ->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->count())->toBe(0);

    // the status passes: the approve of the commit merges
    $this->github->statuses[$a] = [['id' => 502, 'context' => 'deploy/preview', 'state' => 'success', 'target_url' => null]];
    expect(ApproveAndMerge::run($this->system, AgentThread::query()->sole()))->toBeFalse();
    $this->travel(3)->minutes();
    SweepAgentThreads::run($this->system);
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $a, 'method' => 'squash']]);
});

it('asks GitHub for a workflow run that keeps waiting with a growing pause, and goes on to review once it ended', function () use ($claim, $finish, $assign, $pr, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'Deploy', 'status' => 'waiting', 'conclusion' => null, 'html_url' => null]];

    // four hours of a run waiting for the approval of an environment: a few loads an hour, not one a minute (WEBU-185)
    $loads = [];
    foreach (range(1, 240) as $minute) {
        $this->travel(1)->minutes();
        if (SweepAgentThreads::run($this->system) > 0) {
            $loads[] = $minute;
        }
    }
    expect(array_slice($loads, 0, 5))->toBe([2, 4, 8, 16, 31])
        ->and(count($loads))->toBe(18)
        ->and(count(array_filter($loads, fn (int $minute) => $minute > 180)))->toBe(4)
        ->and($heads('review'))->toBe([]);

    // the run ends: the next load finds it, at most WAIT_MINUTES later, and the commit goes to review
    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'Deploy', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => null]];
    $minutes = 0;
    while ($heads('review') === [] && $minutes < SweepAgentThreads::WAIT_MINUTES) {
        $this->travel(1)->minutes();
        SweepAgentThreads::run($this->system);
        $minutes++;
    }
    expect($heads('review'))->toBe([$a])->and(WorkItemLink::query()->sole()->ci())->toBe('success');
});

it('sets no older head back from a delivery that comes late, and asks GitHub to merge a PR once', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $pr($this, 'synchronize', $b, ['updated_at' => '2026-11-24T09:10:00Z']);
    $pr($this, 'synchronize', $a, ['updated_at' => '2026-11-24T09:05:00Z']);
    expect(AgentThread::query()->sole()->head_sha)->toBe($b);
    $finish($this, $task, ['commit' => $b]);

    $repository = ProjectRepository::query()->sole()->repository_id;
    $first = OwnMerges::expect($repository, 12);
    $this->travel(1)->minutes();
    $again = OwnMerges::expect($repository, 12);
    expect($again->id)->toBe($first->id)->and($again->started_at->gt($first->started_at))->toBeTrue();
    OwnMerges::merged($again, str_repeat('f', 40));
    expect(OwnMerges::expect($repository, 12)->id)->not->toBe($first->id);
});

it('wakes the agent once more after a conflict run that reports the head it started on, even on a head no review judged (A814)', function () {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $sha = str_repeat('a', 40);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id, 'status' => AgentThread::OPEN,
        'repository_github_id' => 700_000_001, 'pr_number' => 12, 'head_sha' => $sha, 'branch' => 'agent/x']);
    // the door canceled the review of the head and makes one conflict per head: a recheck would hang in review
    $run = AgentRun::factory()->step('conflict')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => $thread->id, 'status' => RunStatus::Succeeded, 'finished_at' => now(), 'flow' => (new RunFlow)->withStartHead($sha), 'result' => ['commit' => $sha]]);

    expect(HandleRunResult::run($this->system, $run))->toBe('unfinished')
        ->and($thread->fresh()->only(['status', 'pushed_sha']))->toBe(['status' => 'open', 'pushed_sha' => null])
        ->and(AgentRun::query()->where('type', RunType::Review->value)->count())->toBe(0);

    // the item on review does not change that: the conflict stays one (the door makes one per head)
    $item->forceFill(['state_id' => $this->states['Pending']])->save();
    $again = $run->replicate(['id'])->fill(['causes' => [['kind' => 'pull_request', 'reason' => 'conflict', 'pr_number' => 12, 'head_sha' => $sha]]]);
    $again->save();
    expect(HandleRunResult::run($this->system, $again))->toBe('unfinished')
        ->and(AgentRun::query()->where('type', RunType::Review->value)->count())->toBe(0);
});

it('leaves a strand that a person paused meanwhile to her when a run of it ends without a commit', function () {
    $sha = str_repeat('a', 40);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED,
        'pause_reason' => 'needs_person', 'repository_github_id' => 700_000_001, 'pr_number' => 12, 'head_sha' => $sha, 'branch' => 'agent/x',
        'pending_causes' => [['cause' => ['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => 12, 'head_sha' => $sha], 'context' => ['head_sha' => $sha, 'source' => 'ci', 'findings' => 'red'], 'by' => 'werkbuch']]]);
    $run = AgentRun::factory()->step('correction')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => $thread->id, 'status' => RunStatus::Succeeded, 'finished_at' => now(), 'flow' => (new RunFlow)->withStartHead($sha), 'result' => []]);

    expect(HandleRunResult::run($this->system, $run))->toBe('nothing')
        ->and($thread->fresh()->only(['status', 'pause_reason', 'pending_causes']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'pending_causes' => null])
        ->and(AgentRun::query()->count())->toBe(1);
});

it('holds the strand for a person when a commit a run reported never reaches the PR (Agenten 7.3)', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b, $c] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'failure');

    // the correction reports a commit the PR never gets: the head waits for its webhook, the sweep looks after five minutes
    $finish($this, $claim($this), ['commit' => $b]);
    $thread = AgentThread::query()->sole();
    expect($thread->pushed_sha)->toBe($b)->and($item->fresh()->state_id)->toBe($this->states['Pending']);
    $this->travel(4)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0);
    $this->travel(2)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($thread->fresh()->only(['pushed_sha', 'pushed_at', 'status', 'pause_reason']))->toBe(['pushed_sha' => null, 'pushed_at' => null, 'status' => 'paused', 'pause_reason' => PauseThread::REASON])
        ->and($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('bbbbbbb')->toContain('not pushed')
        ->and(SweepAgentThreads::noPush($this->system, $thread))->toBe(0);

    // a push that comes clears the wait
    $thread->forceFill(['pushed_sha' => $c, 'pushed_at' => now(), 'status' => AgentThread::OPEN, 'pause_reason' => null])->save();
    $pr($this, 'synchronize', $c);
    expect($thread->fresh()->pushed_sha)->toBeNull();
});

it('takes a commit a run reports that is the head it started on as no commit (WEBU-105)', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $thread = AgentThread::query()->sole();

    // a correction while CI waits: green comes while it runs, the agent puts the item back on review (nothing to change)
    // and reports the head it started on: CI and review look at it (Agenten 7.1)
    WakeAgent::pullRequest($this->system, $thread, 'comments', 'Rename it.');
    $correction = $claim($this);
    $ci($this, $a, 'success');
    UpdateWorkItem::run(actor($this->kira), $item->fresh(), ['state_id' => $this->states['Pending']]);
    expect($heads('review'))->toBe([]);
    $finish($this, $correction, ['commit' => $a]);
    expect($thread->fresh()->only(['status', 'pushed_sha']))->toBe(['status' => 'open', 'pushed_sha' => null])
        ->and($heads('review'))->toBe([$a])->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    // the review asks for changes: a correction of the head it judged that reports it again and leaves the item off
    // review wakes the agent once more (`unfinished`, spec Agenten 7.2)
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => 'Verdict: changes. Rename it.']);
    $finish($this, $claim($this), ['commit' => $a]);
    expect($thread->fresh()->only(['status', 'pushed_sha']))->toBe(['status' => 'open', 'pushed_sha' => null])
        ->and(AgentRun::query()->where('status', 'queued')->sole()->causes)->toBe([['kind' => 'unfinished', 'reason' => 'open']])
        ->and($heads('review'))->toBe([$a]);

    // no `no_push` after the five minutes of the sweep
    $this->travel(6)->minutes();
    SweepAgentThreads::run($this->system);
    expect(Comment::query()->where('work_item_id', $item->id)->get()->contains(fn (Comment $comment) => str_contains($comment->body_text, 'not pushed')))->toBeFalse();
});

it('reviews and merges only while the item stands on review with the bot, and looks again when it comes back (Agenten 7.1)', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $move = fn (string $state) => UpdateWorkItem::run(actor($this->mara), $item->fresh(), ['state_id' => $this->states[$state]]);

    // a person pulls the item off review: green CI starts no review; back on review, werkbuch looks again
    $move('In Progress');
    $ci($this, $a, 'success');
    expect($heads('review'))->toBe([]);
    $move('Pending');
    expect($heads('review'))->toBe([$a]);

    // pulled off while the review runs: its approve merges nothing; back on review, the approve of the head merges
    $review = $claim($this);
    $move('In Progress');
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([])->and(AgentThread::query()->sole()->review_verdict)->toBe('approve');
    $move('Pending');
    expect($this->github->merges)->toHaveCount(1)->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED)
        ->and($heads('review'))->toBe([$a]);
});

it('merges nothing while a person has taken the item, and goes on once it is given back (Agenten 7.1)', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');

    // the person takes the item while the review runs: the approve merges nothing, nor does a move back to review
    $review = $claim($this);
    $assign($this, $item->fresh(), $this->mara);
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    UpdateWorkItem::run(actor($this->mara), $item->fresh(), ['state_id' => $this->states['Pending']]);
    expect($this->github->merges)->toBe([])->and(ApproveAndMerge::run($this->system, AgentThread::query()->sole()))->toBeFalse();

    // given back, the agent wakes; it puts the item on review without a new commit: the head is reviewed again, merged
    $assign($this, $item->fresh(), $this->kira);
    $correction = $claim($this);
    UpdateWorkItem::run(actor($this->kira), $item->fresh(), ['state_id' => $this->states['Pending']]);
    $finish($this, $correction, ['summary' => 'Nothing to change.']);
    expect($heads('review'))->toBe([$a, $a]);
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toHaveCount(1)->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED);
});

it('wakes the agent once more after a run that reports the head it started on when no review judged it and its CI is red', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'failure');

    // the correction of the red CI changes nothing and leaves the item on `working`: the door makes one correction
    // per head, the agent is woken once more (`unfinished`), then a person gets it
    $finish($this, $claim($this), ['commit' => $a]);
    expect(AgentThread::query()->sole()->only(['status', 'pushed_sha']))->toBe(['status' => 'open', 'pushed_sha' => null])
        ->and($heads('review'))->toBe([])->and($item->fresh()->state_id)->toBe($this->states['In Progress']);
    $finish($this, $claim($this), ['commit' => $a]);
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($item->fresh()->assignee_id)->toBe($this->mara->id)
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain(__('agents.comment.needs_person'))->toContain(__('agents.comment.unfinished.open'));
});

it('asks GitHub again for the workflow runs of a head when a suite of GitHub Actions completes', function () use ($claim, $finish, $assign, $pr, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $this->travel(3)->minutes();
    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'CI', 'status' => 'queued', 'conclusion' => null, 'html_url' => null]];
    SweepAgentThreads::run($this->system);
    expect(WorkItemLink::query()->sole()->ci())->toBe('pending');

    $this->github->workflowRuns[$a] = [['id' => 91, 'name' => 'CI', 'status' => 'completed', 'conclusion' => 'success', 'html_url' => null]];
    $calls = count($this->github->checkRunCalls);
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a))->assertStatus(202);
    expect(count($this->github->checkRunCalls))->toBe($calls + 1)->and(WorkItemLink::query()->sole()->ci())->toBe('success')
        ->and($heads('review'))->toBe([$a]);

    // nothing waits any more: the next suite asks GitHub nothing
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a))->assertStatus(202);
    expect(count($this->github->checkRunCalls))->toBe($calls + 1);
});

it('asks GitHub again for a check run whose end never came when its suite completes (WEBU-209)', function () use ($claim, $finish, $assign, $pr, $listed, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'queued'))->assertStatus(202);
    expect(WorkItemLink::query()->sole()->ci())->toBe('pending');

    // the check run passed on GitHub, its `completed` got lost; only the suite comes
    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests')];
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a))->assertStatus(202);
    expect(WorkItemLink::query()->sole()->ci())->toBe('success')->and($heads('review'))->toBe([$a]);
});

it('asks GitHub for a check run that keeps running with a growing pause for a day and then no more (WEBU-209)', function () use ($claim, $finish, $assign, $pr, $listed) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'queued'))->assertStatus(202);
    $this->github->checkRuns[$a] = [$listed($a, 'in_progress', null, 3_000_001, 'tests')];

    // an hour of a check that runs: the pause grows as with a workflow run (WEBU-185)
    $loads = [];
    foreach (range(1, 60) as $minute) {
        $this->travel(1)->minutes();
        if (SweepAgentThreads::run($this->system) > 0) {
            $loads[] = $minute;
        }
    }
    expect($loads)->toBe([2, 4, 8, 16, 31, 46])->and(WorkItemLink::query()->sole()->ci())->toBe('pending');

    // a day after the head came werkbuch asks no more
    $this->travel(23 * 60 - 10)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1);
    $this->travel(71)->minutes();
    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests')];
    foreach (range(1, SweepAgentThreads::WAIT_MINUTES + 1) as $minute) {
        $this->travel(1)->minutes();
        expect(SweepAgentThreads::run($this->system))->toBe(0);
    }
    expect(WorkItemLink::query()->sole()->ci())->toBe('pending');
});

it('finds the end of a check run whose delivery got lost, with no suite either, through the sweep (WEBU-209)', function () use ($claim, $finish, $assign, $pr, $listed, $heads) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'queued'))->assertStatus(202);
    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests')];

    // no delivery comes at all: the sweep asks once the pause is over
    $this->travel(1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)->and(WorkItemLink::query()->sole()->ci())->toBe('pending');
    $this->travel(1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(WorkItemLink::query()->sole()->ci())->toBe('success')->and($heads('review'))->toBe([$a]);
});

it('finds the end of a check run whose delivery got lost at a head werkbuch never loaded, and asks nothing for a head whose checks ended (WEBU-210)', function () use ($listed) {
    // a PR of a person without review: werkbuch loads none of its heads, the check runs come only as deliveries
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_person_prs' => false]);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 41, ['body' => "Fixes WEBU-{$item->number}", 'head' => ['ref' => 'feature-41', 'sha' => $a]]))->assertStatus(202);
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 42, ['body' => "Refs WEBU-{$item->number}", 'head' => ['ref' => 'feature-42', 'sha' => $b]]))->assertStatus(202);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'queued'))->assertStatus(202);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($b, 'completed', 'success', 3_000_002))->assertStatus(202);
    expect($this->github->checkRunCalls)->toBe([])->and(WorkItemLink::query()->where('number', 41)->sole()->ci())->toBe('pending');

    // the check run passed on GitHub, its `completed` got lost: the sweep asks after the pause, only for the head that waits
    $this->github->checkRuns[$a] = [$listed($a, 'completed', 'success', 3_000_001, 'tests')];
    $this->travel(1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0);
    $this->travel(1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($this->github->checkRunCalls)->toBe([$a])
        ->and(WorkItemLink::query()->where('number', 41)->sole()->ci())->toBe('success');

    // nothing waits any more: no more questions to GitHub
    foreach (range(1, SweepAgentThreads::WAIT_MINUTES + 1) as $minute) {
        $this->travel(1)->minutes();
        SweepAgentThreads::run($this->system);
    }
    expect($this->github->checkRunCalls)->toBe([$a]);
});

it('reviews the same head again when the item comes back to review after findings without a new commit', function () use ($claim, $finish, $assign, $pr, $ci, $heads) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $property = Property::factory()->create(['key' => 'resolution_proof', 'field_type' => 'rich_text', 'label' => 'Proof']);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $item->type->typeProperties()->create(['property_id' => $property->id, 'required' => false, 'position' => 0]);
    $b = str_repeat('b', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $b);
    $finish($this, $task, ['commit' => $b]);
    $ci($this, $b, 'success');
    $review = $claim($this);
    $finish($this, $review, ['verdict' => 'changes', 'text' => 'Verdict: changes. Proof is thin.']);

    $correction = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('correction');
    UpdateWorkItem::run(actor($this->kira), $item->fresh(), ['values' => ['resolution_proof' => 'Better proof'], 'state_id' => $this->states['Pending']]);
    $finish($this, $correction, ['summary' => 'Proof set.']);

    expect(AgentThread::query()->sole()->pause_reason)->toBeNull()
        ->and($heads('review'))->toBe([$b, $b]);

    // findings again on the same head: a correction again, the brake counts it
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => 'Verdict: changes. Still thin.']);
    expect($heads('correction'))->toBe([$b, $b])->and(AgentThread::query()->sole()->corrections)->toBe(2);
});

it('marks an epic ready again when the correction after giving up on it has nothing to push (WEBU-70)', function () use ($claim, $finish, $assign, $pr) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);

    // the agent leads the epic: it set it to review once the child was done
    $assign($this, $epic, $this->kira);
    $plan = $claim($this);
    AgentWorld::sets($plan, $epic, $this->states['In Progress']);
    $pr($this, 'opened', $a, ['draft' => true]);
    UpdateWorkItem::run(actor($this->mara), $form, ['state_id' => $this->states['Done']]);
    AgentWorld::sets($plan, $epic, $this->states['Pending']);
    $finish($this, $plan, []);
    expect($this->github->ready)->toBe(['PR_fake12']);

    // GitHub refused: werkbuch gave up, the strand holds for a person
    $this->github->ready = [];
    expect(GiveUpOnThread::run($this->system, AgentThread::query()->sole()->id, 'ready'))->toBe('gave_up')
        ->and(AgentThread::query()->sole()->pause_reason)->toBe('needs_person');

    // the epic given back to the bot: nothing to push, it sets the epic to review again and werkbuch marks the PR ready
    $assign($this, $epic->fresh(), $this->mara);
    $assign($this, $epic->fresh(), $this->kira);
    $again = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($again['id'])))->toBe('task');
    AgentWorld::sets($again, $epic, $this->states['Pending']);
    $finish($this, $again, ['summary' => 'Nothing to change.']);

    expect($this->github->ready)->toBe(['PR_fake12'])
        ->and(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and(AgentThread::query()->sole()->ready_requested_at)->not->toBeNull()
        ->and($epic->fresh()->state_id)->toBe($this->states['Pending']);
});
