<?php

use App\Actions\Manager\QueueManagerRound;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\Agents\AgentRole;
use App\Exceptions\Problem;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\RaceConnections;

/*
 * The limit of waiting tickets (WEBU-260): two assignments of a round to the same bot at once lock their own items and
 * the project only shared, so both counted the tickets before the other one and passed. The limit locks the row of the
 * bot first: the second assignment waits, then counts the first one and is refused.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

it('makes a second assignment of a round to the same bot wait and then refuses it at the limit', function () {
    $project = Project::factory()->create();
    $klaus = AgentWorld::agent([$project], ['role' => AgentRole::Manager], 'Klaus');
    $bob = AgentWorld::agent([$project], [], 'Bob');
    // one ticket short of the limit: the bot already waits with four
    WorkItem::factory()->count(4)->create(['project_id' => $project->id, 'assignee_id' => $bob->id]);
    $round = QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
    AgentWorld::token($round);
    $actor = new Actor($klaus, Actor::VIA_API, token: PersonalAccessToken::query()->where('agent_run_id', $round->id)->firstOrFail());
    [$first, $second] = WorkItem::factory()->count(2)->create(['project_id' => $project->id])->all();
    $give = fn (WorkItem $item) => UpdateWorkItem::run($actor, $item->setConnection(null), ['assignee_id' => $bob->id]);

    // connection 1: the round gives the bot the first ticket, the transaction stays open
    RaceConnections::hold(fn () => $give($first));

    // connection 2: the second assignment waits at the bot instead of counting without the first
    RaceConnections::expectLockWait(RaceConnections::second(fn () => $give($second)), 'users');

    RaceConnections::release();
    $refused = RaceConnections::second(fn () => $give($second));

    expect($refused)->toBeInstanceOf(Problem::class)->and($refused->reason)->toBe('manager_max_waiting')
        ->and($second->fresh()->assignee_id)->toBeNull();
});
