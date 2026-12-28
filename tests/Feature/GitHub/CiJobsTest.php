<?php

use App\Access\ProjectRole;
use App\Actions\GitHub\ListEnvironmentKeys;
use App\Domain\GitHub\CiJob;
use App\Events\EventType;
use App\GitHub\Manifest;
use App\Models\AgentThread;
use App\Models\GitHubInstallation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * The CI of the repo of a project through werkbuch (WEBU-256): the end of the log of a job, its history at the branch
 * and starting the failed jobs of a run again, with tokens of the app; the caller never holds one.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $this->project = Project::factory()->identifier('WEB')->create();
    FakeGitHub::link($this->project);
    $this->sha = str_repeat('a', 40);
    $this->github->jobs[7_001] = FakeGitHub::jobJson(7_001, 9_001, 'pest (3)', $this->sha);
    $this->github->runs[9_001] = FakeGitHub::runJson(9_001, $this->sha);
    $this->member = memberOf($this->project, ProjectRole::Member);
    $this->actingAs($this->member, 'web');
});

$grant = fn () => GitHubInstallation::query()->update(['permissions' => json_encode(Manifest::PERMISSIONS)]);

it('reads a failed job and the end of its log from a download without the token', function () {
    $this->github->jobLogs[7_001] = "2026-12-19T09:04:58Z Run vendor/bin/pest\n2026-12-19T09:05:00Z FAILED Tests\\Feature\\WikiTest > saves a page\n";

    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertOk()->assertExactJson(['data' => [
        'job' => [
            'id' => 7_001, 'name' => 'pest (3)', 'workflow_name' => 'CI', 'workflow_run_id' => 9_001, 'run_attempt' => 1, 'head_branch' => 'feature',
            'head_sha' => $this->sha, 'status' => 'completed', 'conclusion' => 'failure', 'html_url' => 'https://github.com/feldwerk/website/actions/runs/9001/job/7001',
            'started_at' => '2026-12-19T09:01:00Z', 'completed_at' => '2026-12-19T09:05:00Z', 'failed_steps' => ['Run tests'],
        ],
        'log' => ['text' => $this->github->jobLogs[7_001], 'truncated' => false, 'bytes' => strlen($this->github->jobLogs[7_001])],
    ]]);

    expect($this->github->logDownloads)->toHaveCount(1)
        ->and($this->github->logDownloads[0]['authorization'])->toBe([])
        ->and(end($this->github->issued)['token'])->toBeString();
});

it('answers only the end of a long log, from the start of a line', function () {
    $lines = array_map(fn (int $n) => sprintf('line %05d of the log', $n), range(1, 2_000));
    $this->github->jobLogs[7_001] = implode("\n", $lines)."\n";

    $log = $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertOk()->json('data.log');

    expect($log['truncated'])->toBeTrue()
        ->and($log['bytes'])->toBe(strlen($this->github->jobLogs[7_001]))
        ->and(strlen($log['text']))->toBeLessThanOrEqual(CiJob::LOG_TAIL)
        ->and($log['text'])->toStartWith('line ')->toEndWith("line 02000 of the log\n");
});

it('keeps the end of a log whose cut falls on a line break, and makes bytes that are no UTF-8 readable', function () {
    expect(CiJob::tail("ab\ncd\n", 4))->toBe(['text' => "cd\n", 'truncated' => true])
        ->and(CiJob::tail('nolinebreak', 4))->toBe(['text' => 'reak', 'truncated' => true])
        // the cut falls on the start of a line: that line stays whole
        ->and(CiJob::tail("ab\ncd\n", 3))->toBe(['text' => "cd\n", 'truncated' => true])
        // the last line alone is longer than the end: its end, never nothing
        ->and(CiJob::tail("ab\n".str_repeat('x', 10)."\n", 5))->toBe(['text' => "xxxx\n", 'truncated' => true])
        ->and(CiJob::tail("ok \xff\n"))->toBe(['text' => "ok ?\n", 'truncated' => false])
        ->and(CiJob::of([]))->toMatchArray(['id' => 0, 'name' => '', 'run_attempt' => 1, 'status' => 'queued', 'failed_steps' => []]);
});

it('refuses what it cannot read: an ID that is no number, a job GitHub does not know, no repo, no answer', function () {
    $this->getJson('/api/v1/projects/WEB/ci/jobs/abc/log')->assertNotFound();
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7002/log')->assertNotFound();

    // a job GitHub knows but whose log is gone
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertNotFound();

    $this->github->jobLogs[7_001] = 'log';
    $this->github->silent[] = '/repos/*/*/actions/jobs/*';
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable');
});

it('has no CI for a project without a repo, and org admins may start it again', function () {
    $admin = User::factory()->admin()->create();
    Project::factory()->identifier('BARE')->create();
    $this->actingAs($admin, 'web');

    $this->getJson('/api/v1/projects/BARE/ci/jobs/7001/log')->assertNotFound();
    $this->postJson('/api/v1/projects/BARE/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)->assertJsonPath('reason', 'no_repository');
});

it('hides the CI of a project from who does not see it', function () {
    $this->project->forceFill(['visibility' => 'private'])->save();
    $this->actingAs(User::factory()->create(), 'web');

    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertNotFound();
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/history')->assertNotFound();
});

it('says when the app no longer reaches the repo, and answers 503 when GitHub breaks off the log', function () use ($grant) {
    $this->github->jobLogs[7_001] = 'log';
    $this->github->refuse['/jobs/*.txt'] = 500;
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable');

    $grant();
    // an address that is no https one werkbuch does not follow, a log that breaks off is no 500
    unset($this->github->refuse['/jobs/*.txt']);
    $this->github->logAddress = 'http://logs.example.com/jobs/7001.txt';
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable');
    $this->github->logAddress = null;
    $this->github->logBreaks = true;
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable');
    expect($this->github->logDownloads)->toHaveCount(1);

    GitHubInstallation::query()->update(['suspended_at' => now()]);
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/log')->assertStatus(503)->assertJsonPath('detail', __('problem.reason.repository_unavailable'));
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)->assertJsonPath('reason', 'repository_unavailable');
});

it('lists the job in the newest runs of its workflow at its branch, every attempt, newest first', function () {
    $green = str_repeat('b', 40);
    $this->github->runs[9_002] = FakeGitHub::runJson(9_002, $green, ['run_attempt' => 2]);
    $this->github->jobs[7_010] = FakeGitHub::jobJson(7_010, 9_002, 'pest (3)', $green);
    $this->github->jobs[7_011] = FakeGitHub::jobJson(7_011, 9_002, 'pest (3)', $green, ['run_attempt' => 2, 'conclusion' => 'success', 'steps' => []]);
    $this->github->jobs[7_012] = FakeGitHub::jobJson(7_012, 9_002, 'lint', $green, ['conclusion' => 'success']);
    $this->github->branchRuns['161335:feature'] = [9_002, 9_001];

    $data = $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/history')->assertOk()->json('data');

    expect($data['job']['id'])->toBe(7_001)
        ->and(array_map(fn (array $row) => [$row['job_id'], $row['run_attempt'], $row['head_sha'], $row['conclusion']], $data['history']))->toBe([
            [7_011, 2, $green, 'success'],
            [7_010, 1, $green, 'failure'],
            [7_001, 1, $this->sha, 'failure'],
        ])
        ->and($data['history'][1]['failed_steps'])->toBe(['Run tests'])
        ->and($this->github->branchRunCalls)->toBe([['branch' => 'feature', 'per_page' => 10]]);
});

it('has no history for a job without branch', function () {
    $this->github->jobs[7_001]['head_branch'] = null;

    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/history')->assertOk()->assertJsonPath('data.history', []);
});

it('starts the failed jobs of a finished run again and names the items of its commit in the event', function () use ($grant) {
    $grant();
    $item = WorkItem::factory()->for($this->project)->create();
    WorkItemLink::factory()->create(['work_item_id' => $item->id, 'head_sha' => $this->sha]);
    WorkItemLink::factory()->create(['work_item_id' => WorkItem::factory()->for($this->project), 'head_sha' => str_repeat('c', 40)]);

    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertExactJson(['data' => [
        'workflow_run_id' => 9_001, 'workflow_name' => 'CI', 'head_branch' => 'feature', 'head_sha' => $this->sha, 'run_attempt' => 2, 'item_ids' => [$item->id], 'queued' => false,
    ]]);

    $event = eventsOf(EventType::GitHubCiRerun, $this->project)->sole();
    expect($this->github->reruns)->toBe([9_001])
        ->and($event->actor_id)->toBe($this->member->id)
        ->and($event->meta)->toMatchArray(['repository' => 'feldwerk/website', 'workflow_run_id' => 9_001, 'run_attempt' => 2, 'item_ids' => [$item->id]])
        ->and(end($this->github->issued)['token'])->toBeString();
});

it('refuses a restart the installation has no permission for, without asking GitHub', function () {
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)
        ->assertJsonPath('reason', 'github_permission_missing')
        ->assertJsonPath('detail', __('problem.detail.github_actions_write_missing', ['account' => 'feldwerk']));

    GitHubInstallation::query()->update(['permissions' => json_encode(['actions' => 'read', 'metadata' => 'read'])]);
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)->assertJsonPath('reason', 'github_permission_missing');

    expect($this->github->reruns)->toBe([])->and($this->github->issued)->toBe([]);
});

it('refuses a run that has not finished, one GitHub does not restart and a run GitHub does not know', function () use ($grant) {
    $grant();
    $this->github->runs[9_001]['status'] = 'in_progress';
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)->assertJsonPath('reason', 'ci_run_not_finished');

    $this->github->runs[9_001]['status'] = 'completed';
    $this->github->refuse['/repos/*/*/actions/runs/*/rerun-failed-jobs'] = 403;
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(409)
        ->assertJsonPath('reason', 'ci_rerun_refused')->assertJsonPath('detail', __('problem.detail.ci_rerun_refused', ['status' => 403]));

    $this->postJson('/api/v1/projects/WEB/ci/runs/9009/rerun-failed-jobs')->assertNotFound();
    expect($this->github->reruns)->toBe([])->and(eventsOf(EventType::GitHubCiRerun))->toHaveCount(0);
});

it('lets only who may change items of the project start CI jobs again', function () use ($grant) {
    $grant();
    $this->actingAs(memberOf($this->project, ProjectRole::Viewer), 'web');

    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.ci_rerun_editors_only'));
    $this->getJson('/api/v1/projects/WEB/ci/jobs/7001/history')->assertOk();
});

/** The token of a run of an agent at a strand on the branch given (`feature` is the branch of the runs of FakeGitHub). */
$agentRun = function (string $step = 'correction', string $branch = 'feature'): AgentThread {
    $bot = AgentWorld::agent([test()->project]);
    $item = WorkItem::factory()->for(test()->project)->create(['assignee_id' => $bot->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $bot->id, 'work_item_id' => $item->id, 'branch' => $branch, 'head_sha' => test()->sha, 'repository_github_id' => 700_000_001]);
    // the token, not the session of the member of beforeEach
    app('auth')->forgetGuards();
    test()->withToken(AgentWorld::token(AgentWorld::run($bot, $item, $step, ['thread_id' => $thread->id])));

    return $thread;
};

it('lets an agent start the failed jobs of a run at its own branch again, and queues a run that has not finished (WEBU-238)', function () use ($grant, $agentRun) {
    $grant();
    $thread = $agentRun();

    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', false);
    expect($this->github->reruns)->toBe([9_001])->and($thread->fresh()->ci_reruns)->toBe([['sha' => $this->sha, 'run' => 9_001, 'attempt' => 2, 'from' => 1]]);

    // an earlier commit's wish goes, the same run is queued once
    $thread->forceFill(['ci_reruns' => [['sha' => str_repeat('0', 40), 'run' => 8_001, 'attempt' => null], ['sha' => $this->sha, 'run' => 9_001, 'attempt' => 2]]])->save();
    $this->github->runs[9_001]['status'] = 'in_progress';
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', true);
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202);
    expect($this->github->reruns)->toBe([9_001])
        ->and($thread->fresh()->ci_reruns)->toBe([['sha' => $this->sha, 'run' => 9_001, 'attempt' => null, 'from' => 1]])
        ->and(eventsOf(EventType::GitHubCiRerun, $this->project)->last()->meta)->toMatchArray(['queued' => true])->toHaveKey('run_id');
});

it('starts nothing an agent queued once its repo belongs to no project any more', function () use ($grant, $agentRun) {
    $grant();
    $thread = $agentRun();
    $this->github->runs[9_001]['status'] = 'in_progress';
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', true);

    ProjectRepository::query()->delete();
    $this->github->runs[9_001]['status'] = 'completed';
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($this->sha, 'completed', 'failure'))->assertStatus(202);

    expect($this->github->reruns)->toBe([])->and($thread->fresh()->ci_reruns)->toHaveCount(1);
});

it('drops what an agent queued at a commit its strand has left, without starting it (WEBU-238)', function () use ($grant, $agentRun) {
    $grant();
    $thread = $agentRun();
    $this->github->runs[9_001]['status'] = 'in_progress';
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertStatus(202)->assertJsonPath('data.queued', true);

    // a new head of its PR before the run finished: the first suite of it completes once the old run is through
    $next = str_repeat('b', 40);
    $thread->forceFill(['head_sha' => $next, 'pr_number' => 12])->save();
    WorkItemLink::factory()->create(['work_item_id' => $thread->work_item_id, 'number' => 12, 'head_sha' => $next]);
    $this->github->runs[9_001]['status'] = 'completed';
    FakeGitHub::deliver($this, 'check_suite', FakeGitHub::checkSuite($next, 'completed', 'success'))->assertStatus(202);

    expect($this->github->reruns)->toBe([])->and($thread->fresh()->ci_reruns)->toBeNull();
});

it('refuses an agent the runs of another branch and every run that changes no code', function () use ($grant, $agentRun) {
    $grant();
    $agentRun('correction', 'agent/WEB-9-other');
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertForbidden()
        ->assertJsonPath('reason', 'agent_forbidden')->assertJsonPath('detail', __('problem.detail.ci_rerun_own_branch'));

    // the same branch name in the repo of another strand is not its branch
    $agentRun()->forceFill(['repository_github_id' => 700_000_009])->save();
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');

    // a review reads only: its token has no `write` at all; an answer to a comment writes, but changes no code
    $agentRun('review');
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertForbidden();
    $agentRun('comment');
    $this->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');

    expect($this->github->reruns)->toBe([])->and(eventsOf(EventType::GitHubCiRerun))->toHaveCount(0);
});

it('names at each installation the permissions of the manifest it has not accepted', function () {
    $this->actingAs(User::factory()->admin()->create(), 'web');
    $this->getJson('/api/v1/github')->assertOk()->assertJsonPath('data.apps.0.installations.0.missing_permissions', null);

    GitHubInstallation::query()->update(['permissions' => json_encode([...Manifest::PERMISSIONS, 'actions' => 'read', 'workflows' => 'admin'])]);
    $this->getJson('/api/v1/github')->assertOk()->assertJsonPath('data.apps.0.installations.0.missing_permissions', ['actions' => 'write']);
});

it('reads only the names of the secrets and variables of an environment, never a value, with a token of its own (WEBU-327)', function () use ($grant) {
    $grant();
    $this->github->environments['production'] = ['secrets' => ['APP_KEY', 'STRIPE_SECRET'], 'variables' => ['APP_URL' => 'https://feldwerk.example.com']];

    $answer = $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertOk()
        ->assertExactJson(['data' => ['environment' => 'production', 'secrets' => ['APP_KEY', 'STRIPE_SECRET'], 'variables' => ['APP_URL']]]);

    $asked = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_ends_with($request->url(), '/access_tokens'))->last();
    expect($answer->getContent())->not->toContain('feldwerk.example.com')
        ->and($asked?->data()['permissions'])->toBe(ListEnvironmentKeys::READ);
});

it('reads every page of the keys of an environment, 30 variables a page as GitHub gives them', function () use ($grant) {
    $grant();
    $this->github->environments['pre prod'] = [
        'secrets' => array_map(fn (int $n) => sprintf('SECRET_%03d', $n), range(1, 120)),
        'variables' => array_combine(array_map(fn (int $n) => sprintf('VAR_%02d', $n), range(1, 35)), array_fill(0, 35, 'value')),
    ];

    $data = $this->getJson('/api/v1/projects/WEB/ci/environments/pre%20prod')->assertOk()->json('data');

    expect($data['environment'])->toBe('pre prod')
        ->and($data['secrets'])->toHaveCount(120)->and(end($data['secrets']))->toBe('SECRET_120')
        ->and($data['variables'])->toHaveCount(35)->and(end($data['variables']))->toBe('VAR_35');
});

it('refuses the keys of an environment without the permission before asking GitHub, an unknown environment, no repo and a hidden project', function () use ($grant) {
    $this->github->environments['production'] = ['secrets' => ['APP_KEY'], 'variables' => []];

    // permissions werkbuch has not read yet, then an installation without `environments: read`
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable')
        ->assertJsonPath('detail', __('problem.detail.github_environments_read_missing', ['account' => 'feldwerk']));
    GitHubInstallation::query()->update(['permissions' => json_encode(['actions' => 'write', 'metadata' => 'read'])]);
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertStatus(503);
    expect($this->github->issued)->toBe([]);

    $grant();
    $this->getJson('/api/v1/projects/WEB/ci/environments/staging')->assertNotFound();
    $this->github->refuse['/repos/*/*/environments/*/variables'] = 500;
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertStatus(503)->assertJsonPath('reason', 'github_unavailable');

    // a request before cached the member: forget it
    app('auth')->forgetGuards();
    $this->project->forceFill(['visibility' => 'private'])->save();
    $this->actingAs(User::factory()->create(), 'web');
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertNotFound();

    app('auth')->forgetGuards();
    ProjectRepository::query()->delete();
    $this->actingAs(User::factory()->admin()->create(), 'web');
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertNotFound();
});

it('lets every run of an agent read the names of the keys of an environment, a review too', function () use ($grant, $agentRun) {
    $grant();
    $this->github->environments['production'] = ['secrets' => ['APP_KEY'], 'variables' => ['APP_URL' => 'https://feldwerk.example.com']];

    $agentRun('review');
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertOk()->assertJsonPath('data.secrets', ['APP_KEY']);
    $agentRun();
    $this->getJson('/api/v1/projects/WEB/ci/environments/production')->assertOk()->assertJsonPath('data.variables', ['APP_URL']);
});
