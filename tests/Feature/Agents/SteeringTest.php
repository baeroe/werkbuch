<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Comments\AddComment;
use App\Actions\Comments\EditComment;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunType;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\Comment;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\AgentFlow;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * Steering a running code run by a comment (WEBU-95, A808): the comment of a person goes to the run that works at its
 * item, the heartbeat brings it to the runner once, the runner confirms it; what the run never took becomes a
 * correction.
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
    $this->item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
});

/** Mara gives the item to Kira, the runner claims the task: it runs. */
$start = function (TestCase $test): array {
    UpdateWorkItem::run(actor($test->mara), $test->item, ['assignee_id' => $test->kira->id]);

    return $test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run');
};

/** A heartbeat of the runner. */
$beat = fn (TestCase $test, array $run, array $more = []) => $test->postJson("/api/runner/runs/{$run['id']}/heartbeat", ['attempt' => $run['attempt'], ...$more], AgentWorld::headers($test->token))->assertOk();

it('hands a comment to the running task, the heartbeat brings it once and the runner confirms it', function () use ($start, $beat) {
    $run = $start($this);
    $comment = AddComment::run(actor($this->mara), $this->item, ['body' => 'Please also update **the docs**.']);

    expect(AgentRun::query()->count())->toBe(1)->and($comment->fresh()->steer_run_id)->toBe($run['id']);

    // a runner that cannot steer gets nothing; one that can gets the comment until it confirms it
    expect($beat($this, $run)->json('steer'))->toBe([]);
    $steer = $beat($this, $run, ['steer' => true])->json('steer');
    expect($steer)->toBe([['id' => $comment->id, 'author' => 'Mara', 'body' => 'Please also update **the docs**.']])
        ->and($beat($this, $run, ['steer' => true])->json('steer'))->toHaveCount(1);

    $beat($this, $run, ['steer' => true, 'steered' => [strtoupper($comment->id)]]);
    $beat($this, $run, ['steer' => true, 'steered' => [$comment->id]]);
    expect($beat($this, $run, ['steer' => true])->json('steer'))->toBe([])
        ->and($comment->fresh()->steered_at)->not->toBeNull()
        ->and(AgentRunEvent::query()->where('run_id', $run['id'])->where('kind', 'system')->pluck('text')->all())->toBe(['Comment of Mara handed to the agent']);

    // the browser and the API see which run took it
    $this->actingAs($this->mara)->getJson("/api/v1/work-items/{$this->item->id}/comments")->assertOk()
        ->assertJsonPath('data.0.steered_run_id', $run['id']);

    // nothing missed: the end goes on as before
    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => 1, 'status' => 'succeeded', 'commit' => str_repeat('a', 40)], AgentWorld::headers($this->token))->assertOk();
    expect(AgentRun::query()->wokeBy('pull_request')->count())->toBe(0);
});

it('wakes the agent with the comments a run ended without taking', function () use ($start) {
    $run = $start($this);
    AddComment::run(actor($this->mara), $this->item, ['body' => 'Use the office number.']);

    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => 1, 'status' => 'succeeded', 'commit' => str_repeat('a', 40)], AgentWorld::headers($this->token))->assertOk();

    expect($this->item->fresh()->state_id)->toBe($this->states['Todo']);
    $correction = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentWorld::step(AgentRun::query()->findOrFail($correction['id'])))->toBe('comment')
        ->and($correction['prompt'])->toContain('People wrote these comments while the last run worked')->toContain('Mara: Use the office number.');
});

it('keeps the findings of CI that waited at the strand in that correction when the run pushed nothing', function () use ($start) {
    $run = $start($this);
    $head = str_repeat('b', 40);
    $thread = AgentRun::query()->findOrFail($run['id'])->thread;
    $thread->forceFill(['head_sha' => $head, 'pending_causes' => [['cause' => ['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => null, 'head_sha' => $head], 'context' => ['head_sha' => $head, 'source' => 'ci', 'findings' => 'CI: tests failed.'], 'by' => 'werkbuch']]])->save();
    AgentRun::query()->whereKey($run['id'])->update(['flow' => json_encode(['start_head' => $head])]);
    AddComment::run(actor($this->mara), $this->item, ['body' => 'Use the office number.']);

    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => 1, 'status' => 'succeeded'], AgentWorld::headers($this->token))->assertOk();

    $correction = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($correction['id'])->wokeBy('pull_request', 'ci'))->toBeTrue()
        ->and($correction['prompt'])->toContain('Mara: Use the office number.')->toContain('CI: tests failed.')
        ->and($thread->fresh()->pending_causes)->toBeNull();
});

it('keeps the findings of CI in that correction when the run reports the head it started on as its commit', function () use ($start) {
    $run = $start($this);
    $head = str_repeat('b', 40);
    $thread = AgentRun::query()->findOrFail($run['id'])->thread;
    $thread->forceFill(['head_sha' => $head, 'pending_causes' => [['cause' => ['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => null, 'head_sha' => $head], 'context' => ['head_sha' => $head, 'source' => 'ci', 'findings' => 'CI: tests failed.'], 'by' => 'werkbuch']]])->save();
    AgentRun::query()->whereKey($run['id'])->update(['flow' => json_encode(['start_head' => $head])]);
    AddComment::run(actor($this->mara), $this->item, ['body' => 'Use the office number.']);

    // a worktree behind its branch pulled the head of the PR and reports it as new (WEBU-105): nothing was pushed
    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => 1, 'status' => 'succeeded', 'commit' => $head], AgentWorld::headers($this->token))->assertOk();

    $correction = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect($correction['prompt'])->toContain('Mara: Use the office number.')->toContain('CI: tests failed.')
        ->and($thread->fresh()->only(['pending_causes', 'pushed_sha']))->toBe(['pending_causes' => null, 'pushed_sha' => null]);
});

it('never steers by a comment of a bot, an edit, a reader or a comment that answers a run', function () use ($start, $beat) {
    $run = $start($this);
    $other = AgentWorld::agent([$this->project], [], 'Otto');
    $reader = memberOf($this->project, ProjectRole::Viewer, ['name' => 'Rita']);

    AddComment::run(actor($other), $this->item, ['body' => 'I am a bot.']);
    AddComment::run(actor($reader), $this->item, ['body' => 'I only read.']);
    DB::transaction(fn () => AgentFlow::comment($this->kira, $this->item, 'An answer.', $run['id']));
    $mine = AddComment::run(actor($this->mara), $this->item, ['body' => 'Before.']);
    Comment::query()->whereKey($mine->id)->update(['steer_run_id' => null]);
    EditComment::run(actor($this->mara), $mine, ['body' => 'After the edit.']);

    expect(Comment::query()->whereNotNull('steer_run_id')->count())->toBe(0)
        ->and($beat($this, $run, ['steer' => true])->json('steer'))->toBe([]);
});

it('steers by a mention of the bot of the strand and asks another bot as before', function () use ($start, $beat) {
    $run = $start($this);
    $otto = AgentWorld::agent([$this->project], [], 'Otto');

    $steering = AddComment::run(actor($this->mara), $this->item, ['body' => "@{$this->kira->handle} please rename it"]);
    AddComment::run(actor($this->mara), $this->item, ['body' => "@{$otto->handle} what do you think?"]);

    expect($steering->fresh()->steer_run_id)->toBe($run['id'])
        ->and(AgentRun::query()->wokeBy('comment')->pluck('bot_id')->all())->toBe([$otto->id])
        ->and($beat($this, $run, ['steer' => true])->json('steer'))->toHaveCount(1);
});

it('steers nothing without a running code run: a mention asks as before', function () {
    $comment = AddComment::run(actor($this->mara), $this->item, ['body' => 'Just a note.']);
    $mention = AddComment::run(actor($this->mara), $this->item, ['body' => "@{$this->kira->handle} where is the footer?"]);

    expect($comment->fresh()->steer_run_id)->toBeNull()
        ->and(AgentRun::query()->sole()->only(['type', 'causes', 'light']))->toBe(['type' => RunType::Work, 'causes' => [['kind' => 'comment', 'comment_ids' => [$mention->id]]], 'light' => true]);
});

it('refuses a heartbeat with confirmations that are no list of IDs', function () use ($start) {
    $run = $start($this);

    $this->postJson("/api/runner/runs/{$run['id']}/heartbeat", ['attempt' => 1, 'steered' => 'all'], AgentWorld::headers($this->token))->assertUnprocessable();
    $this->postJson("/api/runner/runs/{$run['id']}/heartbeat", ['attempt' => 1, 'steer' => 'yes'], AgentWorld::headers($this->token))->assertUnprocessable();
});

it('steers by a comment of a bot switched on to wake agents with its own token, the log names the bot (WEBU-188)', function () use ($start, $beat) {
    $run = $start($this);
    $send = function (bool $wakes, string $name) {
        $bot = User::factory()->bot($this->mara)->create(['name' => $name, 'wakes_agents' => $wakes]);
        app(RoleAssignments::class)->setProjectRole($bot, $this->project, ProjectRole::Member);
        app('auth')->forgetGuards();

        return $this->withToken(apiToken($bot, ['read', 'write']))->postJson("/api/v1/work-items/{$this->item->id}/comments", ['body' => 'Use the office number.'])->assertCreated()->json('data.id');
    };

    $off = $send(false, 'Max');
    $on = $send(true, 'Lea');
    expect(Comment::query()->findOrFail($off)->steer_run_id)->toBeNull()
        ->and(Comment::query()->findOrFail($on)->steer_run_id)->toBe($run['id']);

    app('auth')->forgetGuards();
    $beat($this, $run, ['steer' => true, 'steered' => [$on]]);
    expect(AgentRunEvent::query()->where('run_id', $run['id'])->where('kind', 'system')->pluck('text')->all())->toBe(['Comment of Lea handed to the agent']);
    $this->actingAs($this->mara)->getJson("/api/v1/work-items/{$this->item->id}/comments")->assertOk()
        ->assertJsonPath('data.1.steered_run_id', $run['id']);
});
