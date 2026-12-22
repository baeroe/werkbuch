<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\GitHub\DisconnectGitHub;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Links\HandHeldDependabotToManager;
use App\Actions\Links\MergeDependabotPullRequests;
use App\Actions\Links\SyncPullRequest;
use App\Actions\Links\TrackDependabotPullRequest;
use App\Actions\Manager\QueueManagerRound;
use App\Actions\Projects\DeleteProject;
use App\Actions\Questions\AnswerQuestion;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\RunPrompt;
use App\Events\EventType;
use App\GitHub\GitHubUnavailable;
use App\Jobs\MergeDependabotPullRequestsJob;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\Comment;
use App\Models\DependabotPullRequest;
use App\Models\GitHubApp;
use App\Models\Project;
use App\Models\Property;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemRelation;
use App\Models\WorkItemType;
use App\Support\Actor;
use App\Support\ManagerSituation;
use App\Support\OwnMerges;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-215: with „Merge Dependabot PRs“ on, werkbuch merges every Dependabot PR into the base branch without an agent
 * once its CI is green: only patch and minor updates, one PR of the repo at a time, each on the CI of the base as it is
 * now. It makes no item for it (WEBU-305) until it holds the PR: a major update, red CI or a conflict becomes an item for
 * the lead of the project (or the manager, see WEBU-303 below) with a comment; a PR Dependabot closes cancels its item if
 * it has one. The GitHub side is replayed: deliveries and the fake API.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $this->lead = User::factory()->create(['name' => 'Mara Feld']);
    $this->project = Project::factory()->identifier('WEB')->member($this->lead, ProjectRole::Admin)->create(['lead_id' => $this->lead->id]);
    $this->link = FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    // a review agent that would review every green PR of a person: never one of Dependabot
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    $this->settings = AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'merge_dependabot' => true, 'review_bot_id' => $reviewer->id, 'review_person_prs' => true]);
});

/** A commit of Dependabot on its branch from `main` updating `pkg-<number>` (and more of a group), as its message names them. */
$bump = function (TestCase $test, int $number, string ...$types): string {
    $deps = implode('', array_map(fn (string $type, int $i) => "- dependency-name: pkg-{$number}-{$i}\n  dependency-version: 2.1.0\n  dependency-type: direct:production\n  update-type: version-update:semver-{$type}\n", $types, array_keys($types)));

    return $test->github->commit("Bump pkg-{$number} from 2.0.0 to 2.1.0\n\n---\nupdated-dependencies:\n{$deps}...\n\nSigned-off-by: dependabot[bot] <support@github.com>",
        "dependabot/npm_and_yarn/pkg-{$number}", [$test->github->branches['main']]);
};

/** A delivery of Dependabot's PR `$number` at the head of its branch, and the PR as GitHub answers it. */
$pr = function (TestCase $test, string $action, int $number, array $changes = []): void {
    $branch = "dependabot/npm_and_yarn/pkg-{$number}";
    $head = ['ref' => $branch, 'sha' => $test->github->branches[$branch], 'label' => "feldwerk:{$branch}"];
    $payload = FakeGitHub::pullRequest($action, $number, ['author' => 'dependabot[bot]', 'title' => "Bump pkg-{$number} from 2.0.0 to 2.1.0", 'head' => $head, ...$changes]);
    FakeGitHub::deliver($test, 'pull_request', $payload)->assertStatus(202);
    // GitHub answers the PR as it delivered it
    $test->github->pulls[$number] = $payload['pull_request'];
};

$ci = fn (TestCase $test, int $number, string $conclusion) => FakeGitHub::deliver($test, 'check_run',
    FakeGitHub::checkRun($test->github->branches["dependabot/npm_and_yarn/pkg-{$number}"], 'completed', $conclusion, 3_100_000 + count($test->github->commits)))->assertStatus(202);

$item = fn (int $number): WorkItem => DependabotPullRequest::query()->where('number', $number)->sole()->item;

$said = fn (WorkItem $item): ?string => Comment::query()->where('work_item_id', $item->id)->latest('id')->first()?->body_text;

it('merges a green patch update without an agent and without an item, and stands no guard after the merge (WEBU-305)', function () use ($bump, $pr, $ci) {
    $head = $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);

    // the PR is kept as a link without an item: the merge queue reads its head and its checks there
    $link = WorkItemLink::query()->sole();
    expect(WorkItem::query()->count())->toBe(0)
        ->and(DependabotPullRequest::query()->sole()->only(['work_item_id', 'status']))->toBe(['work_item_id' => null, 'status' => 'open'])
        ->and([$link->work_item_id, $link->number, $link->closes, $link->author, $link->head_sha])->toBe([null, 7, true, 'dependabot[bot]', $head])
        ->and($this->github->merges)->toBe([]);

    $ci($this, 7, 'success');

    expect($this->github->merges)->toBe([['number' => 7, 'sha' => $head, 'method' => 'squash']])
        ->and(DependabotPullRequest::query()->sole()->status)->toBe(DependabotPullRequest::MERGED)
        ->and(AgentRun::query()->count())->toBe(0);

    // the push of the merge to `main` is werkbuch's own, and GitHub's word of the merge changes nothing more
    FakeGitHub::deliver($this, 'push', FakeGitHub::push($this->github->mergeSha))->assertStatus(202);
    $pr($this, 'closed', 7, ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-11T10:00:00Z', 'closed_at' => '2026-12-11T10:00:00Z', 'updated_at' => '2026-12-11T10:00:00Z']);
    expect($this->link->fresh()->guarded())->toBeFalse()
        ->and($link->fresh()->state)->toBe(WorkItemLink::MERGED)
        ->and(WorkItem::query()->count())->toBe(0)
        ->and(eventsOf(EventType::WorkItemLinkAdded))->toHaveCount(0)
        ->and($this->github->comments)->toBe([]);

    // a late delivery of the PR as it was open leaves its link merged
    $pr($this, 'synchronize', 7, ['updated_at' => '2026-12-11T09:00:00Z']);
    expect($link->fresh()->only(['state', 'head_sha']))->toBe(['state' => WorkItemLink::MERGED, 'head_sha' => $head]);
});

it('merges no major update, alone or in a group, and gives its item to the lead with the reason', function () use ($bump, $pr, $ci, $item, $said) {
    $bump($this, 7, 'major');
    $pr($this, 'opened', 7);
    $bump($this, 8, 'patch', 'major', 'minor');
    $pr($this, 'opened', 8);

    $ci($this, 7, 'success');
    $ci($this, 8, 'success');

    expect($this->github->merges)->toBe([]);
    foreach ([7, 8] as $number) {
        expect($item($number)->assignee_id)->toBe($this->lead->id)
            ->and($said($item($number)))->toContain('major update')->toContain("feldwerk/website#{$number}")
            ->and(DependabotPullRequest::query()->where('number', $number)->sole()->only(['status', 'held_reason', 'held_sha']))
            ->toBe(['status' => 'open', 'held_reason' => 'major', 'held_sha' => $this->github->branches["dependabot/npm_and_yarn/pkg-{$number}"]]);
    }

    // a rebase with the same updates stays held at its new head, without a new word (WEBU-304)
    $head = $bump($this, 7, 'major');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    expect($this->github->merges)->toBe([])->and(Comment::query()->where('work_item_id', $item(7)->id)->count())->toBe(1)
        ->and(DependabotPullRequest::query()->where('number', 7)->sole()->held_sha)->toBe($head);
});

it('merges nothing on red CI, makes an item for the lead and merges a new head of Dependabot once it is green', function () use ($bump, $pr, $ci, $item, $said) {
    $bump($this, 7, 'minor');
    $pr($this, 'opened', 7);
    expect(WorkItem::query()->count())->toBe(0);
    $ci($this, 7, 'failure');

    // the hold makes the item (WEBU-305): the link of the PR and its red check go to it, as a new link would come
    $held = $item(7);
    $link = WorkItemLink::query()->sole();
    expect($this->github->merges)->toBe([])
        ->and([$held->title, $held->created_by, $held->state_id, $held->assignee_id])->toBe(['Bump pkg-7 from 2.0.0 to 2.1.0', User::defaultBot()->id, $this->states['Pending'], $this->lead->id])
        ->and([$link->work_item_id, $link->closes, $link->checks()->count()])->toBe([$held->id, true, 1])
        ->and(eventsOf(EventType::WorkItemLinkAdded, $held))->toHaveCount(1)
        ->and($said($held))->toContain('CI is red')
        ->and(collect($this->github->comments)->pluck('number')->all())->toBe([7]);

    // Dependabot rebased: the new head decides anew
    $head = $bump($this, 7, 'minor');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    expect($this->github->merges)->toBe([['number' => 7, 'sha' => $head, 'method' => 'squash']])
        ->and($item(7)->state_id)->toBe($this->states['Done']);
});

it('waits at cancelled CI, as at CI that runs, and merges once the job started again is green (WEBU-287)', function () use ($bump, $pr) {
    $head = $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $check = fn (string $conclusion, int $id) => FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($head, 'completed', $conclusion, $id))->assertStatus(202);
    $check('cancelled', 3_000_001);

    expect($this->github->merges)->toBe([])
        ->and(DependabotPullRequest::query()->sole()->only(['status', 'held_reason', 'work_item_id']))->toBe(['status' => 'open', 'held_reason' => null, 'work_item_id' => null]);

    // green at werkbuch, cancelled at GitHub when it looks before the merge: it waits
    $this->github->checkRuns[$head] = [FakeGitHub::checkRun($head, 'completed', 'cancelled', 3_000_003)['check_run']];
    $check('success', 3_000_002);
    expect($this->github->merges)->toBe([])
        ->and(MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001))->toBe('waiting')
        ->and(DependabotPullRequest::query()->sole()->held_reason)->toBeNull();

    $this->github->checkRuns[$head] = [];
    $check('success', 3_000_004);
    expect($this->github->merges)->toBe([['number' => 7, 'sha' => $head, 'method' => 'squash']]);
});

it('gives a PR that conflicts with its base to the lead', function () use ($bump, $pr, $ci, $item, $said) {
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $this->github->pulls[7]['mergeable_state'] = 'dirty';
    $ci($this, 7, 'success');

    expect($this->github->merges)->toBe([])
        ->and(DependabotPullRequest::query()->sole()->held_reason)->toBe('conflict')
        ->and($said($item(7)))->toContain('conflicts with the base branch');
});

it('notes a PR Dependabot closed without a merge, cancels its item if it has one and lets the next PR merge', function () use ($bump, $pr, $ci, $item) {
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $next = $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'success');
    expect($this->github->merges)->toBe([]);

    $pr($this, 'closed', 7, ['state' => 'closed', 'closed_at' => '2026-12-11T10:00:00Z', 'updated_at' => '2026-12-11T10:00:00Z']);

    expect(DependabotPullRequest::query()->where('number', 7)->sole()->status)->toBe(DependabotPullRequest::CLOSED)
        ->and(WorkItem::query()->count())->toBe(0)
        ->and($this->github->merges)->toBe([['number' => 8, 'sha' => $next, 'method' => 'squash']]);

    // a held PR has an item: Dependabot closing it cancels that
    $bump($this, 9, 'patch');
    $pr($this, 'opened', 9);
    $ci($this, 9, 'failure');
    $pr($this, 'closed', 9, ['state' => 'closed', 'closed_at' => '2026-12-11T11:00:00Z', 'updated_at' => '2026-12-11T11:00:00Z']);
    expect($item(9)->state_id)->toBe($this->states['Cancelled'])
        ->and(DependabotPullRequest::query()->where('number', 9)->sole()->status)->toBe(DependabotPullRequest::CLOSED);
});

it('merges two green PRs of a repo one after the other, the second on the CI of the base with the first in it', function () use ($bump, $pr, $ci) {
    $first = $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $bump($this, 8, 'minor');
    $pr($this, 'opened', 8);
    // the merge of a PR moves `main`
    $this->github->meanwhile = function (Request $request): void {
        if ($request->method() === 'PUT' && preg_match('#/pulls/(\d+)/merge$#', $request->url(), $match) === 1) {
            $this->github->commit("Bump pkg-{$match[1]} (#{$match[1]})", 'main');
        }
    };

    // #8 is green first, but #7 goes first and waits for its CI
    $ci($this, 8, 'success');
    expect($this->github->merges)->toBe([])->and($this->github->mergedInto)->toBe([]);

    // #7 merges; #8 is behind now: werkbuch brings `main` into its branch, Dependabot may still rebase over it, and #8 waits for that CI
    $ci($this, 7, 'success');
    $updated = $this->github->branches['dependabot/npm_and_yarn/pkg-8'];
    expect($this->github->merges)->toBe([['number' => 7, 'sha' => $first, 'method' => 'squash']])
        ->and($this->github->mergedInto)->toBe([['base' => 'dependabot/npm_and_yarn/pkg-8', 'head' => 'main', 'sha' => $updated]])
        ->and($this->github->commits[$updated]['message'])->toBe('Merge main into dependabot/npm_and_yarn/pkg-8 [dependabot skip]');

    $pr($this, 'synchronize', 8);
    $ci($this, 8, 'success');
    expect($this->github->merges)->toBe([['number' => 7, 'sha' => $first, 'method' => 'squash'], ['number' => 8, 'sha' => $updated, 'method' => 'squash']])
        ->and(WorkItem::query()->count())->toBe(0);
});

it('leaves Dependabot PRs alone as before when the project has the setting off, and PRs of others when it is on', function () use ($bump, $pr, $ci) {
    $this->settings->forceFill(['merge_dependabot' => false])->save();
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'success');

    expect(WorkItem::query()->count())->toBe(0)->and(WorkItemLink::query()->count())->toBe(0)->and($this->github->merges)->toBe([]);

    $this->settings->forceFill(['merge_dependabot' => true])->save();
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 9, ['author' => 'renovate[bot]']))->assertStatus(202);
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 10, ['author' => 'dependabot[bot]', 'base' => ['ref' => 'release', 'sha' => str_repeat('c', 40)]]))->assertStatus(202);
    expect(WorkItem::query()->count())->toBe(0)->and(DependabotPullRequest::query()->count())->toBe(0);
});

it('merges nothing while the guard holds the project', function () use ($bump, $pr, $ci) {
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $this->link->forceFill(['guard_detected_at' => now(), 'guard_sha' => str_repeat('a', 40), 'guard_branch' => 'main'])->save();

    $ci($this, 7, 'success');

    expect($this->github->merges)->toBe([])
        ->and(MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001))->toBe('guarded');
});

it('answers what stopped it: no project of the repo, GitHub still computing, GitHub at another head, red or running CI at GitHub', function () use ($bump, $pr, $ci, $item) {
    $act = fn () => MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001);
    $listed = fn (string $sha, string $status, ?string $conclusion = null) => FakeGitHub::checkRun($sha, $status, $conclusion, 3_000_009, 'lint')['check_run'];
    expect(MergeDependabotPullRequests::run(Actor::automation('pr_link'), 999))->toBe('off')
        ->and(TrackDependabotPullRequest::run(Actor::automation('pr_link'), FakeGitHub::pullRequest('opened', 7, ['author' => 'dependabot[bot]'], 999)))->toBeNull();

    $head = $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    // the job comes back while GitHub computes
    $this->github->pulls[7]['mergeable'] = null;
    $ci($this, 7, 'success');
    expect($act())->toBe('pending');

    $this->github->pulls[7]['mergeable'] = true;
    $this->github->checkRuns[$head] = [$listed($head, 'completed', 'failure')];
    expect($act())->toBe('idle')
        ->and(DependabotPullRequest::query()->sole()->only(['held_reason', 'held_sha']))->toBe(['held_reason' => 'ci', 'held_sha' => $head])
        ->and($item(7)->assignee_id)->toBe($this->lead->id);

    $next = $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    $this->github->checkRuns[$next] = [$listed($next, 'in_progress')];
    $ci($this, 8, 'success');
    expect($this->github->merges)->toBe([])->and($act())->toBe('waiting');

    // the delivery of a new head of #8 got lost: GitHub's word links it, and its CI decides
    $newer = $bump($this, 8, 'patch');
    $this->github->pulls[8]['head']['sha'] = $newer;
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($next, 'completed', 'success', 3_000_009, 'lint'))->assertStatus(202);
    expect($this->github->merges)->toBe([])
        ->and(WorkItemLink::query()->where('number', 8)->sole()->head_sha)->toBe($newer)
        ->and($this->github->checkRunCalls)->toContain($newer);
});

it('stands no guard when the answer to its merge got lost and GitHub tells of the merge later (A600)', function () use ($bump, $pr, $ci) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $act = fn () => MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001);
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'success');
    // GitHub merges, but its answer never comes
    $this->github->silent = ['/repos/*/*/pulls/7/merge'];
    $this->github->meanwhile = function (Request $request): void {
        if ($request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/7/merge')) {
            $this->github->pulls[7] = [...$this->github->pulls[7], 'state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-11T10:00:00Z',
                'closed_at' => '2026-12-11T10:00:00Z', 'updated_at' => '2026-12-11T10:00:00Z', 'merge_commit_sha' => $this->github->mergeSha];
        }
    };
    expect($act(...))->toThrow(GitHubUnavailable::class);

    // the job tries again: GitHub has the PR merged, and the push of the merge, late, is werkbuch's own
    $this->github->silent = [];
    expect($act())->toBe('idle');
    $this->travel(OwnMerges::PENDING_MINUTES + 1)->minutes();
    FakeGitHub::deliver($this, 'push', FakeGitHub::push($this->github->mergeSha))->assertStatus(202);

    expect($this->link->fresh()->guarded())->toBeFalse()
        ->and(DependabotPullRequest::query()->sole()->status)->toBe(DependabotPullRequest::MERGED)
        // the merge that lost its answer stays the only one: no second attempt
        ->and($this->github->merges)->toBe([]);
});

it('goes on with the next PR when the delivery of a closed one got lost: GitHub says it is closed', function () use ($bump, $pr, $ci) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'success');
    $next = $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'success');
    // Dependabot closed #7, and werkbuch never heard of it
    $this->github->pulls[7] = [...$this->github->pulls[7], 'state' => 'closed', 'closed_at' => '2026-12-11T10:00:00Z', 'updated_at' => '2026-12-11T10:00:00Z'];

    expect(MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001))->toBe('idle')
        ->and($this->github->merges)->toBe([['number' => 8, 'sha' => $next, 'method' => 'squash']])
        ->and(DependabotPullRequest::query()->where('number', 7)->sole()->status)->toBe(DependabotPullRequest::CLOSED)
        ->and(WorkItemLink::query()->where('number', 7)->sole()->state)->toBe(WorkItemLink::CLOSED);
});

it('hands a PR over when GitHub refuses to bring the base in or to merge, waits for a moved head and throws while GitHub does not answer', function () use ($bump, $pr, $ci) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $act = fn () => MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001);
    $held = fn (int $number) => DependabotPullRequest::query()->where('number', $number)->sole()->held_reason;
    foreach ([7, 8, 9] as $number) {
        $bump($this, $number, 'patch');
        $pr($this, 'opened', $number);
        $ci($this, $number, 'success');
    }
    $from = $this->github->branches['main'];
    $this->github->commit('Something else', 'main');

    $this->github->refuse = ['/repos/*/*/merges' => 409];
    $this->github->silent = ['/repos/*/*/pulls/8'];
    expect($act(...))->toThrow(GitHubUnavailable::class)->and($held(7))->toBe('conflict');

    $this->github->silent = [];
    $this->github->refuse = ['/repos/*/*/merges' => 403, '/repos/*/*/pulls/9' => 502];
    expect($act(...))->toThrow(GitHubUnavailable::class)->and($held(8))->toBe('refused');

    $this->github->refuse = [];
    $this->github->silent = ['/repos/*/*/merges'];
    expect($act(...))->toThrow(GitHubUnavailable::class);

    // up to date now: the merge itself
    $this->github->branches['main'] = $from;
    $this->github->silent = ['/repos/*/*/pulls/9/merge'];
    expect($act(...))->toThrow(GitHubUnavailable::class);
    $this->github->silent = [];
    $this->github->refuse = ['/repos/*/*/pulls/9/merge' => 409];
    expect($act())->toBe('moved')->and($held(9))->toBeNull();
    $this->github->refuse = ['/repos/*/*/pulls/9/merge' => 405];
    expect($act())->toBe('idle')->and($held(9))->toBe('refused')->and($this->github->merges)->toBe([]);
});

it('merges nothing when a person closes the item while werkbuch asks GitHub, and says nothing at an item closed meanwhile', function () use ($bump, $pr, $ci, $item) {
    Queue::fake([MergeDependabotPullRequestsJob::class]);
    $act = fn () => MergeDependabotPullRequests::run(Actor::automation('pr_link'), 700_000_001);
    // held on red CI once, the PR has an item; Dependabot's new head is werkbuch's again
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'failure');
    expect($act())->toBe('idle');
    $bump($this, 7, 'patch');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    $closing = function (string $path) use ($item): void {
        $this->github->meanwhile = function (Request $request) use ($path, $item): void {
            if (str_contains($request->url(), $path)) {
                $item(7)->forceFill(['state_id' => $this->states['Done']])->save();
            }
        };
    };

    $closing('/check-runs');
    expect($act())->toBe('idle')->and($this->github->merges)->toBe([]);

    $this->github->meanwhile = null;
    $item(7)->forceFill(['state_id' => $this->states['Pending']])->save();
    $bump($this, 7, 'major');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    $closing('/compare/');
    expect($act())->toBe('idle')
        ->and(DependabotPullRequest::query()->sole()->held_reason)->toBe('major')
        ->and(Comment::query()->where('work_item_id', $item(7)->id)->count())->toBe(1);
});

it('still says why at the item when the lead may not take it, and holds a PR without an item for a type that requires a value', function () use ($bump, $pr, $ci, $item, $said) {
    $this->project->forceFill(['lead_id' => User::factory()->create()->id])->save();
    $bump($this, 7, 'major');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'success');
    expect($item(7)->assignee_id)->toBeNull()->and($said($item(7)))->toContain('major update');

    $type = WorkItemType::query()->findOrFail($this->project->default_type_id);
    $type->typeProperties()->create(['property_id' => Property::factory()->create()->id, 'required' => true, 'position' => 99]);
    $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'failure');
    expect(DependabotPullRequest::query()->where('number', 8)->sole()->only(['work_item_id', 'held_reason']))->toBe(['work_item_id' => null, 'held_reason' => 'ci'])
        ->and(WorkItem::query()->count())->toBe(1);
});

it('says so at the item when the workflow forbids the move to review, to merged or to canceled', function () use ($bump, $pr, $ci, $item, $said) {
    Workflow::default()->forceFill(['is_free' => false])->save();
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    // both held on red CI: each gets its item, which may not go to review
    $ci($this, 7, 'failure');
    $ci($this, 8, 'failure');
    expect($item(7)->state_id)->toBe($this->states['Backlog'])
        ->and(Comment::query()->where('work_item_id', $item(7)->id)->oldest('id')->first()?->body_text)->toContain('feldwerk/website#7')->toContain('“Pending”');

    $bump($this, 7, 'patch');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    $pr($this, 'closed', 8, ['state' => 'closed', 'closed_at' => '2026-12-11T10:00:00Z', 'updated_at' => '2026-12-11T10:00:00Z']);

    expect($this->github->merges)->toHaveCount(1)
        ->and($item(7)->state_id)->toBe($this->states['Backlog'])
        ->and($said($item(7)))->toContain('feldwerk/website#7')->toContain('“Done”')
        ->and($item(8)->state_id)->toBe($this->states['Backlog'])
        ->and($said($item(8)))->toContain('feldwerk/website#8')->toContain('“Cancelled”');
});

/*
 * WEBU-303: with a manager, red CI, a conflict and a refused merge go to him instead of the lead, and his situation names
 * them until he acted. The step `ready` keeps the assignment from starting his work at the item on `review`.
 */
$ready = fn (TestCase $test) => Workflow::default()->forceFill(['agent_states' => [
    'ready' => $test->states['Todo'], 'working' => $test->states['In Progress'], 'review' => $test->states['Pending'], 'merged' => $test->states['Done'],
]])->save();

$handedOver = fn (AgentRun $round) => str(ManagerSituation::for($round, 'en'))
    ->after("Dependabot pull requests werkbuch holds (key · pull request · reason · since · red jobs · with):\n\n")->before("\n\nYour open questions")->toString();

it('gives a PR on red CI or with a major update to the manager, starts no run there and names it in his situation with the red job until he acted', function () use ($bump, $pr, $ci, $item, $said, $ready, $handedOver) {
    $klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $ready($this);
    $this->travelTo('2026-12-22 10:00:00');
    $bump($this, 7, 'minor');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'failure');
    // a green job of the same head changes nothing: the PR is held at it
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($this->github->branches['dependabot/npm_and_yarn/pkg-7'], 'completed', 'success', 3_200_001, 'lint'))->assertStatus(202);
    // a major update goes to him as well (WEBU-304)
    $bump($this, 8, 'major');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'success');

    $held = $item(7);
    expect($held->assignee_id)->toBe($klaus->id)
        ->and($said($held))->toContain('CI is red')
        ->and($this->github->merges)->toBe([])
        ->and(AgentRun::query()->count())->toBe(0);

    $round = QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
    $major = $item(8);
    expect($major->assignee_id)->toBe($klaus->id)
        ->and($handedOver($round))->toBe(RunPrompt::quote(implode("\n", [
            "{$held->key} · feldwerk/website#7 · ci · 2026-12-22T10:00:00.000000Z · tests · Klaus",
            "{$major->key} · feldwerk/website#8 · major · 2026-12-22T10:00:00.000000Z · - · Klaus",
        ])));

    // a ticket for the developer bot that blocks it: the PR waits for it and leaves the situation
    WorkItemRelation::factory()->blocks()->create(['source_id' => WorkItem::factory()->create(['project_id' => $this->project->id, 'state_id' => $this->states['Todo']])->id, 'target_id' => $held->id]);
    expect($handedOver($round))->toBe(RunPrompt::quote("{$major->key} · feldwerk/website#8 · major · 2026-12-22T10:00:00.000000Z · - · Klaus"));
});

it('leaves a PR to the lead for a manager outside the project or a workflow without the step ready', function () use ($bump, $pr, $ci, $item, $ready) {
    $klaus = AgentWorld::agent([], ['role' => AgentRole::Manager], 'Klaus');
    $bump($this, 7, 'minor');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'failure');
    expect($item(7)->assignee_id)->toBe($this->lead->id);

    // without the step `ready` the assignment would start his work at the item
    app(RoleAssignments::class)->setProjectRole($klaus, $this->project, ProjectRole::Member);
    $bump($this, 8, 'minor');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'failure');
    expect($item(8)->assignee_id)->toBe($this->lead->id);

    $ready($this);
    $bump($this, 9, 'major');
    $pr($this, 'opened', 9);
    $ci($this, 9, 'success');
    $bump($this, 10, 'minor');
    $pr($this, 'opened', 10);
    $ci($this, 10, 'failure');
    expect($item(9)->assignee_id)->toBe($klaus->id)
        ->and($item(10)->assignee_id)->toBe($klaus->id)
        ->and(AgentRun::query()->count())->toBe(0);
});

it('gives the PRs held before to the manager once there is one, a major update too, unless a person took one or it has a new head', function () use ($bump, $pr, $ci, $item, $ready) {
    $hand = fn () => HandHeldDependabotToManager::run(Actor::automation(SyncPullRequest::REASON));
    foreach ([7 => 'minor', 8 => 'minor', 9 => 'major', 10 => 'minor'] as $number => $type) {
        $bump($this, $number, $type);
        $pr($this, 'opened', $number);
        $ci($this, $number, $type === 'major' ? 'success' : 'failure');
    }
    $mia = User::factory()->create(['name' => 'Mia Korn']);
    $item(8)->forceFill(['assignee_id' => $mia->id])->save();
    // Dependabot pushed to 10, its CI runs: werkbuch looks at that head again
    $bump($this, 10, 'minor');
    $pr($this, 'synchronize', 10);

    $hand();
    expect($item(7)->assignee_id)->toBe($this->lead->id);

    $klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $ready($this);
    $hand();
    expect([$item(7)->assignee_id, $item(8)->assignee_id, $item(9)->assignee_id, $item(10)->assignee_id])->toBe([$klaus->id, $mia->id, $klaus->id, $this->lead->id])
        ->and(AgentRun::query()->count())->toBe(0);
});

/*
 * WEBU-304: a major update goes to the manager with what its commits say it updates, for him to ask the lead „Umstellen“,
 * „Ignorieren“ or „Später“. A rebase with the same versions says nothing new; „Später“ leaves it out of his situation until
 * Dependabot proposes newer versions. „Umstellen“ and „Ignorieren“ are tickets of his: a blocker leaves it out (above), and the
 * pull request the ticket for „Ignorieren“ closes cancels the item.
 */
it('holds a major update for the manager with its versions and release notes, quiet over a rebase and out of his situation after „Später“ until a newer version', function () use ($pr, $ci, $item, $said, $ready, $handedOver) {
    $klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $ready($this);
    $node = fn (string $to) => $this->github->commit("Bump @types/node from 24.19.2 to {$to}\n\nBumps [@types/node](https://github.com/DefinitelyTyped/DefinitelyTyped/tree/HEAD/types/node) from 24.19.2 to {$to}.\n"
        ."- [Release notes](https://github.com/DefinitelyTyped/DefinitelyTyped/releases)\n\n---\nupdated-dependencies:\n- dependency-name: \"@types/node\"\n  dependency-version: {$to}\n"
        ."  dependency-type: direct:development\n  update-type: version-update:semver-major\n...\n\nSigned-off-by: dependabot[bot] <support@github.com>", 'dependabot/npm_and_yarn/pkg-7', [$this->github->branches['main']]);
    $round = QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
    $this->travelTo('2026-12-22 10:00:00');
    $node('26.6.6');
    $pr($this, 'opened', 7);
    $ci($this, 7, 'success');

    $held = $item(7);
    expect($held->assignee_id)->toBe($klaus->id)
        ->and($said($held))->toContain('major update')->toContain('Bumps [@types/node](https://github.com/DefinitelyTyped/DefinitelyTyped/tree/HEAD/types/node) from 24.19.2 to 26.6.6.')
        ->toContain('[Release notes](https://github.com/DefinitelyTyped/DefinitelyTyped/releases)')->not->toContain('updated-dependencies')
        ->and(Comment::query()->where('work_item_id', $held->id)->sole()->body['content'][1]['type'])->toBe('codeBlock')
        ->and($handedOver($round))->toBe(RunPrompt::quote("{$held->key} · feldwerk/website#7 · major · 2026-12-22T10:00:00.000000Z · - · Klaus"));

    // he asks once: the open question leaves it out; „Später“ keeps it out
    $question = Question::factory()->create(['work_item_id' => $held->id, 'asked_by' => $klaus->id, 'addressee_id' => $this->lead->id, 'summary' => '@types/node 24 → 26?',
        'options' => [['id' => 'umstellen', 'label' => 'Umstellen'], ['id' => 'ignorieren', 'label' => 'Ignorieren'], ['id' => 'later', 'label' => 'Später']]]);
    expect($handedOver($round))->toBe(RunPrompt::quote('none'));
    $this->travelTo('2026-12-22 11:00:00');
    AnswerQuestion::run(actor($this->lead), $question, ['option_id' => 'later']);
    expect($handedOver($round))->toBe(RunPrompt::quote('none'));

    // Dependabot rebases the same versions: held at the new head, no new word, still out
    $this->travelTo('2026-12-23 09:00:00');
    $node('26.6.6');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    expect(Comment::query()->where('work_item_id', $held->id)->count())->toBe(1)
        ->and($handedOver($round))->toBe(RunPrompt::quote('none'));

    // a newer version is a new decision
    $this->travelTo('2026-12-24 09:00:00');
    $node('26.7.0');
    $pr($this, 'synchronize', 7);
    $ci($this, 7, 'success');
    expect($said($held))->toContain('from 24.19.2 to 26.7.0.')
        ->and($this->github->merges)->toBe([])
        ->and($handedOver($round))->toBe(RunPrompt::quote("{$held->key} · feldwerk/website#7 · major · 2026-12-24T09:00:00.000000Z · - · Klaus"));

    // „Ignorieren“: the ticket of the developer bot closes the pull request, werkbuch cancels the item
    $pr($this, 'closed', 7, ['state' => 'closed', 'closed_at' => '2026-12-24T10:00:00Z', 'updated_at' => '2026-12-24T10:00:00Z']);
    expect($held->fresh()->state_id)->toBe($this->states['Cancelled'])
        ->and($handedOver($round))->toBe(RunPrompt::quote('none'));
});

it('forgets the links without an item of the repo when the project is deleted or loses its repo (WEBU-316)', function (string $how) use ($bump, $pr, $ci, $item) {
    $bump($this, 8, 'patch');
    $pr($this, 'opened', 8);
    $ci($this, 8, 'failure');
    $bump($this, 7, 'patch');
    $pr($this, 'opened', 7);
    // a PR of another repo without an item stays
    $other = WorkItemLink::factory()->create(['work_item_id' => null, 'repository_github_id' => 700_000_002, 'repository' => 'feldwerk-labs/app', 'number' => 7]);
    expect(WorkItemLink::query()->whereNull('work_item_id')->count())->toBe(2);
    if ($how === 'repo changed') {
        $this->github->secondApp();
    }

    match ($how) {
        'project deleted' => DeleteProject::run(actor($this->lead), $this->project),
        'repo removed' => LinkRepository::run(actor($this->lead), $this->project, ['repository_id' => null]),
        'repo changed' => LinkRepository::run(actor($this->lead), $this->project, ['repository_id' => 'feldwerk-labs/app']),
        'app disconnected' => DisconnectGitHub::run(actor(User::factory()->admin()->create()), GitHubApp::query()->firstOrFail()),
    };

    // the open PR 7 is no link the sweep asks GitHub about any more; the held PR 8 keeps its link while its item stays
    expect(WorkItemLink::query()->whereNull('work_item_id')->pluck('id')->all())->toBe([$other->id])
        ->and(WorkItemLink::query()->whereNotNull('work_item_id')->count())->toBe($how === 'project deleted' ? 0 : 1);
    if ($how !== 'project deleted') {
        expect(WorkItemLink::query()->whereNotNull('work_item_id')->sole()->work_item_id)->toBe($item(8)->id);
    }
})->with(['project deleted', 'repo removed', 'repo changed', 'app disconnected']);
