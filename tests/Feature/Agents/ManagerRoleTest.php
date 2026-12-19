<?php

use App\Events\EventType;
use App\Models\AgentConfig;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Tests\Support\Mcp\McpClient;

/*
 * WEBU-253 (spec Klaus 8.1, 8.2, 8.3): an org admin makes one bot the manager, which then always wakes agents; the
 * interval of its round and the project for bugs of werkbuch are settings of the organization.
 */

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['name' => 'Mara']);
    $this->klaus = User::factory()->bot($this->admin)->create(['name' => 'Klaus']);
    $this->bob = User::factory()->bot($this->admin)->create(['name' => 'Bob']);
});

$body = fn (array $changes = []) => ['enabled' => true, 'runner_ids' => [], 'cli' => 'claude', 'model' => 'sonnet', 'models' => [], ...$changes];

it('makes one bot the manager with Sonnet as its standard model and switches waking agents on', function () use ($body) {
    $this->actingAs($this->admin);
    expect(AgentConfig::manager())->toBeNull();

    $this->getJson("/api/v1/bots/{$this->klaus->id}/agent")->assertJsonPath('data.role', 'developer')->assertJsonPath('data.model', 'sonnet');
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'manager']))->assertOk()->assertJsonPath('data.role', 'manager');

    expect(AgentConfig::manager()?->bot->is($this->klaus))->toBeTrue()
        ->and($this->klaus->fresh()->wakes_agents)->toBeTrue()
        ->and(eventsOf(EventType::UserUpdated, $this->klaus)->sole()->changes)->toBe(['wakes_agents' => ['old' => false, 'new' => true]])
        ->and(eventsOf(EventType::AgentConfigUpdated)->sole()->changes['role'])->toBe(['old' => 'developer', 'new' => 'manager']);

    // left out, the role stays; the answer sent back changes nothing
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['model' => 'haiku']))->assertOk()->assertJsonPath('data.role', 'manager')->assertJsonPath('data.model', 'haiku');
    $answer = $this->getJson("/api/v1/bots/{$this->klaus->id}/agent")->json('data');
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $answer)->assertOk();
    expect(eventsOf(EventType::AgentConfigUpdated)->count())->toBe(2)
        ->and(eventsOf(EventType::UserUpdated, $this->klaus)->count())->toBe(1);
});

it('refuses a second manager, an unknown role and a bot that cannot be an agent', function () use ($body) {
    $this->actingAs($this->admin);
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'manager']))->assertOk();

    $this->putJson("/api/v1/bots/{$this->bob->id}/agent", $body(['role' => 'manager']))->assertUnprocessable()
        ->assertJsonPath('errors.role.0', __('field.role.manager_taken', ['name' => 'Klaus']));
    $this->putJson("/api/v1/bots/{$this->bob->id}/agent", $body(['role' => 'boss']))->assertUnprocessable()
        ->assertJsonPath('errors.role.0', __('field.role.invalid', ['allowed' => 'developer, manager']));
    $this->putJson('/api/v1/bots/'.User::defaultBot()->id.'/agent', $body(['enabled' => false, 'role' => 'manager']))->assertUnprocessable()
        ->assertJsonPath('errors.role.0', __('field.enabled.default_bot'));

    expect(AgentConfig::query()->where('role', 'manager')->pluck('bot_id')->all())->toBe([$this->klaus->id])
        ->and($this->bob->fresh()->wakes_agents)->toBeFalse();

    // once Klaus is a developer again, Bob may take the role
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'developer']))->assertOk();
    $this->putJson("/api/v1/bots/{$this->bob->id}/agent", $body(['role' => 'manager']))->assertOk();
    expect(AgentConfig::manager()?->bot_id)->toBe($this->bob->id);
});

it('keeps waking agents on while the bot is the manager and leaves it as it is afterwards', function () use ($body) {
    $this->actingAs($this->admin);
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'manager']))->assertOk();

    $this->patchJson("/api/v1/users/{$this->klaus->id}", ['wakes_agents' => false])->assertUnprocessable()
        ->assertJsonPath('errors.wakes_agents.0', __('field.wakes_agents.manager'));
    $this->patchJson("/api/v1/users/{$this->klaus->id}", ['wakes_agents' => true, 'name' => 'Klaus M.'])->assertOk();
    expect($this->klaus->fresh()->wakes_agents)->toBeTrue();

    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'developer']))->assertOk();
    expect($this->klaus->fresh()->wakes_agents)->toBeTrue();
    $this->patchJson("/api/v1/users/{$this->klaus->id}", ['wakes_agents' => false])->assertOk();

    // another bot with the switch stays as it is
    $this->patchJson("/api/v1/users/{$this->bob->id}", ['wakes_agents' => true])->assertOk();
    $this->patchJson("/api/v1/users/{$this->bob->id}", ['wakes_agents' => false])->assertOk();
});

it('makes a deactivated manager a developer again, so another bot can take the role', function () use ($body) {
    $this->actingAs($this->admin);
    $this->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'manager']))->assertOk();

    $this->postJson("/api/v1/users/{$this->klaus->id}/deactivate")->assertOk();

    expect(AgentConfig::manager())->toBeNull()
        ->and(eventsOf(EventType::AgentConfigUpdated)->last()->changes)->toBe(['role' => ['old' => 'manager', 'new' => 'developer']]);
    $this->putJson("/api/v1/bots/{$this->bob->id}/agent", $body(['role' => 'manager']))->assertOk();
    expect(AgentConfig::manager()?->bot_id)->toBe($this->bob->id);

    // a developer bot deactivated keeps its configuration as it is
    $this->postJson("/api/v1/users/{$this->klaus->id}/reactivate")->assertOk();
    $this->postJson("/api/v1/users/{$this->klaus->id}/deactivate")->assertOk();
    expect(eventsOf(EventType::AgentConfigUpdated)->count())->toBe(3);
});

it('lets only org admins name the manager', function () use ($body) {
    $this->actingAs(User::factory()->create())->putJson("/api/v1/bots/{$this->klaus->id}/agent", $body(['role' => 'manager']))->assertForbidden();
    expect(AgentConfig::manager())->toBeNull();
});

it('has a round every 15 minutes and no project for bugs by default, and org admins change both', function () {
    $project = Project::factory()->create(['identifier' => 'WEBU']);
    $this->actingAs($this->admin);

    $this->getJson('/api/v1/organization')->assertJsonPath('data.manager_interval', 15)->assertJsonPath('data.werkbuch_project_id', null);
    $this->patchJson('/api/v1/organization', ['manager_interval' => 30, 'werkbuch_project_id' => strtoupper($project->id)])->assertOk()
        ->assertJsonPath('data.manager_interval', 30)->assertJsonPath('data.werkbuch_project_id', $project->id);

    expect(Organization::query()->sole()->only(['manager_interval', 'werkbuch_project_id']))->toBe(['manager_interval' => 30, 'werkbuch_project_id' => $project->id])
        ->and(eventsOf(EventType::OrganizationUpdated)->sole()->changes)->toBe([
            'manager_interval' => ['old' => 15, 'new' => 30],
            'werkbuch_project_id' => ['old' => null, 'new' => $project->id],
        ]);

    $this->patchJson('/api/v1/organization', ['werkbuch_project_id' => null])->assertOk()->assertJsonPath('data.werkbuch_project_id', null);
    $this->actingAs(User::factory()->create())->patchJson('/api/v1/organization', ['manager_interval' => 60])->assertForbidden();
    expect(Organization::query()->sole()->manager_interval)->toBe(30);
});

it('refuses an interval out of range and a project that does not exist or is archived', function () {
    $archived = Project::factory()->create(['archived_at' => now()]);
    $this->actingAs($this->admin);

    foreach ([4, 1441, 'often'] as $wrong) {
        $this->patchJson('/api/v1/organization', ['manager_interval' => $wrong])->assertUnprocessable()
            ->assertJsonPath('errors.manager_interval.0', __('field.manager_interval.invalid', ['min' => 5, 'max' => 1440]));
    }
    foreach ([$archived->id, (string) Str::ulid(), 'WEBU'] as $wrong) {
        $this->patchJson('/api/v1/organization', ['werkbuch_project_id' => $wrong])->assertUnprocessable()
            ->assertJsonPath('errors.werkbuch_project_id.0', __('field.werkbuch_project_id.invalid'));
    }
    expect(eventsOf(EventType::OrganizationUpdated)->count())->toBe(0);
});

it('forgets the project for bugs when it is deleted', function () {
    $project = Project::factory()->create();
    Organization::query()->sole()->forceFill(['werkbuch_project_id' => $project->id])->save();

    $project->delete();

    expect(Organization::query()->sole()->werkbuch_project_id)->toBeNull();
});

it('names the manager and the settings over MCP as over REST', function () use ($body) {
    $client = McpClient::for($this, apiToken($this->admin, ['mcp', 'read', 'write']));
    $call = fn (string $tool, array $arguments): array => $client->call($tool, $arguments)['structuredContent'];

    expect($call('manage-agents', ['action' => 'save-config', 'bot' => $this->klaus->id, 'input' => $body(['role' => 'manager'])])['data']['role'])->toBe('manager')
        ->and($call('manage-organization', ['action' => 'update', 'input' => ['manager_interval' => 20]])['data']['manager_interval'])->toBe(20)
        ->and($call('organization', ['action' => 'get'])['data']['manager_interval'])->toBe(20);
});
