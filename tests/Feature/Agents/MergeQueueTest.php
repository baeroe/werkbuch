<?php

use App\Actions\Agents\SweepAgentThreads;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Jobs\MergeAgentPullRequest;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-225: with "merge only up-to-date PRs" werkbuch brings the base into one approved PR of a repo and base at a time
 * and merges it; the others wait at their item and come one after the other, so a merge costs one more CI run, not one
 * for every open PR. PR #12 merges into `main`; #13, #14 and #15 forked from the same `main` are approved behind it.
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
    $this->kira->forceFill(['owner_id' => User::factory()->admin()->create()->id])->save();
    [$this->runner, $this->token] = AgentWorld::runner();
});

$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

$strandOf = fn (int $number): AgentThread => AgentThread::query()->where('pr_number', $number)->sole();

/** A delivery of PR `$number` at `$sha`, and the PR as GitHub answers it. */
$pr = function (TestCase $test, string $action, string $sha, int $number): void {
    $thread = AgentThread::query()->where('pr_number', $number)->first() ?? AgentThread::query()->latest('id')->firstOrFail();
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch],
    ]))->assertStatus(202);
    $test->github->pulls[$number] = [...$test->github->pulls[$number] ?? [], 'head' => ['sha' => $sha, 'ref' => $thread->branch], 'base' => ['ref' => 'main']];
};

$ci = fn (TestCase $test, string $sha, string $conclusion, int $id) => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', $conclusion, $id))->assertStatus(202);

/** Kira works an item on a branch forked from `$from`, opens PR `$number`, CI is green and the review approves; answers the head. */
$approved = function (TestCase $test, int $number, string $from) use ($claim, $finish, $pr, $ci): string {
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    UpdateWorkItem::run(actor(User::factory()->admin()->create()), $item, ['assignee_id' => $test->kira->id]);
    $task = $claim($test);
    $head = $test->github->commit("Work #{$number}", AgentThread::query()->latest('id')->firstOrFail()->branch, [$from]);
    $pr($test, 'opened', $head, $number);
    $finish($test, $task, ['commit' => $head]);
    $ci($test, $head, 'success', 3_000_000 + $number);
    $finish($test, $claim($test), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    return $head;
};

/** #12 merges into `main`, then #13, #14 and #15 forked from the `main` before are approved behind it. */
$three = function (TestCase $test) use ($approved): void {
    $from = $test->github->branches['main'];
    $approved($test, 12, $from);
    $test->github->commit('Change things (#12)', 'main');
    foreach ([13, 14, 15] as $number) {
        $approved($test, $number, $from);
    }
};

/** The PRs werkbuch brought `main` into, by number. */
$updatedPrs = fn (TestCase $test): array => array_map(fn (array $merge) => AgentThread::query()->where('branch', $merge['base'])->sole()->pr_number, $test->github->mergedInto);

/** GitHub tells of the commit werkbuch made in PR `$number` and its CI is green: it merges. */
$greenUpdate = function (TestCase $test, int $number) use ($strandOf, $pr, $ci): void {
    $updated = $test->github->branches[$strandOf($number)->branch];
    $pr($test, 'synchronize', $updated, $number);
    $ci($test, $updated, 'success', 3_100_000 + $number);
};

it('brings the base into one approved PR of a repo at a time and the next once it merged', function () use ($three, $updatedPrs, $greenUpdate, $strandOf) {
    $three($this);

    // only #13 got `main`; #14 and #15 wait, their items say behind which PR
    expect($updatedPrs($this))->toBe([13])
        ->and(array_column($this->github->merges, 'number'))->toBe([12]);
    foreach ([14, 15] as $number) {
        $thread = $strandOf($number);
        expect($thread->merge_queued_at)->not->toBeNull()->and($thread->merge_sha)->toBeNull()
            ->and(Comment::query()->where('work_item_id', $thread->work_item_id)->latest('id')->first()->body_text)->toContain('merge queue of main behind #13');
    }
    expect($strandOf(14)->merge_queued_at->lte($strandOf(15)->merge_queued_at))->toBeTrue();

    // #13 merges at its green commit: #14 comes, #15 keeps waiting
    $greenUpdate($this, 13);
    expect(array_column($this->github->merges, 'number'))->toBe([12, 13])
        ->and($updatedPrs($this))->toBe([13, 14])
        ->and($strandOf(14)->merge_queued_at)->toBeNull()
        ->and($strandOf(15)->merge_queued_at)->not->toBeNull();

    // then #15, each time one more CI run
    $greenUpdate($this, 14);
    $greenUpdate($this, 15);
    expect(array_column($this->github->merges, 'number'))->toBe([12, 13, 14, 15])
        ->and($updatedPrs($this))->toBe([13, 14, 15])
        ->and(AgentThread::query()->pluck('status')->unique()->all())->toBe([AgentThread::MERGED]);
});

it('lets the next PR come when the one at the turn gets a red CI', function () use ($three, $updatedPrs, $strandOf, $pr, $ci, $claim) {
    $three($this);
    $updated = $this->github->branches[$strandOf(13)->branch];
    $pr($this, 'synchronize', $updated, 13);
    $ci($this, $updated, 'failure', 3_100_013);

    // the correction of #13 runs; the sweep finds nobody at the turn and #14 comes
    expect(AgentWorld::step(AgentRun::query()->findOrFail($claim($this)['id'])))->toBe('correction')
        ->and($updatedPrs($this))->toBe([13]);
    Queue::fake([MergeAgentPullRequest::class]);
    $sweep = fn () => SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test'));
    expect($sweep())->toBe(1)
        ->and($strandOf(14)->merge_sha)->toBe($strandOf(14)->head_sha);

    // its merge job is on its way: the next sweep decides nothing more; the job brings `main` into #14 alone
    expect($sweep())->toBe(0);
    Queue::assertPushed(MergeAgentPullRequest::class, 1);
    (new MergeAgentPullRequest($strandOf(14)->id, (string) $strandOf(14)->merge_sha))->handle();
    expect($updatedPrs($this))->toBe([13, 14])
        ->and($sweep())->toBe(0);
});

it('lets the next PR come when the one at its turn conflicts with the base', function () use ($three, $updatedPrs, $greenUpdate, $strandOf, $claim) {
    $three($this);
    $this->github->pulls[14] = [...$this->github->pulls[14], 'mergeable_state' => 'dirty'];

    $greenUpdate($this, 13);

    expect(AgentWorld::step(AgentRun::query()->findOrFail($claim($this)['id'])))->toBe('conflict')
        ->and($strandOf(14)->only(['merge_sha', 'conflicts']))->toBe(['merge_sha' => null, 'conflicts' => 1])
        ->and($updatedPrs($this))->toBe([13, 15]);
});

it('keeps no queue when the project merges PRs behind their base', function () use ($three, $updatedPrs) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'merge_up_to_date' => false]);

    $three($this);

    expect($updatedPrs($this))->toBe([])
        ->and(array_column($this->github->merges, 'number'))->toBe([12, 13, 14, 15])
        ->and(AgentThread::query()->whereNotNull('merge_queued_at')->exists())->toBeFalse();
});

it('merges the PRs waiting in the queue without it once the project switches it off', function () use ($three, $updatedPrs, $strandOf) {
    $three($this);
    $heads = [14 => $strandOf(14)->head_sha, 15 => $strandOf(15)->head_sha];
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'merge_up_to_date' => false]);

    // the next sweep dissolves the queue: #14 and #15 merge at their heads, without the base brought in
    expect(SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test')))->toBe(1)
        ->and(array_slice($this->github->merges, 1))->toBe([
            ['number' => 14, 'sha' => $heads[14], 'method' => 'squash'], ['number' => 15, 'sha' => $heads[15], 'method' => 'squash'],
        ])
        ->and($updatedPrs($this))->toBe([13])
        ->and(AgentThread::query()->whereNotNull('merge_queued_at')->exists())->toBeFalse()
        ->and([$strandOf(14)->status, $strandOf(15)->status])->toBe([AgentThread::MERGED, AgentThread::MERGED]);
});

it('leaves the PRs waiting in the queue alone while the one at the turn waits for its CI', function () use ($three, $updatedPrs, $strandOf, $pr) {
    $three($this);
    $updated = $this->github->branches[$strandOf(13)->branch];
    $pr($this, 'synchronize', $updated, 13);
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($updated, 'in_progress', null, 3_100_013))->assertStatus(202);
    $runs = AgentRun::query()->count();

    // quiet for longer than the sweep waits, twice: no nudge, no hold, nobody else gets `main`
    foreach ([1, 2] as $round) {
        $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
        SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test'));
    }
    expect($updatedPrs($this))->toBe([13])
        ->and(AgentRun::query()->count())->toBe($runs);
    foreach ([14, 15] as $number) {
        expect($strandOf($number)->only(['status', 'nudged_sha']))->toBe(['status' => AgentThread::OPEN, 'nudged_sha' => null]);
    }
});
