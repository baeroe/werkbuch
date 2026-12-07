<?php

use App\Access\OrgRole;
use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Projects\PurgeProject;
use App\Events\EventType;
use App\Models\McpServer;
use App\Models\Project;
use App\Models\ProjectMcpServer;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;

/*
 * The MCP servers of a project (WEBU-130, WEBU-145, spec MCP-Server 5 and 7): none by default; only org admins switch
 * them on, also with a personal token, never an admin of the project alone (not even in the project they created); its admins read
 * name, host or command and whether a server is active; one event per server switched on or off; deleting a server or a
 * project removes the rows.
 */

it('switches servers on and off as a whole, one event per server, without a value', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $http = McpServer::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    $local = McpServer::factory()->local()->create(['name' => 'Shop', 'slug' => 'shop']);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/projects/WEB/mcp-servers')->assertOk()
        ->assertJsonPath('data.*.slug', ['analytics', 'shop'])
        ->assertJsonPath('data.*.enabled', [false, false]);

    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [strtoupper($local->id), $http->id]])->assertOk()
        ->assertJsonPath('data.*.enabled', [true, true])
        ->assertJsonPath('data.1', ['id' => $local->id, 'name' => 'Shop', 'slug' => 'shop', 'kind' => 'local', 'host' => null, 'command' => $local->command, 'active' => true, 'enabled' => true]);
    // the same set again changes nothing
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$http->id, $local->id]])->assertOk();
    expect(eventsOf(EventType::ProjectMcpServerEnabled, $project))->toHaveCount(2)
        ->and(eventsOf(EventType::ProjectMcpServerEnabled, $project)->first()->meta)->toMatchArray([
            'mcp_server_id' => $local->id, 'name' => 'Shop', 'slug' => 'shop', 'kind' => 'local', 'host' => null, 'command' => $local->command,
        ]);

    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$local->id]])->assertOk()
        ->assertJsonPath('data.*.enabled', [false, true]);
    $off = eventsOf(EventType::ProjectMcpServerDisabled, $project);
    expect($off)->toHaveCount(1)
        ->and($off->sole()->meta)->toMatchArray(['mcp_server_id' => $http->id, 'host' => $http->host])
        ->and($off->sole()->project_id)->toBe($project->id)
        ->and(json_encode([eventsOf(EventType::ProjectMcpServerEnabled)->all(), $off->all()]))->not->toContain('demo-key');
});

it('lists an inactive server only while the project has it on', function () {
    Project::factory()->create(['identifier' => 'WEB']);
    $paused = McpServer::factory()->create(['slug' => 'paused', 'active' => false]);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/projects/WEB/mcp-servers')->assertOk()->assertJsonCount(0, 'data');
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$paused->id]])->assertOk()
        ->assertJsonPath('data.0.active', false)->assertJsonPath('data.0.enabled', true);
});

it('refuses an admin of the project who is no org admin, also in a project they created', function () {
    $server = McpServer::factory()->create();
    $member = User::factory()->create();
    $this->actingAs($member)->postJson('/api/v1/projects', ['name' => 'Eigenes', 'identifier' => 'OWN'])->assertCreated();

    // the admin of the project reads
    $this->getJson('/api/v1/projects/OWN/mcp-servers')->assertOk()->assertJsonPath('data.0.enabled', false);
    $this->putJson('/api/v1/projects/OWN/mcp-servers', ['mcp_server_ids' => [$server->id]])->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.project_mcp_servers_org_admins'));

    expect(ProjectMcpServer::query()->count())->toBe(0)
        ->and(eventsOf(EventType::ProjectMcpServerEnabled))->toHaveCount(0);
});

it('lets a member of the project read nothing', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $this->actingAs(memberOf($project, ProjectRole::Member))->getJson('/api/v1/projects/WEB/mcp-servers')->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.project_mcp_servers_admins_only'));
});

it('switches on with a personal token too, and keeps run tokens away', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $server = McpServer::factory()->create();
    $admin = User::factory()->admin()->create();

    $this->withToken(apiToken($admin, ['read', 'write']))->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$server->id]])
        ->assertOk()->assertJsonPath('data.0.enabled', true);
    expect(eventsOf(EventType::ProjectMcpServerEnabled, $project))->toHaveCount(1);
    $this->getJson('/api/v1/projects/WEB/mcp-servers')->assertOk();
    forgetApiAuth();

    $agent = AgentWorld::agent([$project]);
    app(RoleAssignments::class)->setOrgRole($agent, OrgRole::Admin);
    $token = AgentWorld::token(AgentWorld::run($agent, WorkItem::factory()->create(['project_id' => $project->id])));
    $this->withToken($token)->getJson('/api/v1/projects/WEB/mcp-servers')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
});

it('refuses ids that are no list or name no server', function () {
    Project::factory()->create(['identifier' => 'WEB']);
    $server = McpServer::factory()->create();
    $this->actingAs(User::factory()->admin()->create());

    $this->putJson('/api/v1/projects/WEB/mcp-servers', [])->assertUnprocessable()->assertJsonPath('errors.mcp_server_ids.0', __('field.required'));
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => 'all'])->assertUnprocessable()
        ->assertJsonPath('errors.mcp_server_ids.0', __('field.mcp_server_ids.invalid'));
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$server->id, $server->id]])->assertUnprocessable()
        ->assertJsonPath('errors', ['mcp_server_ids.0' => [__('field.mcp_server_ids.invalid')], 'mcp_server_ids.1' => [__('field.mcp_server_ids.invalid')]]);
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$server->id, '01kzzzzzzzzzzzzzzzzzzzzzzz']])->assertUnprocessable()
        ->assertJsonPath('errors', ['mcp_server_ids.1' => [__('field.mcp_server_ids.unknown')]]);

    expect(ProjectMcpServer::query()->count())->toBe(0);
});

it('cleans up when the server or the project goes', function () {
    $web = Project::factory()->create(['identifier' => 'WEB']);
    $ops = Project::factory()->create(['identifier' => 'OPS']);
    [$a, $b] = McpServer::factory()->count(2)->create();
    $this->actingAs(User::factory()->admin()->create());
    $this->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$a->id, $b->id]])->assertOk();
    $this->putJson('/api/v1/projects/OPS/mcp-servers', ['mcp_server_ids' => [$a->id]])->assertOk();

    $this->deleteJson("/api/v1/mcp-servers/{$a->id}")->assertNoContent();
    expect(ProjectMcpServer::query()->pluck('mcp_server_id')->all())->toBe([$b->id]);

    $web->update(['deleting_at' => now()]);
    PurgeProject::run(Actor::system(User::defaultBot(), 'test'), $web);
    expect(ProjectMcpServer::query()->count())->toBe(0)
        ->and(Project::query()->whereKey($ops->id)->exists())->toBeTrue();
});
