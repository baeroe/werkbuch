<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Manager\QueueManagerRound;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\RunPrompt;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ManagerSituation;
use Tests\Support\AgentWorld;

/*
 * The backlog of the manager (WEBU-260, spec Klaus 8.5, acceptance 8): every backlog ticket of a project whose backlog
 * it keeps has an allowed way to exactly one place, a ticket with an open question or blocker leaves the situation, a project
 * without the switch is never in it, and werkbuch holds the limit of waiting tickets per developer bot.
 */

$queue = fn () => QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
$as = fn (AgentRun $round) => test()->withToken(AgentWorld::token($round));
$backlogOf = fn (AgentRun $round) => str(ManagerSituation::for($round, 'en'))->after("Backlog of the projects you keep (key · priority · title):\n\n")->before("\n\nDependabot pull requests")->toString();

beforeEach(function () {
    $this->project = Project::factory()->identifier('WEB')->create();
    $this->klaus = AgentWorld::agent([$this->project], ['role' => AgentRole::Manager], 'Klaus');
    $this->bob = AgentWorld::agent([$this->project], [], 'Bob');
    $this->lead = User::query()->findOrFail($this->project->lead_id);
    app(RoleAssignments::class)->setProjectRole($this->lead, $this->project, ProjectRole::Admin);
    $this->workflow = Workflow::query()->findOrFail($this->project->workflow_id);
    $this->states = $this->workflow->states->pluck('id', 'name');
    $this->workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'], 'blocked' => null,
    ]])->save();
    $this->settings = AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'manager_backlog' => true]);
    $this->backlog = fn (string $title, string $priority = 'none', ?Project $project = null) => WorkItem::factory()->create([
        'project_id' => ($project ?? $this->project)->id, 'title' => $title, 'priority' => $priority, 'state_id' => $this->states['Backlog'],
    ]);
});

it('empties the backlog in one round: each ticket to the bot, the lead, a question, deferred, blocked, or a question to close', function () use ($queue, $as, $backlogOf) {
    // a second before midnight: the round after, 15 minutes later, is on the next day (WEBU-297)
    $this->travelTo(now()->setTime(23, 59, 59));
    $doable = ($this->backlog)('Export als CSV', 'high');
    $human = ($this->backlog)('Abnahme am Server', 'medium');
    $unclear = ($this->backlog)('Irgendwas mit Berichten', 'low');
    $later = ($this->backlog)('Umstellung im Januar');
    $done = ($this->backlog)('Login-Fehler');
    $waits = ($this->backlog)('Nach dem Umzug');
    $move = WorkItem::factory()->create(['project_id' => $this->project->id, 'title' => 'Umzug', 'state_id' => $this->states['In Progress']]);
    // a project without the switch: never in the situation
    $off = Project::factory()->identifier('OFF')->create();
    $untouched = ($this->backlog)('Fremdes Ticket', 'urgent', $off);

    $round = $queue();
    expect($backlogOf($round))->toBe(RunPrompt::quote(implode("\n", [
        "{$doable->key} · high · Export als CSV", "{$human->key} · medium · Abnahme am Server", "{$unclear->key} · low · Irgendwas mit Berichten",
        "{$later->key} · none · Umstellung im Januar", "{$done->key} · none · Login-Fehler", "{$waits->key} · none · Nach dem Umzug",
    ])));

    $patch = fn (WorkItem $item, array $body) => $as($round)->patchJson("/api/v1/work-items/{$item->id}", $body)->assertOk();
    $ask = fn (WorkItem $item, array $body) => $as($round)->postJson("/api/v1/work-items/{$item->id}/questions", ['addressee_id' => $this->lead->id, ...$body])->assertCreated();

    $patch($doable, ['assignee_id' => $this->bob->id, 'state_id' => $this->states['Todo'], 'comment' => 'Umsetzbar, an Bob.']);
    $patch($human, ['assignee_id' => $this->lead->id, 'state_id' => $this->states['Todo'], 'comment' => 'Abnahme am laufenden System, nur ein Mensch.']);
    $ask($unclear, ['summary' => 'Welcher Bericht ist gemeint?', 'input' => ['kind' => 'textarea', 'label' => 'Bericht']]);
    // the day once: the next round comes 15 minutes later, maybe on the next day
    $until = now()->addMonth()->toDateString();
    $patch($later, ['deferred_until' => $until, 'comment' => 'Zählt erst ab Januar.']);
    $ask($done, ['summary' => "{$done->key} ist seit PR #200 erledigt, schließen?", 'options' => [['id' => 'close', 'label' => 'Schließen', 'action' => 'close'], ['id' => 'keep', 'label' => 'Behalten']]]);
    $as($round)->postJson("/api/v1/work-items/{$move->id}/relations", ['type_id' => RelationType::query()->where('built_in', 'blocks')->value('id'), 'target_id' => $waits->id])->assertCreated();

    // the next round sees an empty backlog and two open questions; the titles and descriptions stayed
    $round->forceFill(['status' => 'succeeded', 'finished_at' => now()])->save();
    $this->travel(15)->minutes();
    $next = $queue();
    expect($backlogOf($next))->toBe(RunPrompt::quote('none'))
        ->and(Question::query()->where('state', Question::OPEN)->where('asked_by', $this->klaus->id)->pluck('work_item_id')->sort()->values()->all())->toBe(collect([$unclear->id, $done->id])->sort()->values()->all())
        ->and(ManagerSituation::for($next, 'en'))->toContain("{$unclear->key} · {$this->lead->name} · Welcher Bericht ist gemeint?")->not->toContain('Fremdes Ticket')
        ->and($doable->fresh())->assignee_id->toBe($this->bob->id)->state_id->toBe($this->states['Todo'])
        ->and($human->fresh())->assignee_id->toBe($this->lead->id)->state_id->toBe($this->states['Todo'])
        ->and($later->fresh()->deferred_until?->toDateString())->toBe($until)
        ->and($untouched->fresh()->updated_at->toJSON())->toBe($untouched->updated_at->toJSON())
        ->and(WorkItem::query()->whereKey([$doable->id, $human->id, $unclear->id, $later->id, $done->id, $waits->id])->pluck('title')->sort()->values()->all())
        ->toBe(['Abnahme am Server', 'Export als CSV', 'Irgendwas mit Berichten', 'Login-Fehler', 'Nach dem Umzug', 'Umstellung im Januar']);

    // answered or unblocked, a ticket is back in the backlog for the round after
    Question::query()->where('work_item_id', $unclear->id)->update(['state' => Question::ANSWERED, 'answered_at' => now()]);
    $move->update(['state_id' => $this->states['Done'], 'closed_at' => now()]);
    expect($backlogOf($next))->toBe(RunPrompt::quote("{$unclear->key} · low · Irgendwas mit Berichten\n{$waits->key} · none · Nach dem Umzug"));
});

it('refuses a round that gives a developer bot more waiting tickets than the project allows', function () use ($queue, $as) {
    $this->settings->update(['manager_max_waiting' => 2]);
    // waiting: assigned, open and not begun; one in progress, one done and one of another project do not count
    WorkItem::factory()->create(['project_id' => $this->project->id, 'assignee_id' => $this->bob->id, 'state_id' => $this->states['Todo']]);
    WorkItem::factory()->create(['project_id' => $this->project->id, 'assignee_id' => $this->bob->id, 'state_id' => $this->states['In Progress']]);
    WorkItem::factory()->create(['project_id' => $this->project->id, 'assignee_id' => $this->bob->id, 'state_id' => $this->states['Done'], 'closed_at' => now()]);
    $other = Project::factory()->identifier('OTH')->create();
    WorkItem::factory()->create(['project_id' => $other->id, 'assignee_id' => $this->bob->id, 'state_id' => $this->states['Todo']]);
    $first = ($this->backlog)('Erstes', 'high');
    $second = ($this->backlog)('Zweites');
    $round = $queue();
    $give = fn (WorkItem $item, User $to) => $as($round)->patchJson("/api/v1/work-items/{$item->id}", ['assignee_id' => $to->id, 'state_id' => $this->states['Todo']]);

    $give($first, $this->bob)->assertOk();
    $give($second, $this->bob)->assertConflict()->assertJsonPath('reason', 'manager_max_waiting')
        ->assertJsonPath('detail', 'Bob already waits with 2 tickets not yet started in this project (at most 2). Leave the rest in the backlog until the next round.');
    expect($second->fresh())->assignee_id->toBeNull()->state_id->toBe($this->states['Backlog']);
    // nor through a new ticket for the bot
    $as($round)->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Bug', 'assignee_id' => $this->bob->id])
        ->assertConflict()->assertJsonPath('reason', 'manager_max_waiting');

    // the lead as assignee passes; once the bot began its tickets, the round may give it more
    $give($second, $this->lead)->assertOk();
    WorkItem::query()->where('assignee_id', $this->bob->id)->where('state_id', $this->states['Todo'])->update(['state_id' => $this->states['In Progress']]);
    $give(($this->backlog)('Drittes'), $this->bob)->assertOk();

    // a person is not held to the limit
    $this->actingAs($this->lead)->patchJson("/api/v1/work-items/{$second->id}", ['assignee_id' => $this->bob->id])->assertOk();
    $this->actingAs($this->lead)->patchJson('/api/v1/work-items/'.($this->backlog)('Viertes')->id, ['assignee_id' => $this->bob->id])->assertOk();
    expect(WorkItem::query()->where('assignee_id', $this->bob->id)->where('project_id', $this->project->id)->whereIn('state_id', [$this->states['Backlog'], $this->states['Todo']])->count())->toBe(3);
});
