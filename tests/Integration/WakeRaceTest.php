<?php

use App\Actions\Agents\WakeAgent;
use App\Domain\Agents\WokeBy;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\RaceConnections;

/*
 * WEBU-120, spec Agenten 4.2: two causes that come at once make one run of work for the ticket and the bot, with both
 * causes: the second waits at the row of the item and finds the run the first queued.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

it('makes one run with both causes when two causes come at once', function () {
    $project = Project::factory()->create();
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done'],
    ]])->save();
    $agent = AgentWorld::agent([$project]);
    $item = WorkItem::factory()->for($project)->create(['state_id' => $states['Todo'], 'assignee_id' => $agent->id]);
    $wake = fn (array $cause) => fn () => WakeAgent::run(Actor::system(User::defaultBot(), 'test'), WorkItem::query()->findOrFail($item->id), User::query()->findOrFail($agent->id), $cause, [], WokeBy::Person);

    RaceConnections::hold($wake(['kind' => 'assigned']));
    RaceConnections::expectLockWait(RaceConnections::second($wake(['kind' => 'comment', 'comment_ids' => ['c1']])), 'work_items');
    RaceConnections::release();
    RaceConnections::second($wake(['kind' => 'comment', 'comment_ids' => ['c1']]));

    expect(AgentRun::query()->sole()->causes)->toBe([['kind' => 'assigned'], ['kind' => 'comment', 'comment_ids' => ['c1']]]);
});
