<?php

use App\Access\ProjectRole;
use App\Actions\Agents\OpenBaseCiTicket;
use App\Actions\GitHub\DetectUnauthorizedPush;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\BaseCiFailure;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Property;
use App\Models\TypeProperty;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemType;
use App\Support\Actor;
use App\Support\RunQueue;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-221: with „Ticket for red CI on the base branch“ on, a commit that is still the head of the base branch and whose
 * CI pushed there or run on a schedule ended red becomes a bug ticket of the one agent of the project, who starts at once; else it goes to the
 * lead. One ticket while it is open, later red commits comment at it, once per commit. The GitHub side is replayed:
 * deliveries of `check_suite` and the fake API.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $this->lead = User::factory()->create(['name' => 'Mara Feld']);
    $this->project = Project::factory()->identifier('WEB')->member($this->lead, ProjectRole::Admin)->create(['lead_id' => $this->lead->id]);
    $this->link = FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'], 'blocked' => $this->states['Pending'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => $this->lead->id])->save();
    $this->settings = AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'ticket_base_ci' => true]);
});

/** A commit on `main` whose CI pushed there ran: the workflow `CI` with the check `tests` ending as given (more fields of it in `$check`, more checks with `$more`). */
$commit = function (TestCase $test, string $conclusion = 'failure', array $run = [], array $more = [], array $check = []): string {
    $sha = $test->github->commit('Merge feature', 'main');
    $suite = 4_000_000 + count($test->github->commits);
    $test->github->workflowRuns[$sha] = [['id' => $suite + 100, 'name' => 'CI', 'event' => 'push', 'head_branch' => 'main', 'status' => 'completed',
        'conclusion' => $conclusion, 'check_suite_id' => $suite, 'html_url' => "https://github.com/feldwerk/website/actions/runs/{$suite}", ...$run]];
    $test->github->checkRuns[$sha] = [['id' => $suite + 200, 'name' => 'tests', 'status' => 'completed', 'conclusion' => $conclusion,
        'html_url' => "https://github.com/feldwerk/website/runs/{$suite}", 'app' => ['slug' => 'github-actions', 'name' => 'GitHub Actions'], 'check_suite' => ['id' => $suite], ...$check], ...$more];

    return $sha;
};

$suite = fn (TestCase $test, string $sha, string $branch = 'main') => FakeGitHub::deliver($test, 'check_suite', FakeGitHub::checkSuite($sha, 'completed', 'failure', 700_000_001, $branch))->assertStatus(202);

$ticket = fn (): WorkItem => WorkItem::query()->sole();

it('makes red CI on the base branch one bug ticket of the agent, who starts at once, also when GitHub tells twice', function () use ($commit, $suite, $ticket) {
    $sha = $commit($this);
    $this->github->commitPulls[$sha] = [['number' => 12, 'merge_commit_sha' => $sha, 'html_url' => 'https://github.com/feldwerk/website/pull/12']];

    $suite($this, $sha);
    $suite($this, $sha);

    $item = $ticket();
    expect($item->type_id)->toBe(WorkItemType::query()->where('name', 'Bug')->value('id'))
        ->and([$item->priority->value, $item->state_id, $item->assignee_id, $item->created_by])->toBe(['high', $this->states['Todo'], $this->kira->id, User::defaultBot()->id])
        ->and($item->title)->toBe('Red CI on main ('.substr($sha, 0, 7).')')
        ->and($item->description_text)->toContain('commit '.substr($sha, 0, 7))
        ->toContain('pull request feldwerk/website#12')
        ->toContain('tests: failure')
        ->toContain('do not weaken, skip or delete a test')
        ->and(BaseCiFailure::query()->sole()->only(['work_item_id', 'sha']))->toBe(['work_item_id' => $item->id, 'sha' => $sha])
        ->and(AgentRun::query()->sole()->bot_id)->toBe($this->kira->id)
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::OPEN);
});

it('makes no ticket while the switch is off, for another branch, and for what does not count as red', function () use ($commit, $suite) {
    $actor = Actor::system(User::defaultBot(), 'test');
    $look = fn (string $sha) => OpenBaseCiTicket::run($actor, 700_000_001, $sha);

    // a suite of another branch is not looked at, nor anything with the switch off
    $suite($this, $commit($this), 'feature');
    $this->settings->forceFill(['ticket_base_ci' => false])->save();
    $sha = $commit($this);
    $suite($this, $sha);
    expect($look($sha))->toBe('off');
    $this->settings->forceFill(['ticket_base_ci' => true])->save();

    expect($look($commit($this, 'cancelled')))->toBe('green')
        // a tag, a start by hand and Dependabot's own runs at the head of main count nothing, also not their checks
        ->and($look($commit($this, 'failure', ['head_branch' => 'v1.0.0'])))->toBe('green')
        ->and($look($commit($this, 'failure', ['event' => 'workflow_dispatch'])))->toBe('green')
        ->and($look($commit($this, 'failure', ['event' => 'dynamic', 'name' => 'npm_and_yarn in /'])))->toBe('green')
        // a check still runs: the end of its suite looks again
        ->and($look($commit($this, 'failure', [], [['id' => 9, 'name' => 'lint', 'status' => 'in_progress', 'conclusion' => null, 'app' => ['slug' => 'other-ci'], 'check_suite' => ['id' => 9]]])))->toBe('pending');

    // a second workflow pushed there waits for its runner or an approval, without any check run yet
    $sha = $commit($this);
    $this->github->workflowRuns[$sha][] = ['id' => 8, 'name' => 'Deploy', 'event' => 'push', 'head_branch' => 'main', 'status' => 'queued', 'conclusion' => null, 'check_suite_id' => 8];
    expect($look($sha))->toBe('pending');

    // a newer commit on main: only its CI counts
    $old = $commit($this);
    $commit($this, 'success');
    expect($look($old))->toBe('outdated')
        ->and(WorkItem::query()->count())->toBe(0);
});

it('counts the newest attempt of a check, red checks of other apps, and a workflow that failed without a check', function () use ($commit, $ticket) {
    $look = fn (string $sha) => OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'test'), 700_000_001, $sha);

    // `tests` failed, then passed when started again
    $sha = $commit($this, 'success', [], [['id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => 4_000_000 + count($this->github->commits) + 1]]]);
    expect($look($sha))->toBe('green');

    $sha = $commit($this, 'success', ['conclusion' => 'startup_failure'], [['id' => 9_000_001, 'name' => 'deploy-preview', 'status' => 'completed', 'conclusion' => 'timed_out', 'app' => ['slug' => 'other-ci']]]);
    expect($look($sha))->toBe('created')
        ->and($ticket()->description_text)->toContain('deploy-preview: timed_out')->toContain('CI: startup_failure')->not->toContain('tests:');
});

it('counts the scheduled runs on the base branch, of each workflow the newest', function () use ($commit, $ticket) {
    $look = fn (string $sha) => OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'test'), 700_000_001, $sha);
    $audit = function (TestCase $test, string $sha, int $id, string $conclusion): void {
        $test->github->workflowRuns[$sha][] = ['id' => $id, 'workflow_id' => 77, 'name' => 'Audit', 'event' => 'schedule', 'head_branch' => 'main', 'status' => 'completed',
            'conclusion' => $conclusion, 'check_suite_id' => $id + 1, 'html_url' => "https://github.com/feldwerk/website/actions/runs/{$id}"];
        $test->github->checkRuns[$sha][] = ['id' => $id + 2, 'name' => 'composer audit', 'status' => 'completed', 'conclusion' => $conclusion,
            'html_url' => "https://github.com/feldwerk/website/runs/{$id}", 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => $id + 1]];
    };

    // red yesterday, green today on the same commit: only today counts
    $sha = $commit($this, 'success');
    $audit($this, $sha, 5_000_000, 'failure');
    $audit($this, $sha, 5_100_000, 'success');
    expect($look($sha))->toBe('green');

    // a new advisory turns the daily audit red without a push
    $sha = $commit($this, 'success');
    $audit($this, $sha, 5_200_000, 'failure');
    expect($look($sha))->toBe('created')
        ->and($ticket()->description_text)->toContain('composer audit: failure')->not->toContain('tests:');
});

it('makes a new ticket at the same commit only for red that ended after its ticket closed', function () use ($commit, $ticket) {
    $look = fn (string $sha) => OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'test'), 700_000_001, $sha);
    $sha = $commit($this, 'failure', [], [], ['completed_at' => now()->subMinute()->toIso8601ZuluString()]);
    expect($look($sha))->toBe('created');
    $first = $ticket();

    // closed while the commit stays red: the old red asks for nothing new, also not the next day
    $first->forceFill(['state_id' => $this->states['Done'], 'closed_at' => now()])->save();
    $this->travel(1)->days();
    expect($look($sha))->toBe('known');

    // a week later a new advisory turns the scheduled audit red at the same commit
    $this->travel(6)->days();
    $this->github->workflowRuns[$sha][] = ['id' => 6_000_000, 'workflow_id' => 77, 'name' => 'Audit', 'event' => 'schedule', 'head_branch' => 'main', 'status' => 'completed',
        'conclusion' => 'failure', 'check_suite_id' => 6_000_001, 'updated_at' => now()->toIso8601ZuluString()];
    $this->github->checkRuns[$sha][] = ['id' => 6_000_002, 'name' => 'composer audit', 'status' => 'completed', 'conclusion' => 'failure',
        'completed_at' => now()->toIso8601ZuluString(), 'app' => ['slug' => 'github-actions'], 'check_suite' => ['id' => 6_000_001]];
    expect($look($sha))->toBe('created');
    $second = WorkItem::query()->whereNull('closed_at')->sole();
    expect($second->id)->not->toBe($first->id)
        ->and($second->description_text)->toContain('composer audit: failure')
        ->and(BaseCiFailure::query()->sole()->only(['work_item_id', 'sha']))->toBe(['work_item_id' => $second->id, 'sha' => $sha])
        ->and($look($sha))->toBe('known');
});

it('comments a later red commit at the open ticket once, and makes a new ticket after it closed', function () use ($commit, $suite, $ticket) {
    $suite($this, $commit($this));
    $item = $ticket();

    $second = $commit($this);
    $suite($this, $second);
    $suite($this, $second);

    expect(WorkItem::query()->count())->toBe(1)
        ->and(Comment::query()->where('work_item_id', $item->id)->sole()->body_text)->toContain('A newer commit is red too.')->toContain(substr($second, 0, 7))
        ->and(BaseCiFailure::query()->where('work_item_id', $item->id)->count())->toBe(2);

    $item->forceFill(['state_id' => $this->states['Done'], 'closed_at' => now()])->save();
    $suite($this, $commit($this));
    expect(WorkItem::query()->count())->toBe(2);
});

it('gives the ticket to the lead when the red commit is the merge of the fix of such a ticket, naming it', function () use ($commit, $suite) {
    $suite($this, $commit($this));
    $first = WorkItem::query()->sole();
    WorkItemLink::factory()->create(['work_item_id' => $first->id, 'repository_github_id' => 700_000_001, 'number' => 31, 'state' => WorkItemLink::MERGED]);
    $first->forceFill(['state_id' => $this->states['Done'], 'closed_at' => now()])->save();

    $sha = $commit($this);
    $this->github->commitPulls[$sha] = [['number' => 31, 'merge_commit_sha' => $sha, 'html_url' => 'https://github.com/feldwerk/website/pull/31']];
    $suite($this, $sha);

    $second = WorkItem::query()->whereKeyNot($first->id)->sole();
    expect($second->assignee_id)->toBe($this->lead->id)
        ->and(json_encode($second->description))->toContain($first->id)->and($second->description_text)->toContain('the merge of the fix from')
        ->and(AgentRun::query()->count())->toBe(1);
});

it('gives the ticket to the lead without an agent or with several, never counting the review agent among several', function () use ($commit, $suite) {
    $otto = AgentWorld::agent([$this->project], [], 'Otto');
    $otto->forceFill(['owner_id' => $this->lead->id])->save();
    $suite($this, $commit($this));
    expect(WorkItem::query()->sole()->assignee_id)->toBe($this->lead->id);

    WorkItem::query()->update(['closed_at' => now()]);
    $this->settings->forceFill(['review_bot_id' => $otto->id])->save();
    $suite($this, $commit($this));
    expect(WorkItem::query()->latest('id')->first()->assignee_id)->toBe($this->kira->id);

    WorkItem::query()->update(['closed_at' => now()]);
    AgentConfig::query()->update(['enabled' => false]);
    $suite($this, $commit($this));
    expect(WorkItem::query()->latest('id')->first()->assignee_id)->toBe($this->lead->id);
});

it('makes the ticket while the guard holds the project, but no agent starts', function () use ($commit, $suite, $ticket) {
    $this->link->forceFill(['guard_detected_at' => now(), 'guard_sha' => str_repeat('6', 40), 'guard_branch' => 'main'])->save();

    $suite($this, $commit($this));

    expect($ticket()->assignee_id)->toBe($this->kira->id)
        ->and(RunQueue::refreshReasons())->toBe(1)
        ->and(AgentRun::query()->sole()->waiting_reason)->toBe(DetectUnauthorizedPush::WAITING);
});

it('makes no second ticket when another look at the same commit wrote it while GitHub answered', function () use ($commit) {
    $sha = $commit($this);
    $other = WorkItem::factory()->for($this->project)->create();
    // the last question to GitHub: meanwhile another job took the commit
    $this->github->meanwhile = function (Request $request) use ($sha, $other) {
        if (str_contains($request->url(), "/commits/{$sha}/pulls")) {
            BaseCiFailure::query()->create(['project_id' => $this->project->id, 'work_item_id' => $other->id, 'repository_github_id' => 700_000_001, 'sha' => $sha]);
        }
    };

    expect(OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'test'), 700_000_001, $sha))->toBe('known')
        ->and(WorkItem::query()->count())->toBe(1)
        ->and(AgentRun::query()->count())->toBe(0);
});

it('reports red CI it cannot make a ticket of, and leaves the project as it was', function () use ($commit) {
    Exceptions::fake();
    // a lead who left the project may not take items, and no agent works here
    AgentConfig::query()->update(['enabled' => false]);
    $this->project->forceFill(['lead_id' => User::factory()->create()->id])->save();

    expect(OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'test'), 700_000_001, $commit($this)))->toBe('refused')
        ->and(WorkItem::query()->count())->toBe(0)
        ->and(BaseCiFailure::query()->count())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'could not become an item'));
});

it('takes the default type when the type Bug requires a property werkbuch cannot fill', function () use ($commit, $suite, $ticket) {
    TypeProperty::query()->create(['type_id' => WorkItemType::query()->where('name', 'Bug')->value('id'), 'property_id' => Property::factory()->create(['label' => 'Umgebung'])->id, 'required' => true, 'position' => 9]);

    $suite($this, $commit($this));

    expect($ticket()->type_id)->toBe($this->project->default_type_id)
        ->and($ticket()->assignee_id)->toBe($this->kira->id);
});
