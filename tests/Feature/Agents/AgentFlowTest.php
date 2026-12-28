<?php

use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\MergeThread;
use App\Actions\Agents\SweepAgentThreads;
use App\Actions\Agents\WakeAgent;
use App\Actions\Comments\AddComment;
use App\Actions\Comments\EditComment;
use App\Actions\Manager\QueueManagerRound;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Events\EventType;
use App\GitHub\Manifest;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\GitHubInstallation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\OwnMerges;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * The acceptance of WEBU-26 without Rafael (spec 14): the flow of an item assigned to an agent, played with a false
 * runner (claim and result over /api/runner/*) and a false GitHub (webhook deliveries, the API answered by FakeGitHub).
 * Every step goes through the events and the consumer of the agents as in the running system (the queue is sync).
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->github = FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU', 'name' => 'werkbuch']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
});

/** The runner of the test claims; the run it got (as an array of the protocol) or null. The agent sets its ticket to `working` as it begins. */
$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

/** The runner reports the end of a run. */
$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

/** A person gives the item to an account (the agent hears `bot.assigned`). */
$assign = fn (TestCase $test, WorkItem $item, User $to) => UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $to->id]);

/** A delivery of the PR of the agent: opened, a push (`synchronize`), closed; on the branch of the strand. */
$pr = function (TestCase $test, string $action, string $sha, array $more = [], int $number = 12): void {
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'title' => 'Change things', 'body' => 'Fixes',
        'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch], ...$more,
    ]))->assertStatus(202);
    $test->github->pulls[$number] = ['head' => ['sha' => $sha, 'ref' => $thread->branch], 'draft' => $more['draft'] ?? false];
};

/** A check run of the CI at a commit. */
$ci = fn (TestCase $test, string $sha, string $conclusion, int $id = 3_000_001) => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', $conclusion, $id))->assertStatus(202);

it('runs an item from assignment through a red CI, a correction, a green CI and a review to the merge', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['title' => 'Phone number in the footer', 'state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('d', 40)];

    $assign($this, $item, $this->kira);
    $task = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($task['id'])))->toBe('task')
        ->and($task['item']['key'])->toBe($item->key)
        ->and($task['model'])->toBe('sonnet')->and($task['model_source'])->toBe('default')
        ->and($task['system_prompt'])->toContain('# Contract')->toContain('# Working rules of the organization')->toContain('Fixes <KEY>')
        ->and($task['prompt'])->toContain("Cause: The ticket is yours and ready to start.\nTicket: {$item->key}")->toContain('agent/'.$item->key)
        ->and($item->fresh()->state_id)->toBe($this->states['In Progress']);

    // the agent opens its PR and ends the task
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a, 'summary' => 'Footer shows the phone number.']);
    expect($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(AgentThread::query()->sole()->only(['pr_number', 'head_sha']))->toBe(['pr_number' => 12, 'head_sha' => $a]);

    // CI is red: a correction with the failed check; the item keeps its state, the agent moves it (Agenten 7.1)
    $ci($this, $a, 'failure');
    expect($item->fresh()->state_id)->toBe($this->states['Pending']);
    $correction = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('correction')
        ->and($correction['prompt'])->toContain('from ci')->toContain('tests: failure')
        ->and($item->fresh()->state_id)->toBe($this->states['In Progress']);
    $pr($this, 'synchronize', $b);
    $finish($this, $correction, ['commit' => $b, 'summary' => 'Fixed the test.']);
    expect($item->fresh()->state_id)->toBe($this->states['Pending']);

    // CI is green on the new head: a review with a fresh session
    $ci($this, $b, 'success', 3_000_002);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($b)->and($review['thread'])->toBeNull()
        ->and($review['prompt'])->toContain('#12')->toContain($b);
    $finish($this, $review, ['verdict' => 'approve', 'text' => "Verdict: approve\n\nMinor: a typo."]);

    // werkbuch merges at the head it decided on, the item is „Gemergt“
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $b, 'method' => 'squash']])
        ->and($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED)
        ->and($this->github->deletedBranches)->toBe([AgentThread::query()->sole()->branch])
        ->and(collect($this->github->comments)->pluck('body')->implode("\n"))->toContain('approve')
        ->and(Comment::query()->where('work_item_id', $item->id)->where('author_id', $this->kira->id)->count())->toBe(1)
        ->and(AgentRun::query()->orderBy('id')->get()->map(AgentWorld::step(...))->all())->toBe(['task', 'correction', 'review']);

    // GitHub tells of the merge and of its push: nothing twice, the guard stays quiet
    $pr($this, 'closed', $b, ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-11-24T10:00:00Z']);
    FakeGitHub::deliver($this, 'push', FakeGitHub::push($this->github->mergeSha))->assertStatus(202);
    expect(eventsOf(EventType::WorkItemStateChanged, $item)->last()->changes['state_id']['new'])->toBe($this->states['Done'])
        ->and(OwnMerges::explain(ProjectRepository::query()->sole()->repository_id, $this->github->mergeSha))->toBe(OwnMerges::OWN)
        ->and(ProjectRepository::query()->sole()->guard_detected_at)->toBeNull();
});

it('waits at cancelled CI without a correction, and reviews once the job started again is green (WEBU-287)', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a, 'summary' => 'Done.']);

    // someone cancelled the run: nothing failed, the strand waits on `review` and the brake counts nothing
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'cancelled', 3_000_002, 'pest (4/8)'))->assertStatus(202);
    $ci($this, $a, 'success', 3_000_001);
    expect($claim($this))->toBeNull()
        ->and(AgentThread::query()->sole()->corrections)->toBe(0)
        ->and($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(AgentFlow::ci(WorkItemLink::query()->sole()))->toBe('cancelled');

    // the job started again is green: the review starts
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'success', 3_000_003, 'pest (4/8)'))->assertStatus(202);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($a)
        ->and(AgentThread::query()->sole()->corrections)->toBe(0);
});

/**
 * The PR of the agent at `aaa…` is red while its run 9001 still runs: the correction asks werkbuch to start the failed
 * jobs again (queued), moves the item to `review` and ends. Answers the head.
 */
$queueRerun = function (TestCase $test) use ($claim, $finish, $assign, $pr, $ci): string {
    GitHubInstallation::query()->update(['permissions' => json_encode(Manifest::PERMISSIONS)]);
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($test, $item, $test->kira);
    $task = $claim($test);
    $pr($test, 'opened', $a);
    $finish($test, $task, ['commit' => $a, 'summary' => 'Done.']);
    $test->github->runs[9_001] = FakeGitHub::runJson(9_001, $a, ['head_branch' => AgentThread::query()->sole()->branch, 'status' => 'in_progress']);

    // one job is red while the others still run: the agent finds the cause outside its PR and asks werkbuch
    $ci($test, $a, 'failure');
    $correction = $claim($test);
    $test->withToken(AgentWorld::token(AgentRun::query()->findOrFail($correction['id'])))
        ->postJson('/api/v1/projects/WEBU/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', true);
    AgentWorld::sets($correction, $item, $test->states['Pending']);
    $finish($test, $correction, ['commit' => $a, 'summary' => 'Asked werkbuch to start the red job again.']);

    return $a;
};

it('starts a red job again for the agent once its run finished, without a commit and without waking it meanwhile (WEBU-238)', function () use ($claim, $ci, $queueRerun) {
    $a = $queueRerun($this);

    // the end of its session wakes it no more, a second red job neither
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'failure', 3_000_002, 'lint'))->assertStatus(202);
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'failure'))->assertStatus(202);
    expect($claim($this))->toBeNull()->and($this->github->reruns)->toBe([])
        ->and(AgentThread::query()->sole()->ci_reruns)->toBe([['sha' => $a, 'run' => 9_001, 'attempt' => null, 'from' => 1]]);

    // the run finished: werkbuch starts its failed jobs; while GitHub has not told of every new job yet, the old red
    // `lint` wakes nobody
    $this->github->runs[9_001]['status'] = 'completed';
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'failure'))->assertStatus(202);
    expect($this->github->reruns)->toBe([9_001])->and(AgentThread::query()->sole()->ci_reruns)->toBe([['sha' => $a, 'run' => 9_001, 'attempt' => 2, 'from' => 1]]);
    $this->github->runs[9_001] = [...$this->github->runs[9_001], 'status' => 'in_progress', 'run_attempt' => 2];
    $ci($this, $a, 'success', 3_000_003);
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'success'))->assertStatus(202);
    expect($claim($this))->toBeNull()->and(AgentThread::query()->sole()->ci_reruns)->not->toBeNull();

    // the new attempt is green and through: the review starts at the same head
    $this->github->runs[9_001]['status'] = 'completed';
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'success', 3_000_004, 'lint'))->assertStatus(202);
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'success'))->assertStatus(202);
    expect(AgentThread::query()->sole()->ci_reruns)->toBeNull();
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($a)
        ->and(AgentRun::query()->where('type', RunType::Review->value)->count())->toBe(1)
        ->and(AgentThread::query()->sole()->head_sha)->toBe($a);
});

it('wakes the agent at red CI when GitHub refuses the restart it queued (WEBU-238)', function () use ($claim, $queueRerun) {
    $a = $queueRerun($this);

    $this->github->runs[9_001]['status'] = 'completed';
    $this->github->refuse['/repos/*/*/actions/runs/*/rerun-failed-jobs'] = 403;
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'failure'))->assertStatus(202);
    $again = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($again['id'])))->toBe('correction')
        ->and(AgentThread::query()->sole()->ci_reruns)->toBeNull();
});

it('starts what the agent queued once its run finished, though the delivery of the finished suite got lost (WEBU-293)', function () use ($claim, $ci, $queueRerun) {
    $a = $queueRerun($this);

    // the last job ended while GitHub had not finished the run yet, and the delivery of the finished suite never came
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'success', 3_000_002, 'lint'))->assertStatus(202);
    $this->github->runs[9_001]['status'] = 'completed';
    expect($this->github->reruns)->toBe([])->and($claim($this))->toBeNull();

    // the sweep looks at the quiet strand: werkbuch starts the failed jobs and wakes nobody yet
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test'));
    expect($this->github->reruns)->toBe([9_001])
        ->and(AgentThread::query()->sole()->ci_reruns)->toBe([['sha' => $a, 'run' => 9_001, 'attempt' => 2, 'from' => 1]])
        ->and($claim($this))->toBeNull();

    // the new attempt is red again and through, again without a suite: the agent corrects
    $this->github->runs[9_001]['run_attempt'] = 2;
    $ci($this, $a, 'failure', 3_000_003);
    $again = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($again['id'])))->toBe('correction')
        ->and(AgentThread::query()->sole()->ci_reruns)->toBeNull()
        ->and($this->github->reruns)->toBe([9_001]);
});

it('starts no second attempt when the round of the manager started the queued run itself (WEBU-293)', function () use ($claim, $ci, $queueRerun) {
    $a = $queueRerun($this);
    $this->github->runs[9_001]['status'] = 'completed';

    AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $round = QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
    // the token of the round, not the one of the correction before
    app('auth')->forgetGuards();
    $this->withToken(AgentWorld::token($round))->postJson('/api/v1/projects/WEBU/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', false);
    $round->forceFill(['status' => RunStatus::Succeeded])->save();
    expect($this->github->reruns)->toBe([9_001]);

    // the attempt of the manager is red and through: it counts as the one the agent asked for
    $this->github->runs[9_001]['run_attempt'] = 2;
    $ci($this, $a, 'failure', 3_000_002);
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($a, 'completed', 'failure'))->assertStatus(202);
    $again = $claim($this);
    expect($this->github->reruns)->toBe([9_001])
        ->and(AgentWorld::step(AgentRun::query()->findOrFail($again['id'])))->toBe('correction')
        ->and(AgentThread::query()->sole()->ci_reruns)->toBeNull();
});

it('corrects red CI when another job was cancelled: red wins (WEBU-287)', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a, 'summary' => 'Done.']);

    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, 'completed', 'cancelled', 3_000_002, 'pest (4/8)'))->assertStatus(202);
    $ci($this, $a, 'failure', 3_000_001);
    $correction = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('correction')
        ->and($correction['prompt'])->toContain('tests: failure')->toContain('pest (4/8): cancelled')
        ->and(AgentThread::query()->sole()->corrections)->toBe(1);
});

it('wakes no more for the red jobs of an attempt a person started again, and once when the new attempt fails (WEBU-332)', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $a = str_repeat('a', 40);
    $check = fn (string $status, ?string $conclusion, int $id, string $name) => FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($a, $status, $conclusion, $id, $name))->assertStatus(202);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a, 'summary' => 'Done.']);

    // attempt 1: a shard and the coverage after it are red, the agent gets one correction
    $check('completed', 'failure', 3_000_001, 'e2e');
    $check('completed', 'failure', 3_000_002, 'e2e coverage');
    $correction = $claim($this);
    expect($correction['prompt'])->toContain('e2e: failure')->toContain('e2e coverage: failure');

    // a person starts the red jobs again while the correction runs: the shard runs, the coverage of attempt 2 is not there yet
    $check('in_progress', null, 3_000_003, 'e2e');
    $check('completed', 'success', 3_000_004, 'lint');
    AgentWorld::sets($correction, $item, $this->states['Pending']);
    $finish($this, $correction, ['summary' => 'The CI runs again, nothing to change.']);
    $check('completed', 'success', 3_000_005, 'docs');
    expect($claim($this))->toBeNull()->and(AgentThread::query()->sole()->corrections)->toBe(1);

    // attempt 2 fails: one correction with the new job only, a second delivery of it wakes nothing
    $check('completed', 'failure', 3_000_003, 'e2e');
    $check('completed', 'failure', 3_000_003, 'e2e');
    $again = $claim($this);
    expect($again['prompt'])->toContain('runs/3000003')->not->toContain('runs/3000001')
        ->and(AgentThread::query()->sole()->corrections)->toBe(2);
    AgentWorld::sets($again, $item, $this->states['Pending']);
    $finish($this, $again, ['summary' => 'Still flaky, asked a person.']);
    expect($claim($this))->toBeNull()->and(AgentThread::query()->sole()->corrections)->toBe(2);
});

it('moves no state when a run starts: the agent sets it (spec Agenten 7.1)', function () use ($assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);

    $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->assertJsonPath('run.item.key', $item->key);
    expect($item->fresh()->state_id)->toBe($this->states['Todo'])
        ->and(eventsOf(EventType::WorkItemStateChanged, $item))->toHaveCount(0);
});

it('runs a conflict before the review', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('e', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    // someone pushes to main: GitHub says the PR conflicts, before CI is green
    $this->github->pulls[12] = ['head' => ['sha' => $a], 'mergeable' => false, 'mergeable_state' => 'dirty'];
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('9', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $ci($this, $a, 'success');

    $conflict = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($conflict['id'])))->toBe('conflict')->and($conflict['prompt'])->toContain('conflicts with its base branch `main`')
        ->and(AgentRun::query()->where('type', 'review')->count())->toBe(0)
        ->and(AgentThread::query()->sole()->conflicts)->toBe(1);

    $this->github->pulls[12] = ['head' => ['sha' => $b]];
    $pr($this, 'synchronize', $b);
    $finish($this, $conflict, ['commit' => $b]);
    $ci($this, $b, 'success', 3_000_002);
    expect($claim($this))->toMatchArray(['type' => 'review', 'head_sha' => $b]);
});

it('cancels a review when a push comes and an approve frees only its own commit', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('d', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');
    $review = $claim($this);

    // a push while the review runs: it is canceled, its approve frees nothing
    $pr($this, 'synchronize', $b);
    expect(AgentRun::query()->find($review['id'])->status)->toBe(RunStatus::Canceling);
    $this->postJson("/api/runner/runs/{$review['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    expect($this->github->merges)->toBe([])->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    // an approve of the old commit that comes anyway merges nothing
    $old = AgentRun::factory()->step('review')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => AgentThread::query()->sole()->id, 'head_sha' => $a, 'repository_github_id' => 700_000_001, 'pr_number' => 12]);
    HandleRunResult::run(Actor::system(User::defaultBot(), 'test'), tap($old)->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now(), 'result' => ['verdict' => 'approve', 'text' => 'ok']])->save() ? $old : $old);
    expect($this->github->merges)->toBe([]);

    // the review of the new commit approves it: the merge is at B
    $ci($this, $b, 'success', 3_000_002);
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $b, 'method' => 'squash']]);
});

it('pauses the strand at the brake without ending it and the owner gets the item', function () use ($claim, $finish, $assign, $pr, $ci) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('0', 40));
    $finish($this, $task, []);

    foreach (['1', '2', '3'] as $round) {
        $sha = str_repeat($round, 40);
        $ci($this, $sha === str_repeat('1', 40) ? str_repeat('0', 40) : str_repeat((string) ($round - 1), 40), 'failure', (int) "300000{$round}");
        $finish($this, $claim($this), ['commit' => $sha]);
        $pr($this, 'synchronize', $sha);
    }

    // the fourth red CI is past the brake (3 corrections): the strand pauses, the owner has the item
    $ci($this, str_repeat('3', 40), 'failure', 3_000_009);
    $thread = AgentThread::query()->sole();
    expect($thread->only(['status', 'pause_reason', 'corrections']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'corrections' => 3])
        ->and($claim($this))->toBeNull()
        ->and($item->fresh()->assignee_id)->toBe($this->kira->owner_id)
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']) // a workflow without the step blocked: the state stays
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('tests: failure');
});

it('continues a paused strand when a person assigns the bot again', function () use ($claim, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));

    // Mara gives it to herself: the running task is canceled, the strand pauses, the PR stays
    $assign($this, $item, $this->mara);
    expect(AgentRun::query()->find($task['id'])->status)->toBe(RunStatus::Canceling)
        ->and(AgentThread::query()->sole()->only(['status', 'pause_reason', 'pr_number']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'pr_number' => 12]);

    AddComment::run(actor($this->mara), $item, ['body' => 'Use the number of the office, not mine.']);
    $assign($this, $item, $this->kira);
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();

    $correction = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('task')->and($correction['prompt'])->toContain('Mara: Use the number of the office')
        ->and($correction['thread']['id'])->toBe(AgentThread::query()->sole()->id)
        ->and(AgentThread::query()->sole()->status)->toBe('open');
});

it('starts nothing for a comment of a bot or a change with the actor agent', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->kira->id]);
    $other = AgentWorld::agent([$this->project], [], 'Otto');

    // a bot mentions the agent, a bot assigns it, the agent itself assigns: nothing
    AddComment::run(actor($other), $item, ['body' => "@{$this->kira->handle} what do you think?"]);
    UpdateWorkItem::run(actor($other), WorkItem::factory()->for($this->project)->create(), ['assignee_id' => $this->kira->id]);
    DB::transaction(fn () => AgentFlow::assign($this->kira, WorkItem::factory()->for($this->project)->create(), $this->kira->id));

    expect(AgentRun::query()->count())->toBe(0)->and(AgentThread::query()->count())->toBe(0);
});

it('starts nothing without the agent steps of the workflow', function () use ($assign) {
    Workflow::default()->forceFill(['agent_states' => null])->save();
    $item = WorkItem::factory()->for($this->project)->create();

    $assign($this, $item, $this->kira);

    expect(AgentRun::query()->count())->toBe(0)->and($item->fresh()->assignee_id)->toBe($this->kira->id);
});

it('answers a question by mention as a comment of the bot', function () use ($claim, $finish) {
    $item = WorkItem::factory()->for($this->project)->create();

    AddComment::run(actor($this->mara), $item, ['body' => "@{$this->kira->handle} where is the footer built?"]);
    $run = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($run['id'])))->toBe('comment')->and($run['prompt'])->toContain('Cause: A person wrote you a comment.')->toContain('Mara wrote:')->toContain('where is the footer built?')
        ->and($run['git'])->not->toBeNull();

    $finish($this, $run, ['text' => 'In `resources/js/shell/Footer.tsx`.']);
    $answer = Comment::query()->where('work_item_id', $item->id)->where('author_id', $this->kira->id)->sole();
    expect($answer->body_text)->toBe('In resources/js/shell/Footer.tsx.')
        ->and(AgentRun::query()->count())->toBe(1);

    // an edit of the question asks nothing again
    $question = Comment::query()->where('author_id', $this->mara->id)->sole();
    EditComment::run(actor($this->mara), $question, ['body' => "@{$this->kira->handle} where is the footer built, please?"]);
    expect(AgentRun::query()->count())->toBe(1);
});

it('reviews the PR of a person, approves it on GitHub and neither corrects nor merges', function () use ($claim, $finish, $ci) {
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $reviewer->id]);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $sha = str_repeat('7', 40);

    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $sha]]))->assertStatus(202);
    $ci($this, $sha, 'success');
    $review = $claim($this);
    expect($review)->toMatchArray(['type' => 'review', 'head_sha' => $sha])->and($review['item']['key'])->toBe($item->key);

    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->reviews)->toHaveCount(1)->and($this->github->reviews[0])->toMatchArray(['number' => 57, 'sha' => $sha, 'event' => 'APPROVE'])
        ->and($this->github->merges)->toBe([])
        ->and(Comment::query()->where('work_item_id', $item->id)->where('author_id', $reviewer->id)->count())->toBe(1)
        ->and(WorkItemLink::query()->sole()->only(['review', 'review_sha']))->toBe(['review' => 'approve', 'review_sha' => $sha]);

    // findings on the next commit: a GitHub comment, no correction
    $next = str_repeat('8', 40);
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('synchronize', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $next], 'updated_at' => '2026-11-24T09:10:00Z']))->assertStatus(202);
    $ci($this, $next, 'success', 3_000_002);
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => "Verdict: changes\n\nImportant: no test."]);
    expect($this->github->reviews[1])->toMatchArray(['event' => 'COMMENT'])
        // the line `Verdict:` werkbuch read stays out of the comment and the review on GitHub (WEBU-99)
        ->and($this->github->reviews[1]['body'])->toContain('Important: no test.')->not->toContain('Verdict:')
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('Important: no test.')->not->toContain('Verdict:')
        ->and(AgentRun::query()->wokeBy('pull_request', ...WakeAgent::SOURCES)->count())->toBe(0);
});

it('reviews with the bot of the strand without a review agent and leaves PRs of persons then', function () use ($claim, $finish, $assign, $pr, $ci) {
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 57, ['head' => ['ref' => 'fix/x', 'sha' => str_repeat('7', 40)], 'body' => 'Fixes WEBU-1']))->assertStatus(202);
    WorkItem::factory()->for($this->project)->create();
    $ci($this, str_repeat('7', 40), 'success');
    expect($claim($this))->toBeNull();

    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));
    $finish($this, $task, []);
    $ci($this, str_repeat('a', 40), 'success', 3_000_002);
    $review = $claim($this);
    expect(AgentRun::query()->find($review['id'])->bot_id)->toBe($this->kira->id)->and($review['thread'])->toBeNull();
});

it('never merges a child PR opened into main: werkbuch sends it to the branch of the epic first', function () use ($claim, $finish, $assign, $pr, $ci) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);
    $assign($this, $form, $this->kira);
    $task = $claim($this);
    $strand = AgentThread::query()->where('work_item_id', $form->id)->sole();
    $sha = str_repeat('a', 40);

    // the agent ignored its prompt and opened the PR into main
    $pr($this, 'opened', $sha, ['base' => ['ref' => 'main', 'sha' => str_repeat('c', 40)]]);
    $this->github->pulls[12] = ['base' => ['ref' => 'main'], 'head' => ['sha' => $sha, 'ref' => $strand->branch]];
    $finish($this, $task, ['commit' => $sha]);
    $ci($this, $sha, 'success');
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect($this->github->retargets)->toBe([['number' => 12, 'base' => $strand->base_branch]])
        ->and($this->github->merges)->toBe([])
        ->and($form->fresh()->state_id)->not->toBe($this->states['Done']);

    // GitHub computed the PR anew: the job looks again and merges into the branch of the epic
    $this->github->pulls[12]['mergeable'] = true;
    expect(MergeThread::run(Actor::system($this->kira, 'test'), $strand->id, $sha))->toBe('merged')
        ->and($this->github->merges)->toBe([['number' => 12, 'sha' => $sha, 'method' => 'squash']])
        ->and($form->fresh()->state_id)->toBe($this->states['Done']);
});

it('puts a child assigned alone on the branch of its epic and makes the epic strand first', function () use ($claim, $assign) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);

    $assign($this, $form, $this->kira);
    $task = $claim($this);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();

    expect($epicStrand->per_child)->toBeTrue()->and($epic->fresh()->assignee_id)->toBeNull()
        ->and($task['item']['key'])->toBe($form->key)->and($task['thread']['base_branch'])->toBe($epicStrand->branch)
        ->and(AgentThread::query()->find($task['thread']['id'])->parent_thread_id)->toBe($epicStrand->id)
        ->and($this->github->createdBranches)->toHaveCount(1);
});

it('picks up the work the guard held back once a project admin confirms', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));

    // the app pushes to main outside a merge of werkbuch: the guard stops the run and pauses the strand
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('6', 40)))->assertStatus(202);
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    $later = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $later, $this->kira);
    expect(AgentThread::query()->where('work_item_id', $item->id)->sole()->status)->toBe('paused')->and($claim($this))->toBeNull();

    $this->actingAs($this->mara)->postJson('/api/v1/projects/WEBU/repository/confirm-guard')->assertOk();

    // one at a time (one place per repo): the correction of the strand first, then the task held back
    $first = $claim($this);
    AgentWorld::sets($first, $item, $this->states['Pending']);
    $finish($this, $first, []);
    expect([AgentWorld::step(AgentRun::query()->findOrFail($first['id'])), AgentWorld::step(AgentRun::query()->findOrFail($claim($this)['id']))])->toBe(['correction', 'task'])
        ->and($first['prompt'])->toContain('from guard')
        // nothing to change after the guard, the agent puts the item back on review: the head no review judged is looked
        // at, the strand does not pause (A610)
        ->and(AgentThread::query()->where('work_item_id', $item->id)->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']);
});

/** A person moves an item to a state of the workflow. */
$move = fn (TestCase $test, WorkItem $item, string $state) => TransitionWorkItem::run(actor($test->mara), $item->fresh(), ['to_state_id' => $test->states[$state]]);

it('ends a strand paused by a reassignment once a person sets the item done, and a new assignment begins afresh', function () use ($claim, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $assign($this, $item, $this->mara);
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    $move($this, $item, 'Done');
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    expect(AgentThread::query()->sole()->status)->toBe('closed')->and($item->fresh()->state_id)->toBe($this->states['Done']);

    $move($this, $item, 'Todo');
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    expect(AgentWorld::step(AgentRun::query()->findOrFail($task['id'])))->toBe('task')->and(AgentThread::query()->count())->toBe(2)
        ->and($task['thread']['id'])->toBe(AgentThread::query()->where('status', 'open')->sole()->id);
});

it('ends a strand that waits for its PR once a person sets the item done', function () use ($claim, $finish, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $finish($this, $claim($this), ['commit' => str_repeat('b', 40)]);
    expect(AgentThread::query()->sole()->awaiting_pr_since)->not->toBeNull();

    $move($this, $item, 'Done');

    expect(AgentThread::query()->sole()->only(['status', 'awaiting_pr_since']))->toBe(['status' => 'closed', 'awaiting_pr_since' => null])
        ->and($item->fresh()->state_id)->toBe($this->states['Done']);
    $this->travel(AgentFlow::SETTLE_MINUTES + 1)->minutes();
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect($item->fresh()->state_id)->toBe($this->states['Done'])->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(0);
});

it('ends an open strand without a PR once a person cancels the item, its task canceled', function () use ($claim, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);

    $move($this, $item, 'Cancelled');

    expect(AgentThread::query()->sole()->status)->toBe('closed')
        ->and(AgentRun::query()->find($task['id'])->status)->toBe(RunStatus::Canceling)
        ->and($item->fresh()->state_id)->toBe($this->states['Cancelled']);
});

it('pauses a strand with an open PR at Canceled and keeps it at Done (A595)', function () use ($claim, $finish, $assign, $pr, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('c', 40));
    $finish($this, $task, ['commit' => str_repeat('c', 40)]);

    $move($this, $item, 'Done');
    expect(AgentThread::query()->sole()->status)->toBe('open');

    $move($this, $item, 'Cancelled');
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    // its PR closed on GitHub: the sweep ends the strand of the canceled item
    $pr($this, 'closed', str_repeat('c', 40), ['state' => 'closed']);
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect(AgentThread::query()->sole()->status)->toBe('closed');
});

it('ends in the sweep a paused or waiting strand of before whose item is done or archived', function () {
    $done = WorkItem::factory()->for($this->project)->closed()->create();
    $archived = WorkItem::factory()->for($this->project)->archived()->create();
    $open = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $paused = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $done->id, 'status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person']);
    $waiting = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $archived->id, 'status' => AgentThread::OPEN, 'awaiting_pr_since' => now()->subDays(2)]);
    $withPr = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $done->id, 'status' => AgentThread::OPEN, 'pr_number' => 77, 'repository_github_id' => 1]);
    $working = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $open->id, 'status' => AgentThread::OPEN]);

    expect(SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents')))->toBe(2)
        ->and($paused->fresh()->status)->toBe('closed')
        ->and($waiting->fresh()->only(['status', 'awaiting_pr_since']))->toBe(['status' => 'closed', 'awaiting_pr_since' => null])
        ->and($withPr->fresh()->status)->toBe('open')
        ->and($working->fresh()->status)->toBe('open')
        ->and($done->fresh()->state_id)->toBe(WorkItem::query()->find($done->id)->state_id);
});

it('ends the strand of a task the agent set done without code and a PR, with its final text as a comment', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    AgentWorld::sets($task, $item, $this->states['Done']);
    // an `Outcome:` of an older runner is passed over (spec Agenten 11), the line stays in the text
    $finish($this, $task, ['outcome' => 'no_code', 'summary' => 'Checked.', 'text' => "The setup runs.\nOutcome: no_code"]);

    $comments = Comment::query()->where('work_item_id', $item->id)->get();
    expect($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentRun::query()->findOrFail($task['id'])->result)->not->toHaveKey('outcome')
        ->and(AgentThread::query()->sole()->only(['status', 'awaiting_pr_since']))->toBe(['status' => AgentThread::MERGED, 'awaiting_pr_since' => null])
        ->and($comments)->toHaveCount(1)->and($comments->sole()->run_id)->toBe($task['id'])
        ->and($comments->sole()->body_text)->toContain('The setup runs.')->toContain('Outcome: no_code')
        ->and(AgentRun::query()->where('type', RunType::Review->value)->exists())->toBeFalse();

    // no sweep after the settle time: the strand ended
    $this->travel(AgentFlow::SETTLE_MINUTES + 1)->minutes();
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect($item->fresh()->state_id)->toBe($this->states['Done'])->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(1);
});

it('does nothing at the end of a session whose item a person took meanwhile', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    WorkItem::query()->whereKey($item->id)->update(['assignee_id' => $this->mara->id]);
    $finish($this, $task, ['summary' => 'Checked.']);

    expect($item->fresh()->state_id)->toBe($this->states['In Progress'])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::OPEN)
        ->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(0)
        ->and(AgentRun::query()->count())->toBe(1);
});

it('sets an item the agent closed with commits but no PR back to working and awaits the PR', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    AgentWorld::sets($task, $item, $this->states['Done']);
    $finish($this, $task, ['commit' => str_repeat('a', 40)]);

    expect($item->fresh()->state_id)->toBe($this->states['In Progress'])
        ->and(AgentThread::query()->sole()->only(['status', 'pr_number']))->toBe(['status' => AgentThread::OPEN, 'pr_number' => null])
        ->and(AgentThread::query()->sole()->awaiting_pr_since)->not->toBeNull();
});

it('ends an epic whose children needed no code without a PR when the agent sets it to review', function () use ($claim, $finish, $assign) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Checks', 'state_id' => $this->states['Todo']]);
    $setup = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Setup', 'state_id' => $this->states['Todo']]);
    $assign($this, $epic, $this->kira);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();

    // the agent starts the child, which needs no code: done
    $plan = $claim($this);
    AgentWorld::acts($plan, $setup, ['assignee_id' => $this->kira->id]);
    AgentWorld::sets($plan, $epic, $this->states['In Progress']);
    $finish($this, $plan, []);
    $first = $claim($this);
    expect($first['item']['key'])->toBe($setup->key);
    AgentWorld::sets($first, $setup, $this->states['Done']);
    $finish($this, $first, ['summary' => 'Setup runs.']);
    expect($setup->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentThread::query()->where('work_item_id', $setup->id)->sole()->status)->toBe(AgentThread::MERGED);

    // woken at the epic, every child closed: review
    $last = $claim($this);
    AgentWorld::sets($last, $epic, $this->states['Pending']);
    $finish($this, $last, []);

    // the branch of the epic has no commit: no PR (GitHub would refuse it), the epic is done as one without a repo
    expect($this->github->openedPulls)->toBe([])
        ->and($epic->fresh()->state_id)->toBe($this->states['Done'])
        ->and($epicStrand->fresh()->status)->toBe(AgentThread::MERGED);
});

/** The workflow gets the steps `review` (a new state „In Review“) and `blocked` (Pending), as spec Agenten 5.3 wants them apart. */
$withBlockedStep = function (TestCase $test): void {
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'In Review', 'icon' => StateIcon::Circle, 'category' => StateCategory::Started, 'position' => 9]);
    $test->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $test->states['In Progress'], 'review' => $test->states['In Review'], 'merged' => $test->states['Done'], 'blocked' => $test->states['Pending'],
    ]])->save();
    $test->kira->forceFill(['owner_id' => $test->mara->id])->save();
};

it('wakes with pull_request for a red CI, findings and a conflict, puts the item back on review each time and at the brake on Pending with its person (spec Agenten 15)', function () use ($claim, $finish, $assign, $pr, $ci, $withBlockedStep) {
    $withBlockedStep($this);
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'max_corrections' => 2]);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b, $c, $d] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40), str_repeat('d', 40)];
    $woke = fn (array $run) => AgentRun::query()->findOrFail($run['id'])->causes[0];

    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    expect($item->fresh()->state_id)->toBe($this->states['In Review']);

    // red CI: woken with pull_request, the new commit puts the item back on review
    $ci($this, $a, 'failure');
    $correction = $claim($this);
    expect($woke($correction))->toMatchArray(['kind' => 'pull_request', 'reason' => 'ci']);
    $pr($this, 'synchronize', $b);
    $finish($this, $correction, ['commit' => $b]);
    expect($item->fresh()->state_id)->toBe($this->states['In Review']);

    // findings of the review: the same
    $ci($this, $b, 'success', 3_000_002);
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => 'Verdict: changes. Name the office.']);
    $correction = $claim($this);
    expect($woke($correction))->toMatchArray(['kind' => 'pull_request', 'reason' => 'review']);
    $pr($this, 'synchronize', $c);
    $finish($this, $correction, ['commit' => $c]);
    expect($item->fresh()->state_id)->toBe($this->states['In Review']);

    // a conflict with the base: the same
    $this->github->pulls[12] = ['head' => ['sha' => $c], 'mergeable' => false, 'mergeable_state' => 'dirty'];
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('9', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $ci($this, $c, 'success', 3_000_003);
    $conflict = $claim($this);
    expect($woke($conflict))->toMatchArray(['kind' => 'pull_request', 'reason' => 'conflict']);
    $pr($this, 'synchronize', $d);
    $finish($this, $conflict, ['commit' => $d]);
    expect($item->fresh()->state_id)->toBe($this->states['In Review']);

    // the third red CI is past the brake of two corrections: Pending, the responsible person has it
    $ci($this, $d, 'failure', 3_000_004);
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($item->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->mara->id])
        ->and($claim($this))->toBeNull();
});

it('reviews the same head again after findings settled without a new commit and merges it (spec Agenten 15)', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $b = str_repeat('b', 40);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $b);
    $finish($this, $task, ['commit' => $b]);
    $ci($this, $b, 'success');
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => 'Verdict: changes. Write the proof.']);

    // the agent settles the findings on the ticket, without a commit, and puts it back on review
    $correction = $claim($this);
    AgentWorld::acts($correction, $item->fresh(), ['description' => 'Proof: the footer shows it.']);
    AgentWorld::sets($correction, $item->fresh(), $this->states['Pending']);
    $finish($this, $correction, ['summary' => 'Proof written.']);

    $review = $claim($this);
    expect($review)->toMatchArray(['type' => 'review', 'head_sha' => $b]);
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $b, 'method' => 'squash']])
        ->and($item->fresh()->state_id)->toBe($this->states['Done']);
});

it('wakes nothing for a ticket a person took on review nor for red CI or a conflict on Pending, and the move back to review catches up (spec Agenten 15)', function () use ($claim, $finish, $assign, $pr, $ci, $withBlockedStep) {
    $withBlockedStep($this);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    expect($item->fresh()->state_id)->toBe($this->states['In Review']);

    // Mara takes the ticket on review: green or red CI, no review, no merge, no run
    $assign($this, $item->fresh(), $this->mara);
    $ci($this, $a, 'success');
    $ci($this, $a, 'failure', 3_000_002, 'lint');
    expect(AgentRun::query()->count())->toBe(1)->and($this->github->merges)->toBe([])->and($claim($this))->toBeNull();

    // given back, the agent puts it on Pending: red CI and a conflict wake nothing there
    $assign($this, $item->fresh(), $this->kira);
    $back = $claim($this);
    AgentWorld::sets($back, $item->fresh(), $this->states['Pending']);
    $pr($this, 'synchronize', $b);
    $finish($this, $back, ['commit' => $b, 'summary' => 'Waiting for the office number.']);
    $runs = AgentRun::query()->count();
    $ci($this, $b, 'failure', 3_000_003);
    $this->github->pulls[12] = ['head' => ['sha' => $b], 'mergeable' => false, 'mergeable_state' => 'dirty'];
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('9', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    expect(AgentRun::query()->count())->toBe($runs)->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    // a person moves it back to review: werkbuch looks again and wakes the agent with the red CI
    UpdateWorkItem::run(actor($this->mara), $item->fresh(), ['state_id' => $this->states['In Review']]);
    $correction = $claim($this);
    expect(AgentRun::query()->findOrFail($correction['id'])->causes[0])->toMatchArray(['kind' => 'pull_request', 'reason' => 'ci', 'head_sha' => $b]);
});
