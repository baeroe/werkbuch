<?php

use App\Actions\AgentRuns\CancelRun;
use App\Actions\AgentRuns\ClaimRun;
use App\Actions\AgentRuns\ReapLostRuns;
use App\Actions\AgentRuns\RetryRun;
use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Support\Actor;
use App\Support\RunQueue;
use Tests\Support\AgentWorld;

/*
 * A run that failed with a transient error (rate limit, overload, 5xx, no connection) waits and runs again in its
 * strand, at most Protocol::MAX_RETRIES times; after that, or for a permanent error, it fails as before (WEBU-96).
 */

beforeEach(function () {
    $this->project = Project::factory()->create();
    $this->agent = AgentWorld::agent([$this->project]);
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->thread = AgentThread::factory()->create(['bot_id' => $this->agent->id, 'project_id' => $this->project->id]);
});

$system = fn () => Actor::system(User::defaultBot(), 'test');
$claim = fn () => test()->postJson('/api/runner/claim', [], AgentWorld::headers(test()->token))->assertOk()->json('run');
$finish = fn (AgentRun $run, array $body, int $attempt = 1) => test()->postJson("/api/runner/runs/{$run->id}/result", ['attempt' => $attempt, ...$body], AgentWorld::headers(test()->token));
$transient = ['status' => 'failed', 'error' => 'claude: API Error: 529 Overloaded', 'error_kind' => 'transient', 'session_id' => 'sess-7'];

it('puts a run with a transient error back into the queue after its backoff and runs it again in its strand', function () use ($claim, $finish, $transient) {
    $run = AgentWorld::run($this->agent, $this->project, attributes: ['thread_id' => $this->thread->id]);
    expect($claim()['id'])->toBe($run->id);
    $this->travel(5)->minutes();

    $finish($run, $transient)->assertOk()->assertExactJson(['run' => ['id' => $run->id, 'status' => 'waiting']]);
    $run->refresh();
    expect([$run->status, $run->waiting_reason, $run->retries, $run->attempt, $run->runner_id, $run->started_at, $run->finished_at, $run->error])
        ->toBe([RunStatus::Waiting, RunQueue::RETRY, 1, 1, null, null, null, 'claude: API Error: 529 Overloaded'])
        ->and($run->retry_at?->toJSON())->toBe(now()->addMinute()->toJSON())
        ->and($this->thread->fresh()->session_id)->toBe('sess-7')
        ->and(eventsOf(EventType::AgentRunFinished, $run))->toHaveCount(0)
        ->and(eventsOf(EventType::AgentRunQueued, $run)->last()->meta)->toMatchArray(['reason' => RunQueue::RETRY, 'attempt' => 1])
        ->and(AgentRunEvent::query()->where('run_id', $run->id)->sole()->text)->toBe('Transient error: claude: API Error: 529 Overloaded. Retry 1 of 3 in 1 min.');

    // no claim before retry_at; after it the same attempt with the session of its strand and a new time limit
    expect($claim())->toBeNull();
    $this->travel(61)->seconds();
    $again = $claim();
    expect([$again['id'], $again['attempt'], $again['thread']['session_id']])->toBe([$run->id, 1, 'sess-7'])
        ->and($again['deadline_at'])->toBe(now()->addMinutes(RunType::Work->timeoutMinutes(false))->toJSON());

    // the second wait is longer, the third longer still
    $finish($run, [...$transient, 'error' => 'claude: API Error: Request rejected (429).'])->assertOk();
    expect($run->fresh()->retry_at?->toJSON())->toBe(now()->addMinutes(5)->toJSON());
    expect(AgentRunEvent::query()->where('run_id', $run->id)->latest('id')->first()?->text)->toBe('Transient error: claude: API Error: Request rejected (429). Retry 2 of 3 in 5 min.');
    $this->travel(5)->minutes();
    $claim();
    $finish($run, [...$transient, 'error_kind' => 'transient'])->assertOk();
    expect([$run->fresh()->retries, $run->fresh()->retry_at?->toJSON()])->toBe([3, now()->addMinutes(15)->toJSON()]);
});

it('fails a run as before once its retries are used up', function () use ($claim, $finish, $transient) {
    $run = AgentWorld::run($this->agent, $this->project, attributes: ['thread_id' => $this->thread->id, 'retries' => Protocol::MAX_RETRIES]);
    $claim();

    $finish($run, $transient)->assertOk()->assertJsonPath('run.status', 'failed');
    expect([$run->fresh()->status, $run->fresh()->error, $run->fresh()->retries, $run->fresh()->error_kind])->toBe([RunStatus::Failed, 'claude: API Error: 529 Overloaded', 3, 'transient'])
        ->and(eventsOf(EventType::AgentRunFinished, $run)->sole()->changes['status']['new'])->toBe('failed');
});

it('fails a run with a permanent error, or one without a kind, at once', function (array $kind) use ($claim, $finish) {
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();

    $finish($run, ['status' => 'failed', 'error' => 'claude: There is an issue with the selected model', ...$kind])->assertOk()->assertJsonPath('run.status', 'failed');
    expect([$run->fresh()->retries, $run->fresh()->retry_at, $run->fresh()->error_kind])->toBe([0, null, $kind['error_kind'] ?? null]);
})->with([[['error_kind' => 'permanent']], [[]]]);

it('only retries a failure: a transient kind of another end changes nothing', function () use ($claim, $finish) {
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();

    $finish($run, ['status' => 'timed_out', 'error_kind' => 'transient'])->assertOk()->assertJsonPath('run.status', 'timed_out');
});

it('waits for the reset the CLI names, at most six hours, and for the backoff when it is past', function () use ($claim, $finish, $transient) {
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();
    $finish($run, [...$transient, 'retry_after' => now()->addHours(2)->toJSON()])->assertOk();
    expect($run->fresh()->retry_at?->toJSON())->toBe(now()->addHours(2)->toJSON())
        ->and(AgentRunEvent::query()->where('run_id', $run->id)->sole()->text)->toEndWith('in 120 min.');

    $this->travel(2)->hours();
    $claim();
    $finish($run, [...$transient, 'retry_after' => now()->addDays(3)->toJSON()])->assertOk();
    expect($run->fresh()->retry_at?->toJSON())->toBe(now()->addMinutes(Protocol::RETRY_AFTER_MAX_MINUTES)->toJSON());

    $this->travel(6)->hours();
    $claim();
    $finish($run, [...$transient, 'retry_after' => now()->subMinute()->toJSON(), 'error' => null])->assertOk();
    expect($run->fresh()->retry_at?->toJSON())->toBe(now()->addMinutes(15)->toJSON())
        ->and(AgentRunEvent::query()->where('run_id', $run->id)->latest('id')->first()?->text)->toBe('Transient error: no reason given. Retry 3 of 3 in 15 min.');
});

it('refuses an unknown kind of error or a retry time that is no date', function () use ($claim, $finish) {
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();

    $finish($run, ['status' => 'failed', 'error_kind' => 'maybe', 'retry_after' => 'soon'])->assertUnprocessable()
        ->assertJsonValidationErrors(['error_kind', 'retry_after']);
});

it('keeps the reason retry through the reaper and tells it apart from GitHub', function () use ($claim, $finish, $transient, $system) {
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();
    $finish($run, $transient)->assertOk();

    expect(ReapLostRuns::run($system())['waiting'])->toBe(1)
        ->and($run->fresh()->waiting_reason)->toBe(RunQueue::RETRY);

    $run->forceFill(['error' => ClaimRun::GITHUB_UNAVAILABLE])->save();
    RunQueue::refreshReasons();
    expect($run->fresh()->waiting_reason)->toBe(ClaimRun::GITHUB_UNAVAILABLE);

    $run->forceFill(['error' => 'claude: API Error: 529 Overloaded'])->save();
    RunQueue::refreshReasons();
    $this->travel(61)->seconds();
    RunQueue::refreshReasons();
    expect([$run->fresh()->status, $run->fresh()->waiting_reason])->toBe([RunStatus::Queued, null]);
});

it('starts a run that waits for its retry at once on „Erneut starten“, and cancels it', function () use ($claim, $finish, $transient) {
    $admin = User::factory()->admin()->create();
    $run = AgentWorld::run($this->agent, $this->project);
    $claim();
    $finish($run, $transient)->assertOk();

    $this->actingAs($admin)->postJson("/api/v1/runs/{$run->id}/retry")->assertCreated()->assertJsonPath('data.id', $run->id)->assertJsonPath('data.status', 'queued');
    expect([$run->fresh()->retry_at, $run->fresh()->retries, AgentRun::query()->count()])->toBe([null, 1, 1])
        ->and($claim()['id'])->toBe($run->id);

    $finish($run, $transient)->assertOk();
    expect(RetryRun::run(actor($admin), $run->fresh())->id)->toBe($run->id)
        ->and(CancelRun::run(actor($admin), $run->fresh())->status)->toBe(RunStatus::Canceled);
});
