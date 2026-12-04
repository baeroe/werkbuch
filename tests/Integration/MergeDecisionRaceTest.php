<?php

use App\Actions\Agents\ApproveAndMerge;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Jobs\MergeAgentPullRequest;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\Actor;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\RaceConnections;

/*
 * The merge of a strand is decided once per head commit (spec 7.2): the end of the review and the last green check
 * may decide at the same time; the second waits for the lock of the item and finds the merge decided. A person who
 * moves the item off review at the same time holds the merge (Agenten 7.1): the decision waits for the item and finds it
 * moved.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

/** An item on review with an agent, its strand at a PR whose head has an approve and green CI. */
$world = function (): array {
    $project = Project::factory()->create();
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $states['In Progress'], 'review' => $states['Pending'], 'correction' => $states['Todo'], 'merged' => $states['Done'],
    ]])->save();
    $agent = AgentWorld::agent([$project]);
    $item = WorkItem::factory()->create(['project_id' => $project->id, 'state_id' => $states['Pending'], 'assignee_id' => $agent->id]);
    $sha = str_repeat('b', 40);
    $thread = AgentThread::factory()->create(['bot_id' => $agent->id, 'project_id' => $project->id, 'work_item_id' => $item->id, 'repository_github_id' => 700_000_001,
        'pr_number' => 12, 'head_sha' => $sha, 'review_sha' => $sha, 'review_verdict' => 'approve']);
    $link = WorkItemLink::factory()->create(['work_item_id' => $item->id, 'number' => 12, 'head_sha' => $sha, 'thread_id' => $thread->id]);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => $sha]);

    return [$item, $thread, $states, $sha];
};

it('merges a thread once when two decide at the same time', function () use ($world) {
    Queue::fake([MergeAgentPullRequest::class]);
    [, $thread, , $sha] = $world();
    $bot = fn () => Actor::system(User::defaultBot(), 'test');

    // the review decides and holds its transaction open ...
    RaceConnections::hold(fn () => ApproveAndMerge::run($bot(), $thread));

    // ... the last check decides too: it waits for the item, then finds the merge of this commit decided
    RaceConnections::releaseBeforeLock('work_items');
    $second = RaceConnections::second(fn () => ApproveAndMerge::run($bot(), $thread));

    expect($second)->toBeFalse()
        ->and(AgentThread::query()->find($thread->id)?->merge_sha)->toBe($sha);
    Queue::assertPushed(MergeAgentPullRequest::class, 1);
});

it('decides no merge while a person moves the item off review at the same time', function () use ($world) {
    Queue::fake([MergeAgentPullRequest::class]);
    [$item, $thread, $states] = $world();
    $person = User::factory()->admin()->create();

    // a person moves the item to „In Progress“ and holds the transaction open ...
    RaceConnections::hold(fn () => UpdateWorkItem::run(actor($person), $item, ['state_id' => $states['In Progress']]));

    // ... the last check decides: it waits for the item, then finds it off review
    RaceConnections::releaseBeforeLock('work_items');
    $second = RaceConnections::second(fn () => ApproveAndMerge::run(Actor::system(User::defaultBot(), 'test'), $thread));

    expect($second)->toBeFalse()
        ->and(AgentThread::query()->find($thread->id)?->merge_sha)->toBeNull()
        ->and(WorkItem::query()->find($item->id)?->state_id)->toBe($states['In Progress']);
    Queue::assertNotPushed(MergeAgentPullRequest::class);
});
