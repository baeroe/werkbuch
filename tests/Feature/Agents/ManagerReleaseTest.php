<?php

use App\Access\ProjectRole;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Manager\QueueManagerRound;
use App\Actions\Questions\AskQuestion;
use App\Actions\Releases\PublishRelease;
use App\Actions\WorkItems\AddRelation;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\RunPrompt;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\Actor;
use App\Support\ManagerSituation;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * The releases in the situation of a round (WEBU-266, spec Klaus 8.4, Zu tun 9): WEB releases by tag and prepares by PR,
 * Mara leads it. The open release ticket comes with its tickets, the commits on `main` since the last release, what
 * blocks it (the release PR with CI and review) and every open question at it, also one of werkbuch.
 */

$queue = fn () => QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
$releasesOf = fn (AgentRun $round) => str(ManagerSituation::for($round, 'en'))->after("Release tickets of the projects that release by tag (key · title · preparation · tag patterns · last release · base branch):\n\n")->before("\n\nOpen skill proposals")->trim()->toString();

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $this->mara = User::factory()->create(['name' => 'Mara']);
    $this->project = Project::factory()->identifier('WEB')->member($this->mara, ProjectRole::Admin)->create(['lead_id' => $this->mara->id]);
    FakeGitHub::link($this->project);
    $this->klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    LinkRepository::run(Actor::system(User::factory()->admin()->create(), 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'base_branch' => 'main', 'release' => ['mode' => 'tags', 'prepare' => 'pull_request']]);
    $this->login = WorkItem::factory()->for($this->project)->create(['title' => 'Login']);
    $this->first = $this->github->commit("feat: login ({$this->login->key})\n\nWith a form.");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('a', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $this->ticket = WorkItem::query()->findOrFail(ProjectRepository::query()->sole()->release_open_item_id);
});

it('names the open release ticket with its tickets, the commits since the last release, its preparation and every open question', function () use ($queue, $releasesOf) {
    $head = fn (string $title) => [$this->ticket->key.' · '.$this->ticket->title.' · pull_request · v{major}.{minor}.{patch}, v{major}.{minor}.{patch}-rc.{n} · ba5e000 · main',
        '  Tickets (key · state · title):', "  - {$this->login->key} · {$this->login->state->name} · Login", '  Commits on main since ba5e000, newest first:', '  - '.substr($this->first, 0, 7).' feat: login ('.$this->login->key.')',
        '  Blocked by (key · state · pull request · CI · review):', $title];
    $round = $queue();
    expect($releasesOf($round))->toBe(RunPrompt::quote(implode("\n", $head('  - none'))));

    // the preparation as Klaus makes it, its PR green and approved; Klaus asks, then a ticket joins the release
    $prepare = WorkItem::factory()->for($this->project)->create(['title' => 'Release v0.5.0 vorbereiten']);
    AddRelation::run(actor($this->mara), $prepare, ['type_id' => RelationType::query()->where('built_in', 'blocks')->value('id'), 'target_id' => $this->ticket->id]);
    $thread = AgentThread::factory()->create(['work_item_id' => $prepare->id, 'bot_id' => $this->klaus->id, 'pr_number' => 14, 'repository_github_id' => 700_000_001]);
    $link = WorkItemLink::factory()->create(['work_item_id' => $prepare->id, 'number' => 14, 'thread_id' => $thread->id, 'review' => 'approve']);
    WorkItemLinkCheck::query()->create(['work_item_link_id' => $link->id, 'check_run_id' => 1, 'name' => 'tests', 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => $link->head_sha]);
    // Login joined a second before Klaus asks
    $this->travel(1)->seconds();
    $this->withToken(AgentWorld::token($round))->postJson("/api/v1/work-items/{$this->ticket->id}/questions", ['addressee_id' => $this->mara->id, 'summary' => 'v0.5.0: Login',
        'options' => [['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0'], ['id' => 'later', 'label' => 'Später']]])->assertCreated();
    $this->travel(1)->minutes();
    $export = WorkItem::factory()->for($this->project)->create(['title' => 'Export']);
    $second = $this->github->commit("fix: export ({$export->key})");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('b', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    // werkbuch asks too (a failed release): Klaus reads it as an open release question
    $this->travel(1)->seconds();
    AskQuestion::run(Actor::automation(PublishRelease::REASON), $this->ticket, ['addressee_id' => $this->mara->id, 'summary' => 'Das Release ist gescheitert.', 'options' => [['id' => 'mine', 'label' => 'Übernehme ich']]]);

    $lines = $head("  - {$prepare->key} · {$prepare->state->name} · #14 · success · approve");
    array_splice($lines, 3, 0, ["  - {$export->key} · {$export->state->name} · Export"]);
    array_splice($lines, 5, 0, ['  - '.substr($second, 0, 7).' fix: export ('.$export->key.')']);
    expect($releasesOf($round))->toBe(RunPrompt::quote(implode("\n", [...$lines,
        "  Open question · Klaus → Mara · v0.5.0: Login · tickets since: {$export->key}",
        '  Open question · werkbuch → Mara · Das Release ist gescheitert. · tickets since: -',
    ])));

    // „Später“ answered a second after Export joined: the round says until when no release question goes
    $this->travel(1)->seconds();
    $at = now()->startOfSecond();
    Question::query()->where('asked_by', $this->klaus->id)->update(['state' => Question::ANSWERED, 'option_id' => 'later', 'answered_at' => $at]);
    expect($releasesOf($round))->toEndWith('  Put off („later“): no release question before '.$at->addDay()->toJSON().", unless a ticket joins.\n```");
});

it('names a ticket that joins in the second of the question as since (WEBU-288)', function () use ($queue, $releasesOf) {
    // Klaus asks at .3 s, a push relates Export at .8 s of the same second: the relation keeps the whole second only
    $this->travelTo(now()->addSecond()->setMicrosecond(300_000));
    $round = $queue();
    AskQuestion::run(actor($this->klaus), $this->ticket, ['addressee_id' => $this->mara->id, 'summary' => 'v0.5.0: Login', 'options' => [['id' => 'later', 'label' => 'Später']]]);
    $this->travelTo(now()->setMicrosecond(800_000));
    $export = WorkItem::factory()->for($this->project)->create(['title' => 'Export']);
    $this->github->commit("fix: export ({$export->key})");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('b', 40), 'main', 'mara-feldwerk'))->assertStatus(202);

    expect($releasesOf($round))->toContain("  Open question · Klaus → Mara · v0.5.0: Login · tickets since: {$export->key}\n");
});

it('says when GitHub does not answer, shortens long lists, and leaves out closed tickets and projects without tags', function () use ($queue, $releasesOf) {
    $round = $queue();
    $this->github->refuse['/repos/*/*/compare/*'] = 502;
    expect($releasesOf($round))->toContain("  Commits on main since ba5e000, newest first:\n  - GitHub did not answer: GitHub refused compare with 502.\n");

    unset($this->github->refuse['/repos/*/*/compare/*']);
    foreach (range(1, ManagerSituation::LIMIT) as $n) {
        $last = $this->github->commit("chore: step {$n}");
    }
    expect($releasesOf($round))->toContain('  - '.substr($last, 0, 7).' chore: step '.ManagerSituation::LIMIT."\n")->toContain("  - … 1 more\n")
        ->not->toContain('feat: login');

    // more tickets than the limit: the lowest numbers, then how many more (WEBU-288)
    $relates = RelationType::query()->where('built_in', 'relates')->value('id');
    $joined = WorkItem::factory()->for($this->project)->count(ManagerSituation::LIMIT + 1)->create(['title' => 'Joined']);
    $joined->each(fn (WorkItem $item) => AddRelation::run(actor($this->mara), $item, ['type_id' => $relates, 'target_id' => $this->ticket->id]));
    expect(str($releasesOf($round))->between("  Tickets (key · state · title):\n", '  Commits on')->toString())
        ->toStartWith("  - {$this->login->key} · ")->toContain("  - {$joined[ManagerSituation::LIMIT - 2]->key} · ")->not->toContain("{$joined[ManagerSituation::LIMIT - 1]->key} · ")
        ->toEndWith("  - … 2 more\n");

    ProjectRepository::query()->update(['release_mode' => 'branches', 'release_branch' => 'live']);
    expect($releasesOf($round))->toBe(RunPrompt::quote('none'));
    ProjectRepository::query()->update(['release_mode' => 'tags', 'released_sha' => null]);
    expect($releasesOf($round))->toContain("since -, newest first:\n  - none\n");
    $this->ticket->forceFill(['closed_at' => now()])->save();
    expect($releasesOf($round))->toBe(RunPrompt::quote('none'));
});
