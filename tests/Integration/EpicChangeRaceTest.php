<?php

use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\WakeAgent;
use App\Domain\Agents\RunStatus;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\RaceConnections;

/*
 * WEBU-121, spec Agenten 8, 3: a change of someone else at a child while the session at the epic ends is not lost.
 * The cause `epic` waits at the row of the run the end of the session holds; under its lock it finds the run ended and
 * queues a run of its own instead of waiting at the strand for an end that already came.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

it('wakes the epic again when a child changes while its session ends', function () {
    $project = Project::factory()->create();
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done'],
    ]])->save();
    $agent = AgentWorld::agent([$project]);
    $epic = WorkItem::factory()->for($project)->epic()->create(['state_id' => $states['In Progress'], 'assignee_id' => $agent->id]);
    $form = WorkItem::factory()->for($project)->childOf($epic)->create(['state_id' => $states['Cancelled']]);
    $strand = AgentThread::factory()->create(['bot_id' => $agent->id, 'project_id' => $project->id, 'work_item_id' => $epic->id, 'per_child' => true]);
    $session = AgentWorld::run($agent, $epic, 'task', ['thread_id' => $strand->id, 'light' => true, 'status' => RunStatus::Running, 'started_at' => now()]);
    $system = Actor::system(User::defaultBot(), 'test');

    // the session ends (the run row locked, as FinishRun holds it) while the change wakes the epic
    RaceConnections::hold(fn () => AgentRun::query()->lockForUpdate()->findOrFail($session->id)->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save());
    RaceConnections::releaseBeforeLock('agent_runs');
    $woke = RaceConnections::second(fn () => WakeAgent::run($system, WorkItem::query()->findOrFail($epic->id), User::query()->findOrFail($agent->id), ['kind' => 'epic', 'keys' => [$form->key]]));

    expect($woke)->toBeInstanceOf(AgentRun::class)->and($woke->causes)->toBe([['kind' => 'epic', 'keys' => [$form->key]]])
        ->and($strand->fresh()->pending_causes)->toBeNull();

    // the end of the session finds the run that waits: it queues no second one
    HandleRunResult::run($system, $session->fresh());
    expect(AgentRun::query()->where('work_item_id', $epic->id)->whereIn('status', ['queued', 'waiting'])->sole()->id)->toBe($woke->id);
});
