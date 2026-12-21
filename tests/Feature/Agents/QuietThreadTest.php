<?php

use App\Actions\Agents\SweepAgentThreads;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Jobs\MergeAgentPullRequest;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\Actor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * A strand on `review` whose CI finished while no delivery reached the flow (WEBU-222): the sweep nudges it once per
 * head after it stayed quiet, and gives it to a person when it stays quiet after that.
 */

beforeEach(function () {
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => User::factory()->admin()->create()->id])->save();
    $this->system = Actor::system(User::defaultBot(), 'test');
    FakeGitHub::connected();
    FakeGitHub::link($this->project);
    Log::spy();
});

/** A strand of Kira on `review` with PR 12 at head `a…`, its CI of one check in this conclusion (null: still running). */
$quiet = function (?string $conclusion = 'success', array $attributes = []): AgentThread {
    $item = WorkItem::factory()->for(test()->project)->create(['state_id' => test()->states['Pending'], 'assignee_id' => test()->kira->id]);
    $thread = AgentThread::factory()->create([
        'bot_id' => test()->kira->id, 'project_id' => test()->project->id, 'work_item_id' => $item->id,
        'repository_github_id' => 700_000_001, 'pr_number' => 12, 'head_sha' => str_repeat('a', 40), ...$attributes,
    ]);
    $link = WorkItemLink::factory()->create(['work_item_id' => $item->id, 'number' => 12, 'thread_id' => $thread->id, 'head_seen_at' => now()]);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 1, 'name' => 'tests', 'status' => $conclusion === null ? 'in_progress' : 'completed',
        'conclusion' => $conclusion, 'head_sha' => $link->head_sha]);

    return $thread;
};

$number = fn (AgentThread $thread) => WorkItem::query()->findOrFail($thread->work_item_id)->number;

$reviews = fn () => AgentRun::query()->where('type', RunType::Review->value)->count();

it('starts the review of a green head no delivery brought, once, after the strand stayed quiet', function () use ($quiet, $reviews, $number) {
    $thread = $quiet();

    expect(SweepAgentThreads::run($this->system))->toBe(0);
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($reviews())->toBe(1)
        ->and(AgentRun::query()->sole()->head_sha)->toBe(str_repeat('a', 40))
        ->and($thread->fresh()->nudged_sha)->toBe(str_repeat('a', 40));
    Log::shouldHaveReceived('warning')->with("Strand {$thread->id} (WEBU-{$number($thread)}, PR 12): nudged at aaaaaaa (review).")->once();

    // the review waits: nothing more
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and($reviews())->toBe(1);
});

it('starts one correction of a red head no delivery brought', function () use ($quiet) {
    $quiet('failure');

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(AgentRun::query()->wokeBy('pull_request', 'ci')->sole()->head_sha)->toBe(str_repeat('a', 40));
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and(AgentRun::query()->count())->toBe(1);
});

it('merges a head whose approve the strand holds', function () use ($quiet, $number) {
    Queue::fake([MergeAgentPullRequest::class]);
    $thread = $quiet('success', ['review_sha' => str_repeat('a', 40), 'review_verdict' => 'approve']);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($thread->fresh()->merge_sha)->toBe(str_repeat('a', 40))
        ->and(AgentRun::query()->count())->toBe(0);
    Queue::assertPushed(MergeAgentPullRequest::class, 1);
    Log::shouldHaveReceived('warning')->with("Strand {$thread->id} (WEBU-{$number($thread)}, PR 12): nudged at aaaaaaa (merge).")->once();

    // a merge decided for the head is its job's: the sweep leaves it
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0);
});

it('gives a strand that stays quiet after its nudge to the responsible person, once', function () use ($quiet, $number) {
    $thread = $quiet();
    // a review of this head ended without a verdict: no second one (Grenzen)
    AgentRun::factory()->step('review')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $thread->work_item_id, 'thread_id' => $thread->id,
        'status' => RunStatus::Succeeded, 'finished_at' => now(), 'head_sha' => str_repeat('a', 40), 'repository_github_id' => 700_000_001, 'pr_number' => 12]);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(AgentRun::query()->count())->toBe(1)
        ->and($thread->fresh()->status)->toBe(AgentThread::OPEN);
    expect(SweepAgentThreads::run($this->system))->toBe(0);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and(WorkItem::query()->findOrFail($thread->work_item_id)->fresh()->assignee_id)->toBe($this->kira->owner_id)
        ->and(Comment::query()->where('work_item_id', $thread->work_item_id)->sole()->body_text)->toContain(__('agents.comment.stuck', ['sha' => 'aaaaaaa']));
    Log::shouldHaveReceived('warning')->with("Strand {$thread->id} (WEBU-{$number($thread)}, PR 12): still quiet at aaaaaaa after its nudge, held for a person.")->once();

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and(Comment::query()->count())->toBe(1);
});

it('leaves strands alone that hold, wait, move or are not werkbuch\'s turn', function (Closure $case) use ($quiet) {
    $thread = $case($quiet);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and($thread->fresh()->nudged_sha)->toBeNull()
        ->and(AgentRun::query()->where('created_at', '>', now()->subMinute())->count())->toBe(0);
})->with([
    'paused' => [fn (Closure $quiet) => $quiet('success', ['status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person'])],
    'a draft' => [fn (Closure $quiet) => $quiet('success', ['pr_draft' => true])],
    // a day after its head came, so the sweep asks GitHub no more (WEBU-209, WEBU-210) and would count only a nudge
    'CI still running' => [function (Closure $quiet) {
        $thread = $quiet(null);
        WorkItemLink::query()->update(['head_seen_at' => now()->subDay()]);

        return $thread;
    }],
    // someone stopped it for a reason (WEBU-287): neither nudged nor held as stuck
    'CI cancelled' => [fn (Closure $quiet) => $quiet('cancelled')],
    'a reported commit on its way' => [fn (Closure $quiet) => $quiet('success', ['pushed_sha' => str_repeat('b', 40), 'pushed_at' => now()->addMinutes(SweepAgentThreads::QUIET_MINUTES)])],
    'a merge of the head decided' => [fn (Closure $quiet) => $quiet('success', ['merge_sha' => str_repeat('a', 40)])],
    'the item not on review' => [function (Closure $quiet) {
        $thread = $quiet();
        WorkItem::query()->findOrFail($thread->work_item_id)->forceFill(['state_id' => test()->states['In Progress']])->save();

        return $thread;
    }],
    'the item with a person' => [function (Closure $quiet) {
        $thread = $quiet();
        WorkItem::query()->findOrFail($thread->work_item_id)->forceFill(['assignee_id' => test()->kira->owner_id])->save();

        return $thread;
    }],
    'a guard' => [function (Closure $quiet) {
        ProjectRepository::query()->update(['guard_detected_at' => now()]);

        return $quiet();
    }],
    'an epic with children at work' => [function (Closure $quiet) {
        $thread = $quiet();
        WorkItem::query()->findOrFail($thread->work_item_id)->forceFill(['type_id' => WorkItem::factory()->for(test()->project)->epic()->create()->type_id])->save();
        WorkItem::factory()->for(test()->project)->childOf(WorkItem::query()->findOrFail($thread->work_item_id))->create();

        return $thread;
    }],
    'a run that waits' => [function (Closure $quiet) {
        $thread = $quiet();
        AgentRun::factory()->step('comment')->create(['bot_id' => test()->kira->id, 'project_id' => test()->project->id, 'work_item_id' => $thread->work_item_id, 'thread_id' => $thread->id,
            'status' => RunStatus::Waiting]);

        return $thread;
    }],
]);

it('waits until nothing of the strand moved for a while', function () use ($quiet, $reviews) {
    $thread = $quiet();
    $this->travel(SweepAgentThreads::QUIET_MINUTES - 1)->minutes();

    // a run ended, the item changed, a check came: each starts the quiet anew
    foreach ([
        fn () => AgentRun::factory()->step('comment')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $thread->work_item_id, 'thread_id' => $thread->id,
            'status' => RunStatus::Succeeded, 'finished_at' => now()]),
        fn () => WorkItem::query()->findOrFail($thread->work_item_id)->touch(),
        fn () => WorkItemLinkCheck::query()->first()->touch(),
        fn () => $thread->touch(),
    ] as $move) {
        $this->travel(2)->minutes();
        $move();
        $this->travel(SweepAgentThreads::QUIET_MINUTES - 1)->minutes();
        expect(SweepAgentThreads::run($this->system))->toBe(0);
    }

    $this->travel(2)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($reviews())->toBe(1);
});
