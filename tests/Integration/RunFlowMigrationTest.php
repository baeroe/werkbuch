<?php

use App\Actions\Agents\HandleRunResult;
use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunStatus;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * The migration 2026_12_07_000100_move_run_flow_out_of_context, rolled back and run again on the migrations of the test
 * (FreshMigrations, K4): runs that wait or work when werkbuch is updated go on as before, their switches move from
 * `context` to `flow` and back (WEBU-161).
 */

const RUN_FLOW_MIGRATION = 'database/migrations/2026_12_07_000100_move_run_flow_out_of_context.php';

beforeEach(function () {
    consumers(AgentConsumer::class);
    FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    [, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
});

it('lets a run of before the update go on: its start head still tells that it pushed nothing', function () {
    UpdateWorkItem::run(actor($this->mara), $this->item, ['assignee_id' => $this->kira->id]);
    $run = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    $thread = AgentThread::query()->sole();
    $head = str_repeat('b', 40);

    // as werkbuch stored it before: the switches in the context, `kept` in the context of the cause that waits
    $this->artisan('migrate:rollback', ['--path' => RUN_FLOW_MIGRATION])->assertSuccessful();
    DB::table('agent_runs')->where('id', $run['id'])->update(['context' => json_encode(['start_head' => $head, 'source' => 'ci', 'findings' => 'old'])]);
    DB::table('agent_threads')->where('id', $thread->id)->update(['head_sha' => $head, 'pending_causes' => json_encode([[
        'cause' => ['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => null, 'head_sha' => $head],
        'context' => ['head_sha' => $head, 'source' => 'ci', 'findings' => 'CI: tests failed.', 'kept' => true], 'by' => 'werkbuch',
    ]])]);
    $this->artisan('migrate')->assertSuccessful();

    $old = AgentRun::query()->findOrFail($run['id']);
    expect($old->context)->toBe(['source' => 'ci', 'findings' => 'old'])
        ->and([$old->flow->headNoted, $old->flow->startHead])->toBe([true, $head])
        ->and($thread->fresh()->pending_causes[0])->toMatchArray(['context' => ['head_sha' => $head, 'source' => 'ci', 'findings' => 'CI: tests failed.'], 'kept' => true]);

    // the runner reports the head it started on as its commit: nothing was pushed, the findings of CI wake a correction
    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => 1, 'status' => 'succeeded', 'commit' => $head], AgentWorld::headers($this->token))->assertOk();

    $correction = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($correction['id'])->wokeBy('pull_request', 'ci'))->toBeTrue()
        ->and($correction['prompt'])->toContain('CI: tests failed.')
        ->and($thread->fresh()->only(['pending_causes', 'pushed_sha']))->toBe(['pending_causes' => null, 'pushed_sha' => null]);
});

it('lets the causes that wait for a light run of before the update wake with its end, and takes them back the way down', function () {
    AddComment::run(actor($this->mara), $this->item, ['body' => "@{$this->kira->handle} where is the footer?"]);
    $answer = AgentRun::query()->sole();
    $answer->forceFill(['status' => RunStatus::Running, 'started_at' => now()->subMinute()])->save();
    AddComment::run(actor($this->mara), $this->item, ['body' => "@{$this->kira->handle} and the header?"]);
    $waiting = $answer->fresh()->flow->pendingCauses;
    expect($waiting)->toHaveCount(1);

    $this->artisan('migrate:rollback', ['--path' => RUN_FLOW_MIGRATION])->assertSuccessful();
    $context = json_decode((string) DB::table('agent_runs')->where('id', $answer->id)->value('context'), true);
    expect($context['pending_causes'])->toBe($waiting)->and($context)->not->toHaveKeys(['superseded', 'person']);
    $this->artisan('migrate')->assertSuccessful();

    $answer = $answer->fresh();
    expect($answer->flow->pendingCauses)->toBe($waiting)->and($answer->context)->not->toHaveKey('pending_causes');
    $answer->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now(), 'result' => ['text' => 'In the shell.']])->save();
    expect(HandleRunResult::run(Actor::system(User::defaultBot(), 'test'), $answer))->toBe('woke')
        ->and(AgentRun::query()->latest('id')->first()?->causes[0]['kind'])->toBe('comment');
});
