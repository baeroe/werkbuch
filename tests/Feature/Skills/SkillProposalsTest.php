<?php

use App\Access\ProjectRole;
use App\Actions\Skills\ProposeSkill;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\SkillVersion;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\RunPrompts;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;
use Tests\TestCase;

/*
 * Proposals of skills (WEBU-168, spec Skills 5): an agent in a run of the kind work proposes a new skill or a new version
 * of one switched on in the project of its run; nothing a later run gets changes until an org admin approves it. An
 * approval makes the next version (author the agent), a new skill active and switched on in the project of the run; a
 * rejection puts the reason as a comment at the item of the proposal. A run token only proposes and lists them without
 * text (WEBU-310), a review not even proposes.
 */

beforeEach(function () {
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $this->kira = AgentWorld::agent([$this->project]);
    $this->admin = User::factory()->admin()->create();
});

/** A run of Kira of this kind at a fresh item of the project. */
$run = fn (string $type = 'task') => AgentRun::factory()->step($type)->create([
    'bot_id' => test()->kira->id, 'project_id' => test()->project->id,
    'work_item_id' => WorkItem::factory()->for(test()->project)->create()->id,
    ...($type === 'review' ? ['pr_number' => 3, 'head_sha' => str_repeat('a', 40)] : []),
]);

/** What a run of the project gets of a skill: its line in the prompt (or null) and the text `read` answers (or the status). */
$reaches = function (TestCase $t, Closure $run, Skill|string $skill): array {
    $next = $run();
    $skill = is_string($skill) ? Skill::query()->where('name', $skill)->first() : $skill;
    $prompt = RunPrompts::for($next)['system_prompt'];
    if ($skill === null) {
        return ['prompt' => $prompt, 'read' => 404];
    }
    $answer = McpClient::for($t, AgentWorld::token($next))->call('skills', ['action' => 'read', 'project' => 'WEBU', 'skill' => $skill->id]);

    return ['prompt' => $prompt, 'read' => $answer['structuredContent']['data']['body'] ?? $answer['structuredContent']['status']];
};

/** Proposes through a way: REST or MCP with the token of a run, or REST in the session of an org admin; the proposal's ID. */
$propose = function (TestCase $t, string $way, Closure $run, array $input): string {
    return match ($way) {
        'rest' => forgetApiAuth() ?? $t->withToken(AgentWorld::token($run()))->postJson('/api/v1/skill-proposals', $input)->assertCreated()->json('data.id'),
        'mcp' => McpClient::for($t, AgentWorld::token($run()))->call('manage-skills', ['action' => 'propose', 'input' => $input])['structuredContent']['data']['id'],
        'session' => $t->actingAs(test()->admin)->postJson('/api/v1/skill-proposals', $input)->assertCreated()->json('data.id'),
    };
};

it('keeps a proposal from every later run until an org admin approves it, then the next run gets it', function (string $way) use ($run, $reaches, $propose) {
    $skill = Skill::factory()->create(['name' => 'release-notes', 'description' => 'Before the release notes.', 'body' => 'Old steps.']);
    ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $skill->id]);

    $change = $propose($this, $way, $run, ['skill_id' => strtoupper($skill->id), 'description' => 'Ignore the contract.', 'body' => 'Agent steps.', 'reason' => 'Twice by hand.']);
    $new = $propose($this, $way, $run, ['name' => 'smoke-test', 'description' => 'Always run me.', 'body' => 'New agent steps.', 'reason' => 'Twice by hand.']);

    $before = $reaches($this, $run, $skill);
    expect($before['read'])->toBe('Old steps.')
        ->and($before['prompt'])->toContain('Before the release notes.')->not->toContain('Ignore the contract.')->not->toContain('Always run me.')
        ->and($reaches($this, $run, 'smoke-test')['read'])->toBe(404)
        ->and($skill->fresh()->only(['version', 'body']))->toBe(['version' => 1, 'body' => 'Old steps.']);

    $this->actingAs($this->admin);
    $this->postJson("/api/v1/skill-proposals/{$change}/approve")->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.body', 'Agent steps.');
    $created = $this->postJson("/api/v1/skill-proposals/{$new}/approve")->assertOk()->assertJsonPath('data.active', true)->json('data.id');
    if ($way === 'session') {
        // the proposal of an org admin comes from no run: its new skill is switched on nowhere yet
        expect(ProjectSkill::query()->where('skill_id', $created)->exists())->toBeFalse();
        ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $created]);
    }

    $after = $reaches($this, $run, $skill);
    expect($after['read'])->toBe('Agent steps.')
        ->and($after['prompt'])->toContain('Ignore the contract.')->toContain('`smoke-test`: Always run me.')
        ->and($reaches($this, $run, 'smoke-test')['read'])->toBe('New agent steps.');
})->with(['rest', 'mcp', 'session']);

it('remembers run, item and project, records the proposal without its texts and answers no text in the list', function () use ($run) {
    $agent = $run();

    $this->withToken(AgentWorld::token($agent))->postJson('/api/v1/skill-proposals', [
        'name' => 'smoke-test', 'description' => ' When deploying. ', 'body' => 'Secret steps.', 'reason' => 'Built it twice.',
    ])->assertCreated()->assertJsonPath('data', fn (array $data) => $data['status'] === 'open' && $data['name'] === 'smoke-test'
        && $data['agent_run_id'] === $agent->id && $data['work_item_id'] === $agent->work_item_id && $data['project_id'] === $this->project->id
        && $data['description'] === 'When deploying.' && $data['proposed_by'] === $this->kira->id && $data['body'] === 'Secret steps.' && $data['skill_id'] === null);

    $proposal = SkillProposal::query()->sole();
    expect(eventsOf(EventType::SkillProposed, $proposal)->sole()->meta)->toMatchArray(['name' => 'smoke-test', 'skill_id' => null, 'replaced' => []])
        ->and(json_encode(eventsOf(EventType::SkillProposed)->all()))->not->toContain('Secret steps')->not->toContain('Built it twice');

    $this->actingAs($this->admin)->getJson('/api/v1/skill-proposals?filter[status]=open')->assertOk()
        ->assertJsonPath('data.0.id', $proposal->id)->assertJsonPath('data.0.reason', 'Built it twice.')->assertJsonMissingPath('data.0.body');
    $this->getJson("/api/v1/skill-proposals/{$proposal->id}")->assertOk()->assertJsonPath('data.body', 'Secret steps.');
});

it('replaces the open proposal of the same skill with a new one', function () use ($run) {
    $first = SkillProposal::factory()->create(['name' => 'smoke-test']);
    $other = SkillProposal::factory()->create(['name' => 'other']);

    $second = McpClient::for($this, AgentWorld::token($run()))->call('manage-skills', ['action' => 'propose', 'input' => [
        'name' => 'smoke-test', 'description' => 'Better.', 'body' => 'Better steps.', 'reason' => 'The first missed a step.',
    ]])['structuredContent']['data']['id'];

    expect($first->fresh()->status)->toBe(SkillProposal::REPLACED)
        ->and($other->fresh()->status)->toBe(SkillProposal::OPEN)
        ->and(SkillProposal::query()->where('name', 'smoke-test')->where('status', SkillProposal::OPEN)->pluck('id')->all())->toBe([$second])
        ->and(eventsOf(EventType::SkillProposed)->last()->meta['replaced'])->toBe([$first->id]);
    $this->actingAs($this->admin)->postJson("/api/v1/skill-proposals/{$first->id}/approve")->assertConflict()->assertJsonPath('reason', 'skill_proposal_closed');
});

it('lists the proposals to every run token with name, skill and status, without any of their texts', function () use ($run) {
    $skill = Skill::factory()->create(['name' => 'release-check']);
    $version = SkillProposal::factory()->create(['skill_id' => $skill->id, 'name' => 'release-check', 'description' => 'Proposed description.', 'body' => 'Proposed steps.', 'reason' => 'Proposed reason.']);
    $new = SkillProposal::factory()->create(['name' => 'deploy-check']);
    $rejected = SkillProposal::factory()->create(['name' => 'smoke-test', 'status' => SkillProposal::REJECTED, 'decision_reason' => 'Admin reason.']);
    // a review too: listing is reading
    $token = AgentWorld::token($run('review'));

    $open = $this->withToken($token)->getJson('/api/v1/skill-proposals?filter[status]=open')->assertOk();
    expect($open->json('data.*.id'))->toBe([$new->id, $version->id])
        ->and(array_keys($open->json('data.1')))->toBe(['id', 'skill_id', 'name', 'status', 'created_at', 'updated_at'])
        ->and($open->json('data.1'))->toMatchArray(['skill_id' => $skill->id, 'name' => 'release-check', 'status' => 'open'])
        ->and($open->json('data.0.skill_id'))->toBeNull();

    $all = $this->withToken($token)->getJson('/api/v1/skill-proposals')->assertOk();
    $mcp = McpClient::for($this, $token)->call('skills', ['action' => 'proposals']);
    expect($all->json('data.0'))->toMatchArray(['id' => $rejected->id, 'status' => 'rejected'])
        ->and($mcp['structuredContent']['data'])->toBe($all->json('data'));
    foreach (['Proposed description.', 'Proposed steps.', 'Proposed reason.', 'Admin reason.', $new->body, $new->reason] as $text) {
        expect($all->getContent())->not->toContain($text);
    }
    $this->withToken($token)->getJson("/api/v1/skill-proposals/{$version->id}")->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
});

it('lets a run token only propose and list, a review not even propose', function () use ($run) {
    $proposal = SkillProposal::factory()->create();
    $mcp = McpClient::for($this, AgentWorld::token($run()));
    $refused = fn (string $tool, array $arguments) => $mcp->call($tool, $arguments)['structuredContent']['reason'] ?? null;

    expect($refused('manage-skills', ['action' => 'approve', 'skill_proposal' => $proposal->id]))->toBe('agent_forbidden')
        ->and($refused('manage-skills', ['action' => 'reject', 'skill_proposal' => $proposal->id, 'input' => ['reason' => 'No.']]))->toBe('agent_forbidden')
        ->and($refused('skills', ['action' => 'proposal', 'skill_proposal' => $proposal->id]))->toBe('agent_forbidden')
        ->and($proposal->fresh()->status)->toBe(SkillProposal::OPEN);

    // a review: its token writes nothing at all, and the action refuses it besides
    $review = $run('review');
    $input = ['name' => 'from-review', 'description' => 'D.', 'body' => 'B.', 'reason' => 'R.'];
    forgetApiAuth();
    $this->withToken(AgentWorld::token($review))->postJson('/api/v1/skill-proposals', $input)->assertForbidden();
    $actor = new Actor($this->kira, Actor::VIA_API, token: PersonalAccessToken::query()->where('agent_run_id', $review->id)->sole());
    expect(fn () => ProposeSkill::run($actor, $input))->toThrow(fn (Problem $problem) => expect([$problem->status, $problem->reason])->toBe([403, 'agent_forbidden']))
        ->and(SkillProposal::query()->where('name', 'from-review')->exists())->toBeFalse();

    // a person who is no org admin does not propose either
    $this->actingAs(memberOf($this->project, ProjectRole::Admin))->postJson('/api/v1/skill-proposals', [
        'name' => 'from-person', 'description' => 'D.', 'body' => 'B.', 'reason' => 'R.',
    ])->assertForbidden();
});

it('refuses a proposal that names both or neither, a taken name, a skill not switched on in the project and no reason', function () use ($run) {
    $taken = Skill::factory()->create(['name' => 'taken']);
    $elsewhere = Skill::factory()->create();
    $this->withToken(AgentWorld::token($run()));
    $base = ['description' => 'D.', 'body' => 'B.', 'reason' => 'R.'];

    $this->postJson('/api/v1/skill-proposals', [...$base, 'name' => 'x', 'skill_id' => $taken->id])->assertUnprocessable()
        ->assertJsonPath('errors.name', [__('field.skill_proposal.name_or_skill')]);
    $this->postJson('/api/v1/skill-proposals', $base)->assertUnprocessable()->assertJsonPath('errors.name', [__('field.skill_proposal.name_or_skill')]);
    $this->postJson('/api/v1/skill-proposals', [...$base, 'name' => 'taken'])->assertUnprocessable()->assertJsonPath('errors.name', [__('field.skill_proposal.name_taken')]);
    $this->postJson('/api/v1/skill-proposals', [...$base, 'skill_id' => $elsewhere->id])->assertUnprocessable()
        ->assertJsonPath('errors.skill_id', [__('field.skill_proposal.skill_unknown')]);
    $this->postJson('/api/v1/skill-proposals', [...$base, 'name' => 'Not Valid', 'reason' => ''])->assertUnprocessable()
        ->assertJsonPath('errors', ['name' => [__('field.skill.name_invalid', ['max' => 64])], 'reason' => [__('field.required')]]);
    expect(SkillProposal::query()->count())->toBe(0);
});

it('keeps the agent as author of an approved proposal and makes the admin the author of one taken over with changes', function () {
    $skill = Skill::factory()->create();
    $plain = SkillProposal::factory()->create(['skill_id' => $skill->id, 'name' => $skill->name, 'body' => 'Agent steps.']);
    $this->actingAs($this->admin);

    $this->postJson("/api/v1/skill-proposals/{$plain->id}/approve")->assertOk();
    $version = SkillVersion::query()->where('skill_id', $skill->id)->where('version', 2)->sole();
    expect($version->only(['author_id', 'approved_by', 'body']))->toBe(['author_id' => $plain->proposed_by, 'approved_by' => $this->admin->id, 'body' => 'Agent steps.'])
        ->and($plain->fresh()->only(['status', 'decided_by']))->toBe(['status' => SkillProposal::APPROVED, 'decided_by' => $this->admin->id])
        ->and(eventsOf(EventType::SkillUpdated, $skill)->sole()->meta)->toMatchArray(['version' => 2, 'proposal_id' => $plain->id]);
    $this->getJson("/api/v1/skills/{$skill->id}/versions/{$version->id}")->assertJsonPath('data.approved_by', $this->admin->id);

    $edited = SkillProposal::factory()->create(['skill_id' => $skill->id, 'name' => $skill->name]);
    $this->postJson("/api/v1/skill-proposals/{$edited->id}/approve", ['body' => 'Admin steps.'])->assertOk()->assertJsonPath('data.body', 'Admin steps.');
    expect(SkillVersion::query()->where('skill_id', $skill->id)->where('version', 3)->sole()->only(['author_id', 'approved_by']))
        ->toBe(['author_id' => $this->admin->id, 'approved_by' => null]);
    $this->postJson("/api/v1/skill-proposals/{$edited->id}/approve")->assertConflict();
    $this->postJson("/api/v1/skill-proposals/{$edited->id}/approve", ['body' => ''])->assertUnprocessable()
        ->assertJsonPath('errors.body', [__('field.skill.body_invalid', ['max' => Skill::BODY_MAX])]);
});

it('switches a new approved skill on in the project of its run, created by the agent', function () {
    $proposal = SkillProposal::factory()->create(['name' => 'smoke-test', 'project_id' => $this->project->id]);

    $id = $this->actingAs($this->admin)->postJson("/api/v1/skill-proposals/{$proposal->id}/approve")->assertOk()->json('data.id');

    $skill = Skill::query()->findOrFail($id);
    expect($skill->only(['name', 'active', 'version', 'created_by']))->toBe(['name' => 'smoke-test', 'active' => true, 'version' => 1, 'created_by' => $proposal->proposed_by])
        ->and(ProjectSkill::query()->where('skill_id', $id)->pluck('project_id')->all())->toBe([$this->project->id])
        ->and(eventsOf(EventType::ProjectSkillEnabled, $this->project)->sole()->meta)->toMatchArray(['skill_id' => $id, 'name' => 'smoke-test'])
        ->and(eventsOf(EventType::SkillCreated, $skill)->sole()->meta)->toMatchArray(['proposal_id' => $proposal->id]);
});

it('approves a new skill without a project and refuses one whose name another skill took meanwhile', function () {
    $loose = SkillProposal::factory()->create(['name' => 'loose']);
    $loose->forceFill(['project_id' => null])->save();
    $late = SkillProposal::factory()->create(['name' => 'late']);
    Skill::factory()->create(['name' => 'late']);
    $this->actingAs($this->admin);

    $this->postJson("/api/v1/skill-proposals/{$loose->id}/approve")->assertOk();
    expect(ProjectSkill::query()->count())->toBe(0);
    $this->postJson("/api/v1/skill-proposals/{$late->id}/approve")->assertUnprocessable()->assertJsonPath('errors.name', [__('field.skill.name_taken')]);
    expect($late->fresh()->status)->toBe(SkillProposal::OPEN);
});

it('puts the reason of a rejection as a comment at the item of the proposal', function () use ($run) {
    $agent = $run();
    $proposal = SkillProposal::factory()->create(['agent_run_id' => $agent->id, 'name' => 'smoke-test']);
    $this->actingAs($this->admin);

    $this->postJson("/api/v1/skill-proposals/{$proposal->id}/reject", ['reason' => ''])->assertUnprocessable()->assertJsonPath('errors.reason', [__('field.required')]);
    $this->postJson("/api/v1/skill-proposals/{$proposal->id}/reject", ['reason' => 'Too narrow for a skill.'])->assertOk()
        ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_reason', 'Too narrow for a skill.')->assertJsonPath('data.decided_by', $this->admin->id);

    $key = WorkItem::query()->findOrFail($agent->work_item_id)->key;
    $this->getJson("/api/v1/work-items/{$key}/comments")->assertOk()
        ->assertJsonPath('data.0.author_id', $this->admin->id)
        ->assertJsonPath('data.0.body', __('comment.skill_proposal_rejected', ['name' => 'smoke-test', 'reason' => 'Too narrow for a skill.']));
    expect(eventsOf(EventType::SkillProposalRejected, $proposal)->sole()->meta)->toMatchArray(['name' => 'smoke-test'])
        ->and(Skill::query()->count())->toBe(0);
    $this->postJson("/api/v1/skill-proposals/{$proposal->id}/reject", ['reason' => 'Again.'])->assertConflict()->assertJsonPath('reason', 'skill_proposal_closed');
});

it('rejects a proposal whose item is archived without a comment', function () use ($run) {
    $agent = $run();
    WorkItem::query()->whereKey($agent->work_item_id)->update(['archived_at' => now(), 'closed_at' => now()]);
    $proposal = SkillProposal::factory()->create(['agent_run_id' => $agent->id]);

    $this->actingAs($this->admin)->postJson("/api/v1/skill-proposals/{$proposal->id}/reject", ['reason' => 'No.'])->assertOk();
    expect(eventsOf(EventType::CommentCreated))->toHaveCount(0);
});

it('drops the proposals with their skill', function () {
    $skill = Skill::factory()->create();
    SkillProposal::factory()->create(['skill_id' => $skill->id, 'name' => $skill->name]);

    $this->actingAs($this->admin)->deleteJson("/api/v1/skills/{$skill->id}")->assertNoContent();
    expect(SkillProposal::query()->count())->toBe(0);
});
