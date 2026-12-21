<?php

use App\Actions\Agents\SweepAgentThreads;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Jobs\LoadPullRequestChecks;
use App\Jobs\MergeDependabotPullRequestsJob;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\DependabotPullRequest;
use App\Models\Project;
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
 * A PR without a strand whose CI finished while no delivery reached the flow (WEBU-223): the sweep looks at its head once,
 * as the delivery of its last check would. A PR of a person gets its review, a Dependabot PR lets the repo merge.
 */

beforeEach(function () {
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done']]])->save();
    $this->rita = AgentWorld::agent([$this->project], [], 'Rita');
    $this->settings = AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $this->rita->id, 'review_person_prs' => true, 'merge_dependabot' => true]);
    $this->system = Actor::system(User::defaultBot(), 'test');
    FakeGitHub::connected();
    FakeGitHub::link($this->project);
    Log::spy();
});

/** PR 7 of a person at head `a…`, its CI of one check in this conclusion (null: still running). */
$quiet = function (?string $conclusion = 'success', array $attributes = []): WorkItemLink {
    $link = WorkItemLink::factory()->create(['work_item_id' => WorkItem::factory()->for(test()->project)->create()->id, 'number' => 7, 'head_seen_at' => now(), ...$attributes]);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 1, 'name' => 'tests', 'status' => $conclusion === null ? 'in_progress' : 'completed',
        'conclusion' => $conclusion, 'head_sha' => $link->head_sha]);

    return $link;
};

$reviews = fn () => AgentRun::query()->where('type', RunType::Review->value)->count();

it('starts the review of a green PR of a person no delivery brought, once, after it stayed quiet', function () use ($quiet, $reviews) {
    $link = $quiet();

    expect(SweepAgentThreads::run($this->system))->toBe(0);
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(AgentRun::query()->sole()->only(['type', 'bot_id', 'head_sha', 'pr_number']))->toBe(['type' => RunType::Review, 'bot_id' => $this->rita->id, 'head_sha' => str_repeat('a', 40), 'pr_number' => 7])
        ->and($link->fresh()->nudged_sha)->toBe(str_repeat('a', 40));
    Log::shouldHaveReceived('warning')->with('PR 7 (feldwerk/website): nudged at aaaaaaa (review).')->once();

    // the review ended without a verdict: no second one of the same head
    AgentRun::query()->update(['status' => RunStatus::Succeeded, 'finished_at' => now()]);
    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and($reviews())->toBe(1);
});

it('lets the repo merge a Dependabot PR whose CI finished without a delivery, once', function (string $conclusion) use ($quiet) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $link = $quiet($conclusion, ['author' => 'dependabot[bot]']);
    DependabotPullRequest::query()->create(['project_id' => $this->project->id, 'work_item_id' => $link->work_item_id, 'repository_github_id' => 700_000_001, 'number' => 7, 'status' => DependabotPullRequest::OPEN]);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and(AgentRun::query()->count())->toBe(0);
    Queue::assertPushed(MergeDependabotPullRequestsJob::class, fn (MergeDependabotPullRequestsJob $job) => $job->repositoryGithubId === 700_000_001);
    Log::shouldHaveReceived('warning')->with('PR 7 (feldwerk/website): nudged at aaaaaaa (dependabot).')->once();

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0);
    Queue::assertPushed(MergeDependabotPullRequestsJob::class, 1);
})->with(['green' => 'success', 'red' => 'failure']);

it('looks at a PR without checks once GitHub had none', function () use ($reviews) {
    Queue::fake([LoadPullRequestChecks::class]);
    $link = WorkItemLink::factory()->create(['work_item_id' => WorkItem::factory()->for($this->project)->create()->id, 'number' => 7, 'head_seen_at' => now()]);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    // the sweep asks GitHub, nothing to judge yet
    SweepAgentThreads::run($this->system);
    expect($reviews())->toBe(0);

    $link->forceFill(['checks_loaded_sha' => $link->head_sha, 'checks_loaded_at' => now()])->save();
    expect(SweepAgentThreads::run($this->system))->toBe(1)
        ->and($reviews())->toBe(1);
});

it('leaves PRs alone that are not werkbuch\'s turn, wait or move', function (Closure $case) use ($quiet, $reviews) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $case($quiet);

    $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
    expect(SweepAgentThreads::run($this->system))->toBe(0)
        ->and($reviews())->toBe(0);
    Queue::assertNotPushed(MergeDependabotPullRequestsJob::class);
    Log::shouldNotHaveReceived('warning');
})->with([
    'reviews of PRs of persons off' => [function (Closure $quiet) {
        test()->settings->forceFill(['review_person_prs' => false])->save();

        return $quiet();
    }],
    'red CI of a person' => [fn (Closure $quiet) => $quiet('failure')],
    // GitHub was asked a minute before the sweep and the check still ran: no load is due either (WEBU-210)
    'CI still running' => [function (Closure $quiet) {
        $link = $quiet(null);
        test()->travel(SweepAgentThreads::QUIET_MINUTES)->minutes();
        $link->forceFill(['checks_loaded_sha' => $link->head_sha, 'checks_loaded_at' => now()])->save();
        test()->travel(-SweepAgentThreads::QUIET_MINUTES)->minutes();

        return $link;
    }],
    // someone stopped it for a reason (WEBU-287)
    'CI cancelled' => [fn (Closure $quiet) => $quiet('cancelled')],
    'a draft' => [fn (Closure $quiet) => $quiet('success', ['draft' => true])],
    'closed' => [fn (Closure $quiet) => $quiet('success', ['state' => WorkItemLink::CLOSED])],
    'a head older than a day' => [fn (Closure $quiet) => $quiet('success', ['head_seen_at' => now()->subDay()->subMinute()])],
    // a strand has its own nudge (WEBU-222)
    'a PR with a strand' => [function (Closure $quiet) {
        $link = $quiet();
        AgentThread::factory()->create(['bot_id' => test()->rita->id, 'project_id' => test()->project->id, 'work_item_id' => $link->work_item_id,
            'repository_github_id' => 700_000_001, 'pr_number' => 7, 'head_sha' => $link->head_sha, 'status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person']);

        return $link;
    }],
    'a check that just came' => [function (Closure $quiet) {
        $link = $quiet();
        test()->travel(SweepAgentThreads::QUIET_MINUTES)->minutes();
        WorkItemLinkCheck::query()->first()->touch();
        test()->travel(-SweepAgentThreads::QUIET_MINUTES)->minutes();

        return $link;
    }],
]);
