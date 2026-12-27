<?php

use App\Access\OrgRole;
use App\Access\RoleAssignments;
use App\Events\EventType;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Skill;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The skills of the organization over REST and MCP (WEBU-166, spec Skills 4 and 8): org admins in the session and with a
 * personal token; every saved description or text is a version, restoring makes an old one the next; events name the
 * skill and its version, never its text; run tokens list them without text and write nothing (WEBU-310).
 */

$skill = fn (array $overrides = []) => [
    'name' => 'release-check', 'description' => 'Before a pull request touches the release notes.', 'body' => 'Text one: name the version.', ...$overrides,
];

it('keeps every saved text as a version and restores the first as the fourth', function () use ($skill) {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin);

    $created = $this->postJson('/api/v1/skills', $skill())->assertCreated()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.active', true)->assertJsonPath('data.body', 'Text one: name the version.');
    $id = $created->json('data.id');
    $this->patchJson("/api/v1/skills/{$id}", ['body' => 'Text two: both languages.'])->assertOk()->assertJsonPath('data.version', 2);
    $this->patchJson("/api/v1/skills/{$id}", ['description' => 'Before a release.', 'name' => 'release-check'])->assertOk()->assertJsonPath('data.version', 3);
    // switching it off is no version, the same text again no change at all
    $this->patchJson("/api/v1/skills/{$id}", ['active' => false, 'body' => 'Text two: both languages.'])->assertOk()
        ->assertJsonPath('data.version', 3)->assertJsonPath('data.active', false);
    $this->patchJson("/api/v1/skills/{$id}", ['active' => false])->assertOk();

    $versions = $this->getJson("/api/v1/skills/{$id}/versions")->assertOk();
    expect($versions->json('data.*.version'))->toBe([3, 2, 1])
        ->and($versions->json('data.0'))->not->toHaveKey('body')
        ->and($versions->json('data.*.author_id'))->toBe([$admin->id, $admin->id, $admin->id])
        ->and($this->getJson('/api/v1/skills')->assertOk()->json('data.0'))->not->toHaveKey('body');

    $first = $versions->json('data.2.id');
    $this->getJson("/api/v1/skills/{$id}/versions/{$first}")->assertOk()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.body', 'Text one: name the version.')
        ->assertJsonPath('data.description', 'Before a pull request touches the release notes.');
    $this->postJson("/api/v1/skills/{$id}/versions/{$first}/restore")->assertOk()
        ->assertJsonPath('data.version', 4)->assertJsonPath('data.body', 'Text one: name the version.')->assertJsonPath('data.active', false);
    $this->getJson("/api/v1/skills/{$id}")->assertOk()->assertJsonPath('data.description', 'Before a pull request touches the release notes.');

    $stored = Skill::query()->findOrFail($id);
    expect($stored->versions()->orderBy('version')->pluck('body')->all())->toBe([
        'Text one: name the version.', 'Text two: both languages.', 'Text two: both languages.', 'Text one: name the version.',
    ])
        ->and(eventsOf(EventType::SkillCreated, $stored)->sole()->meta)->toMatchArray(['name' => 'release-check', 'version' => 1])
        ->and(eventsOf(EventType::SkillUpdated, $stored)->map(fn ($event) => [$event->changes, Arr::except($event->meta, ['via', 'reason'])])->all())->toBe([
            [['version' => ['old' => 1, 'new' => 2]], ['name' => 'release-check', 'version' => 2]],
            [['version' => ['old' => 2, 'new' => 3]], ['name' => 'release-check', 'version' => 3]],
            [['active' => ['old' => true, 'new' => false]], ['name' => 'release-check', 'version' => 3]],
            [['version' => ['old' => 3, 'new' => 4]], ['name' => 'release-check', 'version' => 4, 'restored_version' => 1]],
        ]);

    // no event carries description or text
    $events = (string) json_encode(DB::table('events')->where('subject_type', 'skill')->get());
    expect($events)->not->toContain('Text one')->not->toContain('Text two')->not->toContain('Before a');

    $this->deleteJson("/api/v1/skills/{$id}")->assertNoContent();
    expect(DB::table('skill_versions')->count())->toBe(0)
        ->and(eventsOf(EventType::SkillDeleted, $stored)->sole()->meta)->toMatchArray(['name' => 'release-check', 'version' => 4]);
    $this->getJson("/api/v1/skills/{$id}")->assertNotFound();
});

it('refuses a taken name, other characters, a new name and too long texts at their fields', function () use ($skill) {
    $this->actingAs(User::factory()->admin()->create());
    $id = $this->postJson('/api/v1/skills', $skill())->assertCreated()->json('data.id');

    $this->postJson('/api/v1/skills', $skill())->assertUnprocessable()
        ->assertJsonPath('errors.name.0', __('field.skill.name_taken'));
    $this->postJson('/api/v1/skills', $skill(['name' => 'Release Check']))->assertUnprocessable()
        ->assertJsonPath('errors.name.0', __('field.skill.name_invalid', ['max' => 64]));
    $this->postJson('/api/v1/skills', $skill(['name' => str_repeat('a', 65)]))->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/skills', $skill(['name' => 'long', 'body' => str_repeat('ä', 20001), 'description' => str_repeat('x', 1001)]))->assertUnprocessable()
        ->assertJsonPath('errors.body.0', __('field.skill.body_invalid', ['max' => 20000]))
        ->assertJsonPath('errors.description.0', __('field.skill.description_invalid', ['max' => 1000]));
    $this->postJson('/api/v1/skills', ['name' => 'empty', 'active' => 'yes'])->assertUnprocessable()
        ->assertJsonPath('errors.description.0', __('field.required'))->assertJsonPath('errors.body.0', __('field.required'))
        ->assertJsonPath('errors.active.0', __('field.boolean'));
    $this->patchJson("/api/v1/skills/{$id}", ['name' => 'release-notes', 'body' => ''])->assertUnprocessable()
        ->assertJsonPath('errors.name.0', __('field.skill.name_fixed'))->assertJsonValidationErrors('body');

    // 20 000 characters of four bytes each fit
    $this->postJson('/api/v1/skills', $skill(['name' => 'emoji', 'body' => str_repeat('🧪', 20000)]))->assertCreated();
    expect(Skill::query()->count())->toBe(2)->and(Skill::query()->findOrFail($id)->version)->toBe(1);
});

it('refuses a version of another skill and lets only org admins in', function () {
    $skill = Skill::factory()->create();
    $other = Skill::factory()->create();

    $this->actingAs(User::factory()->create());
    $this->getJson('/api/v1/skills')->assertForbidden()->assertJsonPath('detail', __('problem.detail.skills_admins_only'));
    $this->postJson('/api/v1/skills', ['name' => 'x', 'description' => 'x', 'body' => 'x'])->assertForbidden();

    $this->actingAs(User::factory()->admin()->create());
    $foreign = $other->versions()->sole()->id;
    $this->getJson("/api/v1/skills/{$skill->id}/versions/{$foreign}")->assertNotFound();
    $this->postJson("/api/v1/skills/{$skill->id}/versions/{$foreign}/restore")->assertNotFound();
    expect($skill->fresh()?->version)->toBe(1);
});

it('writes with a personal token over REST and MCP', function () use ($skill) {
    $admin = User::factory()->admin()->create();
    $token = apiToken($admin, ['read', 'write', 'mcp']);

    $rest = $this->withToken($token)->postJson('/api/v1/skills', $skill())->assertCreated();
    $mcp = McpClient::for($this, $token);
    $created = $mcp->call('manage-skills', ['action' => 'create', 'input' => $skill(['name' => 'review-notes'])]);
    expect($created['isError'] ?? false)->toBeFalse((string) json_encode($created));
    $id = $created['structuredContent']['data']['id'];

    $changed = $mcp->call('manage-skills', ['action' => 'update', 'skill' => $id, 'input' => ['body' => 'Text two.']]);
    $versions = $mcp->call('skills', ['action' => 'versions', 'skill' => $id]);
    $first = $versions['structuredContent']['data'][1]['id'];
    $version = $mcp->call('skills', ['action' => 'version', 'skill' => $id, 'skill_version' => $first]);
    $restored = $mcp->call('manage-skills', ['action' => 'restore', 'skill' => $id, 'skill_version' => $first]);
    $read = $mcp->call('skills', ['action' => 'get', 'skill' => $id]);
    $list = $mcp->call('skills', ['action' => 'list']);

    expect($changed['structuredContent']['data']['version'])->toBe(2)
        ->and($version['structuredContent']['data']['body'])->toBe('Text one: name the version.')
        ->and($restored['structuredContent']['data'])->toMatchArray(['version' => 3, 'body' => 'Text one: name the version.'])
        ->and($read['structuredContent']['data']['version'])->toBe(3)
        ->and(array_column($list['structuredContent']['data'], 'name'))->toBe(['release-check', 'review-notes']);

    $deleted = $mcp->call('manage-skills', ['action' => 'delete', 'skill' => $rest->json('data.id')]);
    expect($deleted['structuredContent'])->toBe(['done' => true])
        ->and(Skill::query()->pluck('name')->all())->toBe(['review-notes']);
});

it('lists every skill of the organization to a run token without text, the text only of one switched on in its project', function () {
    $project = Project::factory()->create();
    $here = Skill::factory()->create(['name' => 'release-check']);
    ProjectSkill::query()->create(['project_id' => $project->id, 'skill_id' => $here->id]);
    // switched off and only in another project: the run sees that it exists, never its text
    $elsewhere = Skill::factory()->create(['name' => 'composer-update', 'description' => 'When composer audit reports a gap.', 'active' => false]);
    ProjectSkill::query()->create(['project_id' => Project::factory()->create()->id, 'skill_id' => $elsewhere->id]);
    $token = AgentWorld::token(AgentWorld::run(AgentWorld::agent([$project]), WorkItem::factory()->create(['project_id' => $project->id])));

    $list = $this->withToken($token)->getJson('/api/v1/skills')->assertOk();
    expect($list->json('data.*.name'))->toBe(['composer-update', 'release-check'])
        ->and($list->json('data.0'))->toMatchArray(['id' => $elsewhere->id, 'description' => 'When composer audit reports a gap.', 'active' => false])
        ->and($list->getContent())->not->toContain($elsewhere->body);
    $this->withToken($token)->getJson("/api/v1/skills/{$elsewhere->id}")->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->getJson("/api/v1/skills/{$elsewhere->id}/versions")->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->getJson("/api/v1/projects/{$project->identifier}/skills/{$elsewhere->id}")->assertNotFound();
    $this->withToken($token)->getJson("/api/v1/projects/{$project->identifier}/skills/{$here->id}")->assertOk()->assertJsonPath('data.body', $here->body);

    $mcp = McpClient::for($this, $token)->call('skills', ['action' => 'list']);
    expect(array_column($mcp['structuredContent']['data'], 'name'))->toBe(['composer-update', 'release-check'])
        ->and(json_encode($mcp))->not->toContain($elsewhere->body);
});

it('refuses every call of a run token, even of an org admin bot, over REST and MCP', function () use ($skill) {
    $stored = Skill::factory()->create();
    $version = $stored->versions()->sole()->id;
    $project = Project::factory()->create();
    $agent = AgentWorld::agent([$project]);
    app(RoleAssignments::class)->setOrgRole($agent, OrgRole::Admin);
    $token = AgentWorld::token(AgentWorld::run($agent, WorkItem::factory()->create(['project_id' => $project->id])));

    foreach ([
        ['postJson', '/api/v1/skills', $skill()],
        ['patchJson', "/api/v1/skills/{$stored->id}", ['body' => 'Agent text.']],
        ['deleteJson', "/api/v1/skills/{$stored->id}", []],
        ['postJson', "/api/v1/skills/{$stored->id}/versions/{$version}/restore", []],
    ] as [$method, $path, $body]) {
        $this->withToken($token)->{$method}($path, $body)->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    }

    $mcp = McpClient::for($this, $token);
    foreach ([
        ['action' => 'create', 'input' => $skill()],
        ['action' => 'update', 'skill' => $stored->id, 'input' => ['body' => 'Agent text.']],
        ['action' => 'delete', 'skill' => $stored->id],
        ['action' => 'restore', 'skill' => $stored->id, 'skill_version' => $version],
    ] as $arguments) {
        $answer = $mcp->call('manage-skills', $arguments);
        expect($answer['isError'])->toBeTrue($arguments['action'])
            ->and($answer['structuredContent']['reason'])->toBe('agent_forbidden', $arguments['action']);
    }

    expect(Skill::query()->sole()->only(['body', 'version']))->toBe(['body' => $stored->body, 'version' => 1])
        ->and(DB::table('events')->where('subject_type', 'skill')->count())->toBe(0);
});
