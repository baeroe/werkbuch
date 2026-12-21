<?php

use App\Actions\Agents\SweepAgentThreads;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\DependabotPullRequest;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Http\Client\Request;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-295: the agents and Dependabot share the merge queue of a repo and base. werkbuch brings the base into one PR at a
 * time, a strand's or Dependabot's, and the other one comes once it merged. The agents go first: a Dependabot PR waits
 * while a strand is at the turn or waits for it. Kira's PR #12 and Dependabot's PR #7 both forked from `main` before
 * it moved on; every merge moves `main` again.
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
    $this->settings = AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'merge_dependabot' => true]);
    $this->from = $this->github->branches['main'];
    $this->github->commit('Change things (#11)', 'main');
    $this->github->meanwhile = function (Request $request): void {
        if ($request->method() === 'PUT' && preg_match('#/pulls/(\d+)/merge$#', $request->url(), $match) === 1) {
            $this->github->commit("Merged (#{$match[1]})", 'main');
        }
    };
});

$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

$ci = fn (TestCase $test, string $sha, string $conclusion) => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', $conclusion, 3_000_000 + count($test->github->commits)))->assertStatus(202);

/** A delivery of Kira's PR #12 at `$sha`, and the PR as GitHub answers it. */
$agentPr = function (TestCase $test, string $action, string $sha): void {
    $branch = AgentThread::query()->latest('id')->firstOrFail()->branch;
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, 12, [
        'author' => 'feldwerk-werkbuch[bot]', 'head' => ['ref' => $branch, 'sha' => $sha, 'label' => 'feldwerk:'.$branch],
    ]))->assertStatus(202);
    $test->github->pulls[12] = [...$test->github->pulls[12] ?? [], 'head' => ['sha' => $sha, 'ref' => $branch], 'base' => ['ref' => 'main']];
};

/** Kira works an item, opens PR #12 from the `main` before, CI is green and the review approves. */
$approved = function (TestCase $test) use ($claim, $finish, $agentPr, $ci): void {
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    UpdateWorkItem::run(actor(User::factory()->admin()->create()), $item, ['assignee_id' => $test->kira->id]);
    $task = $claim($test);
    $head = $test->github->commit('Work #12', AgentThread::query()->latest('id')->firstOrFail()->branch, [$test->from]);
    $agentPr($test, 'opened', $head);
    $finish($test, $task, ['commit' => $head]);
    $ci($test, $head, 'success');
    $finish($test, $claim($test), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
};

/** The strand of #12 got a new head (the commit werkbuch made): GitHub tells, and its CI ends with `$conclusion`. */
$agentCi = function (TestCase $test, string $conclusion) use ($agentPr, $ci): void {
    $head = $test->github->branches[AgentThread::query()->sole()->branch];
    $agentPr($test, 'synchronize', $head);
    $ci($test, $head, $conclusion);
};

/** Dependabot's PR #7 from the `main` before, a patch update: opened, or at a new head of its branch. */
$dependabotPr = function (TestCase $test, string $action): void {
    $branch = 'dependabot/npm_and_yarn/pkg-7';
    if ($action === 'opened') {
        $test->github->commit("Bump pkg-7 from 2.0.0 to 2.1.0\n\n---\nupdated-dependencies:\n- dependency-name: pkg-7\n  update-type: version-update:semver-patch\n...\n", $branch, [$test->from]);
    }
    $head = ['ref' => $branch, 'sha' => $test->github->branches[$branch], 'label' => "feldwerk:{$branch}"];
    $payload = FakeGitHub::pullRequest($action, 7, ['author' => 'dependabot[bot]', 'title' => 'Bump pkg-7 from 2.0.0 to 2.1.0', 'head' => $head]);
    FakeGitHub::deliver($test, 'pull_request', $payload)->assertStatus(202);
    $test->github->pulls[7] = $payload['pull_request'];
};

$dependabotCi = fn (TestCase $test, string $conclusion) => $ci($test, $test->github->branches['dependabot/npm_and_yarn/pkg-7'], $conclusion);

/** The branches werkbuch brought `main` into, in order. */
$updated = fn (TestCase $test): array => array_map(fn (array $merge) => str_starts_with($merge['base'], 'dependabot/') ? 7 : 12, $test->github->mergedInto);

$merged = fn (TestCase $test): array => array_column($test->github->merges, 'number');

it('brings the base into the approved PR of the agent alone and into the green Dependabot PR once that merged', function () use ($approved, $agentCi, $dependabotPr, $dependabotCi, $updated, $merged) {
    $dependabotPr($this, 'opened');
    $approved($this);
    $dependabotCi($this, 'success');

    // #12 is at the turn: #7 waits for it
    expect($updated($this))->toBe([12])
        ->and($merged($this))->toBe([])
        ->and(DependabotPullRequest::query()->sole()->merge_queued_at)->not->toBeNull();

    // #12 merges at its green commit, `main` moves: now #7 gets it
    $agentCi($this, 'success');
    expect($merged($this))->toBe([12])
        ->and($updated($this))->toBe([12, 7])
        ->and(DependabotPullRequest::query()->sole()->only(['merge_queued_at', 'base_merge_sha']))->toBe(['merge_queued_at' => null, 'base_merge_sha' => $this->github->branches['dependabot/npm_and_yarn/pkg-7']]);

    $dependabotPr($this, 'synchronize');
    $dependabotCi($this, 'success');
    expect($merged($this))->toBe([12, 7])->and($updated($this))->toBe([12, 7]);
});

it('lets the approved PR of the agent wait behind the Dependabot PR at the turn and brings the base into it after that merge', function () use ($approved, $agentCi, $dependabotPr, $dependabotCi, $updated, $merged) {
    $dependabotPr($this, 'opened');
    $dependabotCi($this, 'success');
    $approved($this);

    // #7 got `main` first: #12 waits behind it, the sweep leaves it there
    $strand = AgentThread::query()->sole();
    expect($updated($this))->toBe([7])
        ->and($strand->merge_queued_at)->not->toBeNull()
        ->and(Comment::query()->where('work_item_id', $strand->work_item_id)->latest('id')->first()->body_text)->toContain('merge queue of main behind #7')
        ->and(SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test')))->toBe(0)
        ->and($updated($this))->toBe([7]);

    // #7 merges at its green commit: #12 comes at once
    $dependabotPr($this, 'synchronize');
    $dependabotCi($this, 'success');
    expect($merged($this))->toBe([7])->and($updated($this))->toBe([7, 12]);

    $agentCi($this, 'success');
    expect($merged($this))->toBe([7, 12]);
});

it('lets the waiting Dependabot PR go on in the sweep once the strand at the turn left it with a red CI', function () use ($approved, $agentCi, $dependabotPr, $dependabotCi, $updated, $claim) {
    $dependabotPr($this, 'opened');
    $approved($this);
    $dependabotCi($this, 'success');
    expect($updated($this))->toBe([12]);

    // the commit of #12 is red: a correction runs, nobody is at the turn, and the sweep lets #7 go on
    $agentCi($this, 'failure');
    expect(AgentWorld::step(AgentRun::query()->findOrFail($claim($this)['id'])))->toBe('correction')
        ->and($updated($this))->toBe([12]);
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test'));
    expect($updated($this))->toBe([12, 7])
        ->and(DependabotPullRequest::query()->sole()->merge_queued_at)->toBeNull();
});

it('lets the waiting strand get the base once the Dependabot PR at the turn moves to another head or gets a red CI there', function (string $leaves) use ($approved, $dependabotPr, $dependabotCi, $updated) {
    $dependabotPr($this, 'opened');
    $dependabotCi($this, 'success');
    $approved($this);
    expect($updated($this))->toBe([7]);

    if ($leaves === 'rebase') {
        // Dependabot rebases over the commit werkbuch made: #7 is no longer at the turn, the sweep lets #12 come
        $this->github->commit('Bump pkg-7 (rebased)', 'dependabot/npm_and_yarn/pkg-7', [$this->github->branches['main']]);
        $dependabotPr($this, 'synchronize');
        expect(DependabotPullRequest::query()->sole()->base_merge_sha)->toBeNull();
        SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test'));
    } else {
        // red CI at the commit werkbuch made: #7 goes to the lead, #12 comes at once
        $dependabotPr($this, 'synchronize');
        $dependabotCi($this, 'failure');
        expect(DependabotPullRequest::query()->sole()->held_reason)->toBe('ci');
    }

    expect($updated($this))->toBe([7, 12]);
})->with(['rebase', 'red CI']);

it('lets a waiting Dependabot PR that went to the lead meanwhile out of the queue for good', function () use ($approved, $agentCi, $dependabotPr, $dependabotCi, $updated) {
    $dependabotPr($this, 'opened');
    $approved($this);
    $dependabotCi($this, 'success');
    expect(DependabotPullRequest::query()->sole()->merge_queued_at)->not->toBeNull();

    // Dependabot pushes a head whose CI is red: #7 goes to the lead while it waits
    $this->github->commit("Bump pkg-7 from 2.0.0 to 2.1.1\n\n---\nupdated-dependencies:\n- dependency-name: pkg-7\n  update-type: version-update:semver-patch\n...\n", 'dependabot/npm_and_yarn/pkg-7', [$this->from]);
    $dependabotPr($this, 'synchronize');
    $dependabotCi($this, 'failure');

    // #12 merges: the queue of the strands empties, #7 is looked at once and stays with the lead; the sweep wakes it no more
    $agentCi($this, 'success');
    expect(DependabotPullRequest::query()->sole()->only(['held_reason', 'merge_queued_at']))->toBe(['held_reason' => 'ci', 'merge_queued_at' => null])
        ->and(SweepAgentThreads::run(Actor::system(User::defaultBot(), 'test')))->toBe(0)
        ->and($updated($this))->toBe([12]);
});

it('keeps no shared queue when the project merges PRs behind their base', function () use ($approved, $dependabotPr, $dependabotCi, $updated, $merged) {
    $this->settings->forceFill(['merge_up_to_date' => false])->save();
    $dependabotPr($this, 'opened');
    $approved($this);
    $dependabotCi($this, 'success');

    // the agent merges as it is, Dependabot's PR still gets the base on its own
    expect($merged($this))->toBe([12])->and($updated($this))->toBe([7]);
});
