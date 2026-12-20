<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\AgentRuns\EnqueueRun;
use App\Actions\GitHub\DisconnectGitHub;
use App\Actions\Manager\QueueManagerRound;
use App\Agents\AgentConsumer;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\GitHub\Manifest;
use App\Jobs\QueueManagerRoundJob;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\GitHubInstallation;
use App\Models\GitHubRepository;
use App\Models\Organization;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\Actor;
use App\Support\ManagerRounds;
use App\Support\RunPrompts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * The round of the manager (WEBU-254, spec Klaus 8.2 to 8.4): a run `manage` without project, item or strand, queued
 * every interval while none waits or runs, handed only to a runner of protocol 4 with the repos it reads and the
 * situation as data; its token may what 8.3 allows without a question and nothing else; the fourth nudge of one ticket
 * a day is refused.
 */

$queue = fn () => QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
$claim = fn (string $token, int $protocol = Protocol::MANAGE_VERSION) => test()->postJson('/api/runner/claim', [], AgentWorld::headers($token, $protocol));
$as = fn (AgentRun $round) => test()->withToken(AgentWorld::token($round));

beforeEach(function () {
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $this->bob = AgentWorld::agent([$this->project], [], 'Bob');
    $this->workflow = Workflow::query()->findOrFail($this->project->workflow_id);
    $this->states = $this->workflow->states->pluck('id', 'name');
    $this->workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'], 'blocked' => null,
    ]])->save();
});

it('queues a round every interval while none waits or runs', function () use ($queue) {
    (new QueueManagerRoundJob)->handle();
    $round = AgentRun::query()->sole();

    expect($round->type)->toBe(RunType::Manage)
        ->and($round->project_id)->toBeNull()->and($round->work_item_id)->toBeNull()->and($round->thread_id)->toBeNull()
        ->and($round->light)->toBeTrue()->and($round->causes)->toBe([['kind' => 'round']])->and($round->bot_id)->toBe($this->klaus->id)
        ->and($round->type->timeoutMinutes($round->light))->toBe(15)
        ->and(ManagerRounds::current()?->id)->toBe($round->id)->and(ManagerRounds::nextAt())->toBeNull()
        ->and(eventsOf(EventType::AgentRunQueued, $round)->sole()->project_id)->toBeNull()
        ->and(collect(app(Schedule::class)->events())->contains(fn ($event) => $event->description === QueueManagerRoundJob::class))->toBeTrue()
        ->and((new QueueManagerRoundJob)->middleware())->toHaveCount(1);

    // one waits: no second one, and none before the interval is over
    expect($queue())->toBeNull();
    $round->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    expect(ManagerRounds::current())->toBeNull()
        ->and(ManagerRounds::nextAt()?->toJSON())->toBe($round->created_at->addMinutes(15)->toJSON())
        ->and($queue())->toBeNull();

    $this->travel(15)->minutes();
    expect($queue()?->type)->toBe(RunType::Manage)->and(AgentRun::query()->count())->toBe(2);
});

it('queues no round without an active manager, and only a round has no project', function () use ($queue) {
    $this->klaus->forceFill(['disabled_at' => now()])->save();
    expect(AgentConfig::manager())->toBeNull()->and(ManagerRounds::nextAt())->toBeNull()->and($queue())->toBeNull();

    $actor = Actor::system(User::defaultBot(), 'test');
    expect(fn () => EnqueueRun::run($actor, $this->klaus, $this->project, null, 'manage', null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => EnqueueRun::run($actor, $this->bob, null, null, 'work', null))->toThrow(InvalidArgumentException::class);
});

it('hands a round only to a runner of protocol 4, with the repos it reads and the situation as data', function () use ($queue, $claim) {
    $github = FakeGitHub::connected();
    FakeGitHub::link($this->project);
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'manager_backlog' => true]);
    // a repo the app no longer reaches is left out of the round
    $gone = Project::factory()->identifier('OLD')->create();
    $github->secondApp();
    FakeGitHub::link($gone, 'feldwerk-labs/app');
    AgentProjectSettings::factory()->create(['project_id' => $gone->id, 'manager_backlog' => true]);
    GitHubRepository::query()->where('full_name', 'feldwerk-labs/app')->update(['removed_at' => now()]);

    // the situation: a run that failed, a backlog ticket, a paused, a red and a silent strand, questions
    $failed = AgentWorld::run($this->bob, $this->project, 'task', ['status' => RunStatus::Failed, 'finished_at' => now(), 'error' => 'github']);
    $backlog = WorkItem::factory()->create(['project_id' => $this->project->id, 'title' => 'Export als CSV', 'state_id' => $this->states['Backlog'], 'priority' => 'high']);
    WorkItem::factory()->create(['project_id' => $this->project->id, 'title' => 'Später', 'state_id' => $this->states['Backlog'], 'deferred_until' => now()->addWeek()->toDateString()]);
    $strand = fn (array $attributes) => AgentThread::factory()->create(['bot_id' => $this->bob->id, 'work_item_id' => WorkItem::factory()->create(['project_id' => $this->project->id])->id, ...$attributes]);
    $paused = $strand(['status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person', 'pause_kind' => 'person', 'pause_cause' => 'stuck', 'paused_at' => now()]);
    // held for a person once, resumed, now waiting for GitHub: what it held for before is not its reason now
    $disconnected = $strand(['status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON, 'pause_kind' => 'person', 'pause_cause' => 'transient', 'paused_at' => now()]);
    $red = $strand(['repository_github_id' => 700_000_001, 'pr_number' => 41]);
    $link = WorkItemLink::factory()->create(['work_item_id' => $red->work_item_id, 'number' => 41]);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'failure', 'head_sha' => $link->head_sha]);
    $cancelled = $strand(['repository_github_id' => 700_000_001, 'pr_number' => 42]);
    $link = WorkItemLink::factory()->create(['work_item_id' => $cancelled->work_item_id, 'number' => 42]);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 2, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'cancelled', 'head_sha' => $link->head_sha]);
    $silent = $strand([]);
    AgentWorld::run($this->bob, WorkItem::query()->findOrFail($silent->work_item_id), 'task', ['thread_id' => $silent->id, 'status' => RunStatus::Succeeded, 'finished_at' => now()->subHours(2)]);
    // a backlog ticket with an open question waits for the answer: not in the backlog (WEBU-260)
    $asked = WorkItem::factory()->create(['project_id' => $this->project->id, 'title' => 'Gefragt', 'state_id' => $this->states['Backlog']]);
    Question::factory()->create(['work_item_id' => $asked->id, 'asked_by' => $this->klaus->id, 'summary' => 'Ist das noch nötig?']);
    Question::factory()->create(['work_item_id' => $backlog->id, 'asked_by' => $this->klaus->id, 'summary' => 'Schließen?', 'options' => [['id' => 'yes', 'label' => 'Ja', 'action' => 'close'], ['id' => 'no', 'label' => 'Nein']], 'state' => Question::ANSWERED, 'option_id' => 'yes', 'note' => 'ja, weg damit', 'answered_at' => now()]);

    $round = $queue();
    [, $token] = AgentWorld::runner();

    // the runner of today speaks protocol 3: it gets no round, the round waits
    $claim($token, Protocol::VERSION)->assertOk()->assertJsonPath('run', null);
    $answer = $claim($token)->assertOk()->json('run');

    expect($answer['id'])->toBe($round->id)->and($answer['type'])->toBe('manage')->and($answer['light'])->toBeTrue()
        ->and($answer['project'])->toBeNull()->and($answer['item'])->toBeNull()->and($answer['thread'])->toBeNull()->and($answer['git'])->toBeNull()
        ->and($answer['timeout_minutes'])->toBe(15)->and($answer['werkbuch']['token'])->toContain('|wb_')
        ->and($answer['repositories'])->toHaveCount(1)
        ->and($answer['repositories'][0])->toMatchArray(['project' => ['id' => $this->project->id, 'identifier' => 'WEB'], 'full_name' => 'feldwerk/website', 'default_branch' => 'main'])
        ->and($answer['repositories'][0]['token'])->not->toBeEmpty()
        ->and($round->fresh()->status)->toBe(RunStatus::Running);

    $system = $answer['system_prompt'];
    $prompt = $answer['prompt'];
    expect($system)->toStartWith("# Contract\n\nYou are Klaus, the manager of the team in werkbuch.")
        ->toContain('`manager_brake`')->toContain("# Handbook\n\n".trim(File::get(RunPrompts::handbookPath('en'))))->not->toContain('# Working rules')
        ->and($prompt)->toStartWith('Cause: your round as the manager.')
        ->toContain("{$failed->id} · {$failed->workItem->key} · work · failed · github")
        ->toContain("{$backlog->key} · high · Export als CSV")->not->toContain('Später')
        ->toContain(WorkItem::query()->findOrFail($paused->work_item_id)->key.' · Bob · needs_person (person, stuck)')
        ->toContain(WorkItem::query()->findOrFail($disconnected->work_item_id)->key.' · Bob · '.DisconnectGitHub::REASON.' · ')
        ->toContain(WorkItem::query()->findOrFail($red->work_item_id)->key.' · Bob · #41 · red')
        ->toContain(WorkItem::query()->findOrFail($cancelled->work_item_id)->key.' · Bob · #42 · cancelled')
        ->toContain(WorkItem::query()->findOrFail($silent->work_item_id)->key.' · Bob · ')
        ->not->toContain('Gefragt')
        ->toContain("{$asked->key} · ".User::query()->findOrFail(Question::query()->where('summary', 'Ist das noch nötig?')->value('addressee_id'))->name.' · Ist das noch nötig?')
        ->toContain("{$backlog->key} · Schließen? · Ja (`close`) · ja, weg damit")
        ->toContain(RunPrompts::DATA);
});

it('puts the handbook in the language of the organization into the round', function () use ($queue) {
    Organization::current()->update(['locale' => 'de']);
    $round = $queue();

    expect(RunPrompts::for($round->fresh())['system_prompt'])->toContain("# Handbook\n\n".trim(File::get(RunPrompts::handbookPath('de'))));
});

it('lets the token of a round assign, move, defer, relate and comment, never close or change what a person decides', function () use ($queue, $as) {
    $round = $queue();
    $item = WorkItem::factory()->create(['project_id' => $this->project->id, 'state_id' => $this->states['Backlog']]);
    $other = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $patch = fn (array $body) => $as($round)->patchJson("/api/v1/work-items/{$item->id}", $body);

    $patch(['assignee_id' => $this->bob->id, 'state_id' => $this->states['Todo'], 'comment' => 'Umsetzbar, an Bob.'])->assertOk()
        ->assertJsonPath('data.assignee_id', $this->bob->id)->assertJsonPath('data.state_id', $this->states['Todo']);
    $patch(['deferred_until' => now()->addWeek()->toDateString()])->assertOk();
    $as($round)->postJson("/api/v1/work-items/{$item->id}/comments", ['body' => 'Zurückgestellt bis nächste Woche.'])->assertCreated();
    $as($round)->postJson("/api/v1/work-items/{$other->id}/relations", ['type_id' => RelationType::query()->where('built_in', 'blocks')->value('id'), 'target_id' => $item->id])->assertCreated();

    // closing, cancelling, title, description, labels, wiki, settings and cancelling runs stay a question to a person
    foreach ([['state_id' => $this->states['Done']], ['state_id' => $this->states['Cancelled']], ['title' => 'Neu'], ['description' => 'Anders'], ['label_ids' => []], ['priority' => 'high']] as $body) {
        $patch($body)->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    }
    $as($round)->postJson('/api/v1/projects/'.$this->project->id.'/pages', ['title' => 'Notizen'])->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $as($round)->patchJson('/api/v1/organization', ['manager_interval' => 5])->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $as($round)->postJson('/api/v1/projects/'.$this->project->id.'/repository/confirm-guard')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $running = AgentWorld::run($this->bob, $other);
    $as($round)->postJson("/api/v1/runs/{$running->id}/cancel")->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    expect($item->fresh()->closed_at)->toBeNull();
});

it('refuses the fourth nudge of one ticket on one day with manager_brake', function () use ($queue, $as) {
    $round = $queue();
    $item = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $failed = fn () => AgentWorld::run($this->bob, $item, 'task', ['status' => RunStatus::Failed, 'finished_at' => now()]);
    $retry = fn (AgentRun $run) => $as($round)->postJson("/api/v1/runs/{$run->id}/retry");

    $retry($failed())->assertCreated();
    $retry($failed())->assertCreated();
    // CI started again for the head of the ticket counts too
    $token = PersonalAccessToken::query()->where('agent_run_id', $round->id)->latest('id')->firstOrFail();
    DB::transaction(fn () => EventRecorder::record(EventType::GitHubCiRerun, new Actor($this->klaus, Actor::VIA_API, token: $token), $this->project, $this->project, [], ['item_ids' => [$item->id]]));
    expect(ManagerRounds::nudges($item->id))->toBe(3)->and(ManagerRounds::nudges())->toBe(3);

    $retry($failed())->assertConflict()->assertJsonPath('reason', 'manager_brake')
        ->assertJsonPath('detail', "The manager nudged {$item->key} 3 times today. Ask the responsible person instead (a question with your diagnosis).");

    // another ticket, a person and the next day are not braked
    $next = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $retry(AgentWorld::run($this->bob, $next, 'task', ['status' => RunStatus::Failed, 'finished_at' => now()]))->assertCreated();
    $this->travel(1)->days();
    $retry($failed())->assertCreated();
});

it('lets a round run failed CI jobs again and resume a strand that waits for GitHub, and brakes both without asking GitHub', function () use ($queue, $as) {
    $github = FakeGitHub::connected();
    FakeGitHub::link($this->project);
    GitHubInstallation::query()->update(['permissions' => json_encode(Manifest::PERMISSIONS)]);
    $sha = str_repeat('a', 40);
    $github->runs[9_001] = FakeGitHub::runJson(9_001, $sha);
    $item = WorkItem::factory()->create(['project_id' => $this->project->id, 'state_id' => $this->states['Pending'], 'assignee_id' => $this->bob->id]);
    WorkItemLink::factory()->create(['work_item_id' => $item->id, 'head_sha' => $sha]);
    $round = $queue();
    $rerun = fn () => $as($round)->postJson('/api/v1/projects/WEB/ci/runs/9001/rerun-failed-jobs');
    $resume = fn () => $as($round)->postJson("/api/v1/work-items/{$item->id}/agent/resume");

    $rerun()->assertStatus(202)->assertJsonPath('data.item_ids', [$item->id]);
    $rerun()->assertStatus(202);
    $thread = AgentThread::factory()->create([
        'bot_id' => $this->bob->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON,
        'repository_github_id' => 700_000_001, 'branch' => 'agent/WEB-1-form', 'pr_number' => 24,
    ]);
    $resume()->assertOk()->assertJsonPath('data.braked', false);
    expect($thread->fresh()->status)->toBe(AgentThread::OPEN)->and(ManagerRounds::nudges($item->id))->toBe(3);

    // the fourth: refused before GitHub is asked, the strand stays paused
    $rerun()->assertConflict()->assertJsonPath('reason', 'manager_brake');
    $thread->refresh()->forceFill(['status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON])->save();
    $resume()->assertConflict()->assertJsonPath('reason', 'manager_brake');
    expect($github->reruns)->toBe([9_001, 9_001])->and($thread->fresh()->status)->toBe(AgentThread::PAUSED);
});

it('counts an assignment or a move of a round that wakes the agent as a nudge, never its comment', function () use ($queue, $as) {
    consumers(AgentConsumer::class);
    $round = $queue();
    $item = WorkItem::factory()->create(['project_id' => $this->project->id, 'state_id' => $this->states['Backlog']]);
    $patch = fn (array $body) => $as($round)->patchJson("/api/v1/work-items/{$item->id}", $body);
    $runs = fn () => AgentRun::query()->where('work_item_id', $item->id)->count();

    // a comment of a round, a mention too, wakes no agent
    $as($round)->postJson("/api/v1/work-items/{$item->id}/comments", ['body' => "@{$this->bob->handle} bitte weitermachen"])->assertCreated();
    expect($runs())->toBe(0)->and(ManagerRounds::nudges($item->id))->toBe(0);

    $patch(['assignee_id' => $this->bob->id, 'state_id' => $this->states['Todo']])->assertOk();
    expect($runs())->toBe(1)->and(ManagerRounds::nudges($item->id))->toBe(1);

    foreach ([1, 2] as $ignored) {
        $as($round)->postJson('/api/v1/runs/'.AgentWorld::run($this->bob, $item, 'task', ['status' => RunStatus::Failed, 'finished_at' => now()])->id.'/retry')->assertCreated();
    }
    expect(ManagerRounds::nudges($item->id))->toBe(3);

    $patch(['state_id' => $this->states['Backlog']])->assertConflict()->assertJsonPath('reason', 'manager_brake');
    $patch(['assignee_id' => $this->klaus->id])->assertConflict()->assertJsonPath('reason', 'manager_brake');
    // a person still may
    $this->actingAs(User::factory()->admin()->create())->patchJson("/api/v1/work-items/{$item->id}", ['state_id' => $this->states['Backlog']])->assertOk();
});

it('shows the rounds under runs to org admins only, with their usage', function () use ($queue) {
    $round = $queue();
    $round->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now(), 'usage' => ['input' => 1200, 'output' => 300]])->save();
    $member = User::factory()->create();
    app(RoleAssignments::class)->setProjectRole($member, $this->project, ProjectRole::Member);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->getJson('/api/v1/runs?filter[type]=manage')->assertOk()->assertJsonPath('data.0.id', $round->id)
        ->assertJsonPath('data.0.project_id', null)->assertJsonPath('data.0.usage.input', 1200);
    $this->actingAs($member)->getJson('/api/v1/runs')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($member)->getJson("/api/v1/runs/{$round->id}")->assertNotFound();
});
