<?php

use App\Actions\Agents\MergeThread;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\GitHub\GitHubUnavailable;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-211: werkbuch merges a PR only on the CI of its base as it is now. Two approved PRs fork from the same `main`; the
 * first merges, the second is then behind. With the setting on werkbuch merges `main` into its branch, carries the approve
 * over and merges once the CI of that commit is green; off, it merges at once as before.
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

/** A delivery of the PR of the newest strand into `main`, and the PR as GitHub answers it. */
$pr = function (TestCase $test, string $action, string $sha, int $number): void {
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch],
    ]))->assertStatus(202);
    $test->github->pulls[$number] = ['head' => ['sha' => $sha, 'ref' => $thread->branch], 'base' => ['ref' => 'main']];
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

/** PR #12 merges into `main`; PR #13, forked from the same `main`, is approved behind it (GitHub refusing what `$refuse` names). Answers the head of #13. */
$behind = function (TestCase $test, array $refuse = []) use ($approved): string {
    $from = $test->github->branches['main'];
    $first = $approved($test, 12, $from);
    expect($test->github->merges)->toBe([['number' => 12, 'sha' => $first, 'method' => 'squash']])->and($test->github->mergedInto)->toBe([]);
    $test->github->commit('Change things (#12)', 'main');
    $test->github->refuse = $refuse;

    return $approved($test, 13, $from);
};

$steps = fn () => AgentRun::query()->orderBy('id')->get()->map(AgentWorld::step(...))->all();

it('brings the base into a PR behind it and merges once the CI of that commit is green, without a review again', function () use ($behind, $pr, $ci, $steps) {
    $head = $behind($this);
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $item = WorkItem::query()->findOrFail($thread->work_item_id);

    // no merge yet: werkbuch merged `main` into the branch, the approve holds that commit, the item says why it waits
    $updated = $this->github->branches[$thread->branch];
    expect($this->github->merges)->toHaveCount(1)
        ->and($this->github->mergedInto)->toBe([['base' => $thread->branch, 'head' => 'main', 'sha' => $updated]])
        ->and($thread->fresh()->only(['status', 'merge_sha', 'review_sha', 'review_verdict']))->toBe(['status' => AgentThread::OPEN, 'merge_sha' => null, 'review_sha' => $updated, 'review_verdict' => 'approve'])
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('behind main')->toContain(substr($updated, 0, 7))
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    // GitHub tells of the new head and its CI: green merges it at that commit, no second review
    $pr($this, 'synchronize', $updated, 13);
    expect($this->github->merges)->toHaveCount(1);
    $ci($this, $updated, 'success', 3_000_100);

    expect($this->github->merges[1])->toBe(['number' => 13, 'sha' => $updated, 'method' => 'squash'])
        ->and($this->github->mergedInto)->toHaveCount(1)
        ->and($thread->fresh()->status)->toBe(AgentThread::MERGED)
        ->and($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and($steps())->toBe(['task', 'review', 'task', 'review'])
        ->and($head)->not->toBe($updated);
});

it('merges a PR behind its base at once as before when the project switched it off', function () use ($behind, $steps) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'merge_up_to_date' => false]);

    $head = $behind($this);

    expect($this->github->merges[1])->toBe(['number' => 13, 'sha' => $head, 'method' => 'squash'])
        ->and($this->github->mergedInto)->toBe([])
        ->and(AgentThread::query()->latest('id')->firstOrFail()->status)->toBe(AgentThread::MERGED)
        ->and($steps())->toBe(['task', 'review', 'task', 'review']);
});

it('runs a conflict instead of merging when the base does not merge into the branch', function () use ($behind, $claim) {
    $head = $behind($this, ['/repos/*/*/merges' => 409]);

    $conflict = $claim($this);
    expect($this->github->merges)->toHaveCount(1)
        ->and(AgentWorld::step(AgentRun::query()->findOrFail($conflict['id'])))->toBe('conflict')
        ->and(AgentRun::query()->findOrFail($conflict['id'])->head_sha)->toBe($head)
        ->and(AgentThread::query()->latest('id')->firstOrFail()->merge_sha)->toBeNull();
});

it('makes a correction instead of merging when the CI of the base in the branch is red', function () use ($behind, $pr, $ci, $claim) {
    $behind($this);
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $updated = $this->github->branches[$thread->branch];

    $pr($this, 'synchronize', $updated, 13);
    $ci($this, $updated, 'failure', 3_000_100);

    $correction = $claim($this);
    expect($this->github->merges)->toHaveCount(1)
        ->and(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('correction')
        ->and($correction['prompt'])->toContain('tests: failure')
        ->and($thread->fresh()->only(['status', 'review_sha']))->toBe(['status' => AgentThread::OPEN, 'review_sha' => null]);
});

it('holds the strand for a person when GitHub refuses to bring the base in', function () use ($behind) {
    $behind($this, ['/repos/*/*/merges' => 403]);

    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    expect($this->github->merges)->toHaveCount(1)
        ->and($thread->fresh()->only(['status', 'pause_reason', 'merge_sha']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'merge_sha' => null])
        ->and($item->assignee_id)->toBe($this->kira->owner_id)
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('#13')->toContain('main into its branch (403)');
});

it('leaves the decision for the next attempt when GitHub does not answer while it brings the base in', function () use ($approved) {
    Queue::fake([MergeAgentPullRequest::class]);
    $from = $this->github->branches['main'];
    $this->github->commit('Change things (#12)', 'main');
    $head = $approved($this, 13, $from);
    $thread = AgentThread::query()->sole();
    $this->github->silent = ['/repos/*/*/merges'];

    expect(fn () => MergeThread::run(Actor::system(User::defaultBot(), 'test'), $thread->id, $head))->toThrow(GitHubUnavailable::class);
    expect($thread->fresh()->only(['status', 'merge_sha', 'review_sha']))->toBe(['status' => AgentThread::OPEN, 'merge_sha' => $head, 'review_sha' => $head])
        ->and($this->github->merges)->toBe([]);
});

it('brings no base into the branch of a merge that is held: the item left `review` after the decision', function () use ($approved) {
    Queue::fake([MergeAgentPullRequest::class]);
    $from = $this->github->branches['main'];
    $this->github->commit('Change things (#12)', 'main');
    $head = $approved($this, 13, $from);
    $thread = AgentThread::query()->sole();
    $item = WorkItem::query()->findOrFail($thread->work_item_id);
    $comments = Comment::query()->where('work_item_id', $item->id)->count();
    $item->forceFill(['state_id' => $this->states['In Progress']])->save();

    expect(MergeThread::run(Actor::system(User::defaultBot(), 'test'), $thread->id, $head))->toBe('held')
        ->and($this->github->mergedInto)->toBe([])->and($this->github->merges)->toBe([])
        ->and($thread->fresh()->only(['merge_sha', 'review_sha']))->toBe(['merge_sha' => null, 'review_sha' => $head])
        ->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe($comments);
});

it('reviews the merge commit again when the branch moved on before werkbuch brought the base in', function () use ($approved, $pr, $ci, $claim) {
    Queue::fake([MergeAgentPullRequest::class]);
    $from = $this->github->branches['main'];
    $this->github->commit('Change things (#12)', 'main');
    $head = $approved($this, 13, $from);
    $thread = AgentThread::query()->sole();

    // a person pushes to the branch after the decision; GitHub merges `main` onto that commit, not onto the approved head
    $this->github->meanwhile = function (Request $request) use ($thread): void {
        if (str_ends_with($request->url(), '/merges') && ! isset($this->pushed)) {
            $this->pushed = $this->github->commit('A commit nobody reviewed', $thread->branch);
        }
    };
    expect(MergeThread::run(Actor::system(User::defaultBot(), 'test'), $thread->id, $head))->toBe('updated');
    $updated = $this->github->branches[$thread->branch];
    expect($this->github->commits[$updated]['parents'][0])->toBe($this->pushed)
        ->and($thread->fresh()->review_sha)->toBe($head);

    // its green CI starts a review of the merge commit and merges nothing
    $pr($this, 'synchronize', $updated, 13);
    $ci($this, $updated, 'success', 3_000_100);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($updated)
        ->and($this->github->merges)->toBe([]);
});
