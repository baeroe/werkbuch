<?php

use App\Access\ProjectRole;
use App\Actions\Manager\QueueManagerRound;
use App\Actions\Questions\WithdrawQuestion;
use App\Domain\Agents\AgentRole;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Question;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\SkillVersion;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ManagerSituation;
use Tests\Support\AgentWorld;

/*
 * Skill proposals through the manager (WEBU-311, spec Skills 5, spec Klaus 8.4): an open proposal stands with its texts
 * in the situation of a round until it is decided; the round asks an org admin a question whose options approve (in
 * the chosen projects, maybe in the manager's version) or reject it, done with the rights of who answers. The round
 * itself decides nothing, and deciding in the settings withdraws the question.
 */

$queue = fn () => QueueManagerRound::run(Actor::system(User::defaultBot(), 'test'));
$proposalsOf = fn (AgentRun $round) => str(ManagerSituation::for($round, 'en'))->after("Open skill proposals, oldest first (proposal · name · skill · project · ticket · proposed):\n\n")->toString();

beforeEach(function () {
    withoutReferenceLinks(); // the texts name no items; the tests count comments and events
    $this->haus = Project::factory()->identifier('HAUS')->create();
    $this->appProject = Project::factory()->identifier('APP')->create();
    $this->klaus = AgentWorld::agent([$this->haus, $this->appProject], ['role' => AgentRole::Manager], 'Klaus');
    $this->bob = AgentWorld::agent([$this->haus, $this->appProject], [], 'Bob');
    $this->rafael = User::factory()->admin()->create(['name' => 'Rafael']);
    $this->proposal = SkillProposal::factory()->create([
        'name' => 'composer-security-update', 'agent_run_id' => AgentRun::factory()->step('task')->create([
            'bot_id' => $this->bob->id, 'project_id' => $this->haus->id, 'work_item_id' => WorkItem::factory()->for($this->haus)->create()->id,
        ])->id,
    ]);
    // the review ticket of the manager, assigned to Rafael
    $this->ticket = WorkItem::factory()->for($this->haus)->create(['title' => 'Skill-Vorschlag composer-security-update prüfen', 'assignee_id' => $this->rafael->id]);
});

/** The question of the round at the review ticket: approve as proposed in both projects, in its own version in APP, or reject. */
$ask = fn (AgentRun $round, array $extra = []) => test()->withToken(AgentWorld::token($round))->postJson('/api/v1/work-items/'.test()->ticket->id.'/questions', [
    'addressee_id' => test()->rafael->id, 'summary' => 'composer-security-update: freigeben?',
    'options' => [
        ['id' => 'approve', 'label' => 'Freigeben in HAUS und APP', 'action' => 'approve_skill', 'proposal_id' => test()->proposal->id, 'project_ids' => ['HAUS', 'APP', test()->appProject->id]],
        ['id' => 'edited', 'label' => 'Freigeben in der Fassung des Managers in APP', 'action' => 'approve_skill', 'proposal_id' => test()->proposal->id, 'project_ids' => ['APP'],
            'description' => 'Before a security update of Composer.', 'body' => "1. `composer update vendor/package --with-dependencies`.\n2. Run the tests."],
        ['id' => 'reject', 'label' => 'Ablehnen', 'action' => 'reject_skill', 'proposal_id' => test()->proposal->id, 'reason' => 'Doppelt zu composer-update.'],
    ],
    ...$extra,
]);

it('puts an open proposal with its texts in the situation of the round until it is decided, once asked as a line', function () use ($queue, $proposalsOf, $ask) {
    $update = SkillProposal::factory()->create(['skill_id' => ($skill = Skill::factory()->create(['name' => 'deploy', 'body' => "Old step.\nSecond."]))->id, 'name' => 'deploy', 'body' => 'New step.']);
    SkillProposal::factory()->create(['status' => SkillProposal::REJECTED, 'name' => 'gone']);

    $round = $queue();
    $item = $this->proposal->workItem;
    expect($proposalsOf($round))->toContain(implode("\n", [
        "{$this->proposal->id} · composer-security-update · new · HAUS · {$item->key} ({$item->state->name}) · {$this->proposal->created_at->toJSON()}",
        '  Description: Before a pull request changes the deployment.',
        '  Reason: I checked the deployment by hand twice.',
        '  Text:',
        '    1. Read `docs/en/deploy.md`.',
        '    2. Run the smoke test.',
    ]))->toContain("{$update->id} · deploy · new version of deploy (version {$skill->version})")
        ->toContain("  Text:\n    New step.\n  Text of the skill now:\n    Old step.\n    Second.")
        ->not->toContain('gone');

    $question = $ask($round)->assertCreated()->json('data.id');
    expect($proposalsOf($round))->toContain("{$this->proposal->id} · composer-security-update · new · HAUS · {$item->key} ({$item->state->name}) · {$this->proposal->created_at->toJSON()}\n  Asked: {$this->ticket->key} (open)\n")
        ->and(Question::query()->findOrFail($question)->options[0]['project_ids'])->toBe([$this->haus->id, $this->appProject->id])
        ->and(Question::query()->findOrFail($question)->options[1]['project_ids'])->toBe([$this->appProject->id]);

    // an answer that decided nothing (an option without action) gives the round the text again, with the question named
    $later = $this->withToken(AgentWorld::token($round))->postJson("/api/v1/work-items/{$this->ticket->id}/questions", ['addressee_id' => $this->rafael->id, 'summary' => 'deploy?',
        'options' => [['id' => 'approve', 'label' => 'Freigeben', 'action' => 'approve_skill', 'proposal_id' => $update->id], ['id' => 'later', 'label' => 'Später']],
    ])->assertCreated()->json('data.id');
    forgetApiAuth();
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$later}/answer", ['option_id' => 'later', 'note' => 'Erst nach dem Release.'])->assertOk();
    expect($proposalsOf($round))->toContain("{$update->id} · deploy · new version of deploy (version {$skill->version}) · ")
        ->toContain("  Asked: {$this->ticket->key} (answered)\n  Description: ");

    $this->actingAs($this->rafael)->postJson("/api/v1/skill-proposals/{$update->id}/reject", ['reason' => 'No.'])->assertOk();
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'reject'])->assertOk();
    expect($proposalsOf($round))->toBe("```text\nnone\n```\n\n");
});

it('gives the texts of at most five proposals a round and the rest a line', function () use ($queue, $proposalsOf) {
    SkillProposal::factory()->count(ManagerSituation::PROPOSALS_WITH_TEXT)->create();

    expect(substr_count($proposalsOf($queue()), '  Text in a later round.'))->toBe(1);
});

it('approves the proposal as proposed in the chosen projects when Rafael picks it, with his rights', function () use ($queue, $ask) {
    $question = $ask($queue())->assertCreated()->json('data.id');

    $this->actingAs($this->rafael)->getJson("/api/v1/questions/{$question}")->assertOk()->assertJsonPath('data.options.0.refusal', null)
        ->assertJsonPath('data.options.0.projects', ['HAUS', 'APP'])->assertJsonPath('data.options.1.projects', ['APP'])
        ->assertJsonPath('data.options.1.body', "1. `composer update vendor/package --with-dependencies`.\n2. Run the tests.");
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'approve'])->assertOk()->assertJsonPath('data.state', 'answered');

    $skill = Skill::query()->where('name', 'composer-security-update')->sole();
    expect($this->proposal->fresh()->only(['status', 'decided_by']))->toBe(['status' => SkillProposal::APPROVED, 'decided_by' => $this->rafael->id])
        ->and(ProjectSkill::query()->where('skill_id', $skill->id)->pluck('project_id')->sort()->values()->all())->toBe(collect([$this->haus->id, $this->appProject->id])->sort()->values()->all())
        ->and(SkillVersion::query()->where('skill_id', $skill->id)->sole()->only(['author_id', 'approved_by']))->toBe(['author_id' => $this->bob->id, 'approved_by' => $this->rafael->id])
        ->and(eventsOf(EventType::ProjectSkillEnabled)->pluck('actor_id')->unique()->all())->toBe([$this->rafael->id]);
});

it('approves the manager\'s version only in its projects, a new version of an existing skill too', function () use ($queue, $ask) {
    $skill = Skill::factory()->create(['name' => 'composer-security-update']);
    $this->proposal->forceFill(['skill_id' => $skill->id])->save();
    $question = $ask($queue())->assertCreated()->json('data.id');

    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'edited'])->assertOk();

    expect($skill->fresh()->only(['description', 'body', 'version']))->toBe(['description' => 'Before a security update of Composer.', 'body' => "1. `composer update vendor/package --with-dependencies`.\n2. Run the tests.", 'version' => $skill->version + 1])
        ->and(ProjectSkill::query()->where('skill_id', $skill->id)->pluck('project_id')->all())->toBe([$this->appProject->id])
        ->and(SkillVersion::query()->where('skill_id', $skill->id)->orderByDesc('version')->first()?->author_id)->toBe($this->rafael->id);
});

it('rejects with the note of the answer, else the reason of the option, as a comment at the ticket of the proposal', function () use ($queue, $ask) {
    $round = $queue();
    $question = $ask($round)->assertCreated()->json('data.id');
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'reject', 'note' => 'Gibt es als composer-update.'])->assertOk();

    expect($this->proposal->fresh()->only(['status', 'decision_reason']))->toBe(['status' => SkillProposal::REJECTED, 'decision_reason' => 'Gibt es als composer-update.'])
        ->and(Comment::query()->where('work_item_id', $this->proposal->work_item_id)->sole()->body_text)->toContain('Gibt es als composer-update.');

    $second = SkillProposal::factory()->create(['name' => 'another']);
    $question = $this->withToken(AgentWorld::token($round))->postJson("/api/v1/work-items/{$this->ticket->id}/questions", ['addressee_id' => $this->rafael->id, 'summary' => 'another?',
        'options' => [['id' => 'reject', 'label' => 'Ablehnen', 'action' => 'reject_skill', 'proposal_id' => $second->id, 'reason' => 'Doppelt.'], ['id' => 'bare', 'label' => 'Ohne Grund', 'action' => 'reject_skill', 'proposal_id' => $second->id]],
    ])->assertCreated()->json('data.id');
    forgetApiAuth();
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'bare'])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'reject'])->assertOk();
    expect($second->fresh()->decision_reason)->toBe('Doppelt.');
});

it('locks the skill actions for a person who is no org admin, and a run token decides nothing at all', function () use ($queue, $ask) {
    $round = $queue();
    $question = $ask($round)->assertCreated()->json('data.id');
    $lead = memberOf($this->haus, ProjectRole::Admin);
    $this->ticket->forceFill(['assignee_id' => $lead->id])->save();
    Question::query()->whereKey($question)->update(['addressee_id' => $lead->id]);
    forgetApiAuth();

    $this->actingAs($lead)->getJson("/api/v1/questions/{$question}")->assertOk()
        ->assertJsonPath('data.options.0.refusal', 'question_skill_forbidden')->assertJsonPath('data.options.2.refusal', 'question_skill_forbidden');
    $this->actingAs($lead)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'approve'])->assertForbidden()->assertJsonPath('reason', 'question_skill_forbidden');
    forgetApiAuth();

    $this->withToken(AgentWorld::token($round))->postJson("/api/v1/skill-proposals/{$this->proposal->id}/approve")->assertForbidden();
    $this->withToken(AgentWorld::token($round))->postJson("/api/v1/skill-proposals/{$this->proposal->id}/reject", ['reason' => 'No.'])->assertForbidden();
    $this->withToken(AgentWorld::token($round))->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'approve'])->assertForbidden();
    expect($this->proposal->fresh()->status)->toBe(SkillProposal::OPEN)->and(Question::query()->findOrFail($question)->state)->toBe(Question::OPEN);

    // the version reaches no run: a bot reads the projects of an option, not its text
    $this->withToken(AgentWorld::token($round))->getJson("/api/v1/questions/{$question}")->assertOk()
        ->assertJsonPath('data.options.1.projects', ['APP'])->assertJsonMissingPath('data.options.1.body')->assertJsonMissingPath('data.options.1.description');
});

it('lets only a person or the round ask a question that decides a proposal, never a work or a review', function (string $step) use ($ask) {
    $run = AgentWorld::run($this->bob, $this->ticket, $step, $step === 'review' ? ['pr_number' => 3, 'head_sha' => str_repeat('a', 40)] : []);

    // a review has no `write` at all; a work may ask, but not this
    $ask($run)->assertForbidden()->assertJsonPath('reason', $step === 'review' ? 'forbidden' : 'agent_forbidden');
    forgetApiAuth();
    $this->actingAs($this->rafael)->postJson("/api/v1/work-items/{$this->ticket->id}/questions", ['addressee_id' => $this->rafael->id, 'summary' => 'Freigeben?',
        'options' => [['id' => 'approve', 'label' => 'Freigeben', 'action' => 'approve_skill', 'proposal_id' => $this->proposal->id]],
    ])->assertCreated();
    expect(Question::query()->count())->toBe(1);
})->with(['task', 'review']);

it('withdraws the open question when the proposal is decided in the settings, replaced or goes with its skill', function (string $way) use ($queue, $ask) {
    $skill = $way === 'delete' ? Skill::factory()->create(['name' => 'composer-security-update']) : null;
    $this->proposal->forceFill(['skill_id' => $skill?->id])->save();
    $question = $ask($queue())->assertCreated()->json('data.id');
    $other = Question::query()->create(['work_item_id' => $this->ticket->id, 'addressee_id' => $this->rafael->id, 'summary' => 'Something else?', 'options' => [['id' => 'yes', 'label' => 'Ja']], 'state' => Question::OPEN]);
    forgetApiAuth();

    match ($way) {
        'approve' => $this->actingAs($this->rafael)->postJson("/api/v1/skill-proposals/{$this->proposal->id}/approve")->assertOk(),
        'reject' => $this->actingAs($this->rafael)->postJson("/api/v1/skill-proposals/{$this->proposal->id}/reject", ['reason' => 'No.'])->assertOk(),
        'replace' => $this->actingAs($this->rafael)->postJson('/api/v1/skill-proposals', ['name' => 'composer-security-update', 'description' => 'D.', 'body' => 'B.', 'reason' => 'R.'])->assertCreated(),
        'delete' => $this->actingAs($this->rafael)->deleteJson("/api/v1/skills/{$skill?->id}")->assertNoContent(),
    };

    expect(Question::query()->findOrFail($question)->state)->toBe(Question::WITHDRAWN)
        ->and($other->fresh()->state)->toBe(Question::OPEN)
        ->and(eventsOf(EventType::QuestionWithdrawn, $this->ticket)->sole()->meta['reason'] ?? null)->toBe(WithdrawQuestion::PROPOSAL_DECIDED);
    $this->actingAs($this->rafael)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'approve'])->assertConflict()->assertJsonPath('reason', 'question_not_open');
})->with(['approve', 'reject', 'replace', 'delete']);

it('refuses a skill action without an open proposal, an unknown project and skill keys at another option', function () use ($queue, $ask) {
    $round = $queue();
    $decided = SkillProposal::factory()->create(['status' => SkillProposal::APPROVED]);
    $ask($round, ['options' => [
        ['id' => 'c', 'label' => 'C', 'action' => 'close', 'proposal_id' => $this->proposal->id, 'reason' => 'R.'],
        ['id' => 'd', 'label' => 'D', 'action' => 'reject_skill'],
        ['id' => 'e', 'label' => 'E', 'action' => 'reject_skill', 'proposal_id' => $this->proposal->id, 'project_ids' => ['HAUS'], 'body' => 'B.'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['options.0.proposal_id', 'options.0.reason', 'options.1.proposal_id', 'options.2.project_ids', 'options.2.body']);
    $this->appProject->forceFill(['archived_at' => now()])->save();
    $ask($round, ['options' => [
        ['id' => 'a', 'label' => 'A', 'action' => 'approve_skill', 'proposal_id' => $decided->id],
        ['id' => 'b', 'label' => 'B', 'action' => 'approve_skill', 'proposal_id' => $this->proposal->id, 'project_ids' => ['NOPE', 'HAUS', 'APP']],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['options.0.proposal_id', 'options.1.project_ids.0', 'options.1.project_ids.2'])
        ->assertJsonMissingValidationErrors(['options.1.project_ids.1']);
    expect(Question::query()->count())->toBe(0);
});
