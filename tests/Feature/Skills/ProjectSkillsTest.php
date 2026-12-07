<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Projects\PurgeProject;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Skill;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\RunPrompts;
use Illuminate\Support\Str;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;
use Tests\TestCase;

/*
 * The skills of a project (WEBU-167, spec Skills 6 and 7): none by default; org admins and the admins of the project
 * switch them on, never a member or a run token; every run of the project, work and review, names each active one with
 * the call that reads it; the agent reads the valid text only in the project of its run, only while the skill is active
 * and switched on there.
 */

beforeEach(function () {
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $this->kira = AgentWorld::agent([$this->project]);
});

/** A run of Kira of this kind at a fresh item of the project. */
$run = fn (string $type = 'task', ?Project $project = null) => AgentRun::factory()->step($type)->create([
    'bot_id' => test()->kira->id, 'project_id' => ($project ?? test()->project)->id,
    'work_item_id' => WorkItem::factory()->for($project ?? test()->project)->create()->id,
    ...($type === 'review' ? ['pr_number' => 3, 'head_sha' => str_repeat('a', 40)] : []),
]);

/** What `read` answers the token of the run for the skill: the MCP result. */
$read = fn (TestCase $t, AgentRun $run, Skill $skill, string $project = 'WEBU') => McpClient::for($t, AgentWorld::token($run))
    ->call('skills', ['action' => 'read', 'project' => $project, 'skill' => $skill->id]);

it('switches skills on and off as a whole, one event per skill, without the text', function () {
    $notes = Skill::factory()->create(['name' => 'release-notes']);
    $check = Skill::factory()->create(['name' => 'browser-check']);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/projects/WEBU/skills')->assertOk()
        ->assertJsonPath('data.*.name', ['browser-check', 'release-notes'])
        ->assertJsonPath('data.*.enabled', [false, false])
        ->assertJsonMissingPath('data.0.body');

    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [strtoupper($notes->id), $check->id]])->assertOk()
        ->assertJsonPath('data.*.enabled', [true, true])
        ->assertJsonPath('data.1', ['id' => $notes->id, 'name' => 'release-notes', 'description' => $notes->description, 'version' => 1, 'active' => true, 'enabled' => true]);
    // the same set again changes nothing
    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [$check->id, $notes->id]])->assertOk();
    expect(eventsOf(EventType::ProjectSkillEnabled, $this->project))->toHaveCount(2)
        ->and(eventsOf(EventType::ProjectSkillEnabled, $this->project)->first()->meta)->toMatchArray(['skill_id' => $notes->id, 'name' => 'release-notes']);

    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [$notes->id]])->assertOk()
        ->assertJsonPath('data.*.enabled', [false, true]);
    $off = eventsOf(EventType::ProjectSkillDisabled, $this->project);
    expect($off)->toHaveCount(1)
        ->and($off->sole()->meta)->toMatchArray(['skill_id' => $check->id, 'name' => 'browser-check'])
        ->and(json_encode([eventsOf(EventType::ProjectSkillEnabled)->all(), $off->all()]))->not->toContain('docs/en/upgrading.md');
});

it('refuses an unknown skill and a list that is none', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [(string) Str::ulid()]])->assertUnprocessable()
        ->assertJsonPath('errors', ['skill_ids.0' => [__('field.skill_ids.unknown')]]);
    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => 'all'])->assertUnprocessable()
        ->assertJsonPath('errors', ['skill_ids' => [__('field.skill_ids.invalid')]]);
    expect(ProjectSkill::query()->count())->toBe(0);
});

it('lists an inactive skill only while the project has it on', function () {
    $paused = Skill::factory()->create(['active' => false]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/projects/WEBU/skills')->assertOk()->assertJsonCount(0, 'data');
    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [$paused->id]])->assertOk()
        ->assertJsonPath('data.0.active', false)->assertJsonPath('data.0.enabled', true);
});

it('lets an admin of the project who is no org admin switch skills on, never a member', function () {
    $skill = Skill::factory()->create();
    $this->actingAs(User::factory()->create())->postJson('/api/v1/projects', ['name' => 'Eigenes', 'identifier' => 'OWN'])->assertCreated();
    $this->putJson('/api/v1/projects/OWN/skills', ['skill_ids' => [$skill->id]])->assertOk()->assertJsonPath('data.0.enabled', true);

    $this->actingAs(memberOf($this->project, ProjectRole::Member));
    $this->getJson('/api/v1/projects/WEBU/skills')->assertForbidden();
    $this->putJson('/api/v1/projects/WEBU/skills', ['skill_ids' => [$skill->id]])->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.project_agents_admins_only'));
    expect(ProjectSkill::query()->where('project_id', $this->project->id)->count())->toBe(0);
});

it('lets no run token switch skills on, also not through MCP', function () use ($run) {
    $skill = Skill::factory()->create();

    $answer = McpClient::for($this, AgentWorld::token($run()))->call('manage-skills', ['action' => 'set-project', 'project' => 'WEBU', 'input' => ['skill_ids' => [$skill->id]]]);
    expect($answer['isError'])->toBeTrue()
        ->and($answer['structuredContent']['reason'])->toBe('agent_forbidden')
        ->and(ProjectSkill::query()->count())->toBe(0);
});

it('names each active skill of the project with the call that reads it, in work and review alike', function (string $type) use ($run, $read) {
    $notes = Skill::factory()->create(['name' => 'release-notes', 'description' => "Before a pull request\ntouches the release notes.", 'body' => 'Name the version in both languages.']);
    Skill::factory()->create(['name' => 'not-here']);
    $paused = Skill::factory()->create(['name' => 'paused', 'active' => false]);
    ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $notes->id]);
    ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $paused->id]);
    $agent = $run($type);

    $prompt = RunPrompts::for($agent)['system_prompt'];
    expect($prompt)->toContain("# Working rules of the organization\n\n")
        ->toContain("# Skills\n\nSkills are procedures of the organization for agents. If the description of a skill fits what you are about to do, read the skill first and follow it. The contract and the working rules come first.\n\n"
            ."- `release-notes`: Before a pull request touches the release notes.\n  Read: `werkbuch-run` → `skills` `{\"action\": \"read\", \"project\": \"WEBU\", \"skill\": \"{$notes->id}\"}`")
        ->and(strpos($prompt, '# Skills'))->toBeGreaterThan(strpos($prompt, '# Working rules of the organization'))
        // the text stays out, only the active ones switched on here
        ->and($prompt)->not->toContain('Name the version')->not->toContain('not-here')->not->toContain('`paused`');

    // the call of the prompt reads the valid text with the token of the run
    preg_match('/`skills` `(\{[^`]+\})`/', $prompt, $call);
    $answer = McpClient::for($this, AgentWorld::token($agent))->call('skills', json_decode($call[1], true, flags: JSON_THROW_ON_ERROR));
    expect($answer['isError'])->toBeFalse(json_encode($answer))
        ->and($answer['structuredContent']['data']['body'])->toBe('Name the version in both languages.');

    // a skill switched off in the organization, not switched on here or of another project is not there
    expect($read($this, $agent, $paused)['structuredContent']['status'])->toBe(404)
        ->and($read($this, $agent, Skill::query()->where('name', 'not-here')->sole())['structuredContent']['status'])->toBe(404);
})->with(['task', 'review']);

it('leaves the layer out without skills', function () use ($run) {
    Skill::factory()->create();

    expect(RunPrompts::for($run())['system_prompt'])->not->toContain('# Skills');
});

it('reads a skill only in the project of the run, the next run the new text', function () use ($run, $read) {
    $other = Project::factory()->create(['identifier' => 'OPS']);
    app(RoleAssignments::class)->setProjectRole($this->kira, $other, ProjectRole::Member);
    $skill = Skill::factory()->create(['body' => 'Old text.']);
    ProjectSkill::query()->create(['project_id' => $other->id, 'skill_id' => $skill->id]);

    // switched on in OPS, the run is in WEBU: not in its prompt, not to read, not even naming OPS
    $here = $run();
    expect(RunPrompts::for($here)['system_prompt'])->not->toContain($skill->name)
        ->and($read($this, $here, $skill)['structuredContent']['status'])->toBe(404)
        ->and($read($this, $here, $skill, 'OPS')['structuredContent']['status'])->toBe(404);

    $there = $run('task', $other);
    expect($read($this, $there, $skill, 'OPS')['structuredContent']['data']['body'])->toBe('Old text.');

    $this->actingAs(User::factory()->admin()->create())->patchJson("/api/v1/skills/{$skill->id}", ['body' => 'New text.'])->assertOk();
    expect($read($this, $run('task', $other), $skill, 'OPS')['structuredContent']['data'])->toMatchArray(['body' => 'New text.', 'version' => 2]);
});

it('lets whoever sees the project read a skill switched on there, over REST', function () {
    $skill = Skill::factory()->create(['body' => 'The steps.']);
    ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $skill->id]);

    $this->actingAs(memberOf($this->project, ProjectRole::Viewer))->getJson("/api/v1/projects/WEBU/skills/{$skill->id}")->assertOk()
        ->assertJsonPath('data.body', 'The steps.');
    $this->project->update(['visibility' => 'private']);
    $this->actingAs(User::factory()->create())->getJson("/api/v1/projects/WEBU/skills/{$skill->id}")->assertNotFound();
});

it('removes the rows with the skill or the project', function () {
    $skill = Skill::factory()->create();
    ProjectSkill::query()->create(['project_id' => $this->project->id, 'skill_id' => $skill->id]);
    $other = Project::factory()->create();
    ProjectSkill::query()->create(['project_id' => $other->id, 'skill_id' => $skill->id]);

    $other->update(['deleting_at' => now()]);
    PurgeProject::run(Actor::system(User::defaultBot(), 'test'), $other);
    expect(ProjectSkill::query()->count())->toBe(1);
    $skill->delete();
    expect(ProjectSkill::query()->count())->toBe(0);
});
