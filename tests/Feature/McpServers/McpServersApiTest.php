<?php

use App\Access\OrgRole;
use App\Access\RoleAssignments;
use App\Events\EventType;
use App\Models\McpServer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The MCP servers over REST and MCP (WEBU-129, WEBU-145, spec MCP-Server 7): org admins read and write with a personal
 * token too; the whole address and the arguments only in the session, every other answer names host or command; a value
 * of a header or variable never comes back, only its name; run tokens reach none of it.
 */

/** The values of the test: none may show up in an answer, but address and arguments in the form of the org admin. */
const MCP_SECRETS = ['header' => 'header-secret-2222', 'env' => 'env-secret-4444'];

const MCP_FORM_ONLY = ['url' => 'url-secret-1111', 'args' => 'arg-secret-3333'];

$http = fn (array $headers = [['name' => 'Authorization', 'value' => 'Bearer header-secret-2222']]) => [
    'name' => 'Analytics', 'slug' => 'analytics', 'kind' => 'http', 'active' => true,
    'url' => 'https://mcp.analytics.example.com/mcp?key=url-secret-1111', 'headers' => $headers,
];

$local = [
    'name' => 'Shop', 'slug' => 'shop', 'kind' => 'local', 'active' => true,
    'command' => 'npx', 'args' => ['-y', '@example/shop-mcp@1.2.3', '--token=arg-secret-3333'],
    'env' => [['name' => 'SHOP_API_KEY', 'value' => 'env-secret-4444']],
];

it('finds no value in any answer, but address and arguments in the form of the org admin', function () use ($http, $local) {
    $admin = User::factory()->admin()->create();
    $form = [];
    $other = [];

    // the session: the form of the org admin
    $this->actingAs($admin);
    $a = $this->postJson('/api/v1/mcp-servers', $http())->assertCreated();
    $b = $this->postJson('/api/v1/mcp-servers', $local)->assertCreated();
    $form[] = $a->getContent();
    $form[] = $b->getContent();
    $form[] = $this->getJson('/api/v1/mcp-servers')->assertOk()->getContent();
    $form[] = $this->getJson('/api/v1/mcp-servers/'.$a->json('data.id'))->assertOk()->getContent();
    // an empty value keeps the stored one
    $form[] = $this->putJson('/api/v1/mcp-servers/'.$a->json('data.id'), $http([['name' => 'Authorization', 'value' => null]]))->assertOk()->getContent();

    expect($a->json('data'))->toMatchArray([
        'slug' => 'analytics', 'kind' => 'http', 'host' => 'mcp.analytics.example.com', 'url' => 'https://mcp.analytics.example.com/mcp?key=url-secret-1111',
        'command' => null, 'args' => null, 'value_names' => ['Authorization'],
    ])->and($b->json('data'))->toMatchArray([
        'kind' => 'local', 'host' => null, 'url' => null, 'command' => 'npx', 'args' => $local['args'], 'value_names' => ['SHOP_API_KEY'],
    ])->and(McpServer::query()->findOrFail($a->json('data.id'))->headers)->toBe([['name' => 'Authorization', 'value' => 'Bearer header-secret-2222']]);

    // a token of the same org admin (REST and MCP): host and command, no address, no arguments
    $token = apiToken($admin, ['read', 'write', 'mcp']);
    forgetApiAuth();
    $list = $this->withToken($token)->getJson('/api/v1/mcp-servers')->assertOk();
    $show = $this->withToken($token)->getJson('/api/v1/mcp-servers/'.$b->json('data.id'))->assertOk();
    expect($list->json('data.*.host'))->toBe(['mcp.analytics.example.com', null])
        ->and($list->json('data.*.url'))->toBe([null, null])
        ->and($show->json('data'))->toMatchArray(['command' => 'npx', 'args' => null, 'value_names' => ['SHOP_API_KEY']]);
    $mcp = McpClient::for($this, $token)->call('agents', ['action' => 'list-mcp-servers', 'per_page' => 5]);
    expect($mcp['isError'] ?? false)->toBeFalse()
        ->and($mcp['structuredContent']['data'][1]['command'])->toBe('npx');
    $other = [$list->getContent(), $show->getContent(), json_encode($mcp)];

    // the events of all of it
    $events = DB::table('events')->where('subject_type', 'mcp_server')->get();
    expect($events)->toHaveCount(2);
    $other[] = json_encode($events);

    foreach ([...$form, ...$other] as $answer) {
        foreach (MCP_SECRETS as $secret) {
            expect($answer)->not->toContain($secret);
        }
    }
    foreach ($other as $answer) {
        foreach (MCP_FORM_ONLY as $secret) {
            expect($answer)->not->toContain($secret);
        }
    }
    expect(implode('', $form))->toContain(MCP_FORM_ONLY['url'])->toContain(MCP_FORM_ONLY['args']);
});

it('writes with a personal token of an org admin too, without address, arguments or values in the answer', function () use ($http) {
    $admin = User::factory()->admin()->create();
    $token = apiToken($admin, ['read', 'write']);

    $created = $this->withToken($token)->postJson('/api/v1/mcp-servers', $http())->assertCreated()
        ->assertJsonPath('data.host', 'mcp.analytics.example.com')->assertJsonPath('data.url', null)->assertJsonPath('data.value_names', ['Authorization']);
    $id = $created->json('data.id');
    $this->withToken($token)->putJson("/api/v1/mcp-servers/{$id}", [...$http([['name' => 'Authorization', 'value' => null]]), 'active' => false])->assertOk()
        ->assertJsonPath('data.active', false)->assertJsonPath('data.url', null);
    $server = McpServer::query()->findOrFail($id);
    expect($server->headers)->toBe([['name' => 'Authorization', 'value' => 'Bearer header-secret-2222']])
        ->and($created->getContent())->not->toContain(MCP_SECRETS['header'])->not->toContain(MCP_FORM_ONLY['url'])
        ->and(eventsOf(EventType::McpServerCreated, $server))->toHaveCount(1)
        ->and(eventsOf(EventType::McpServerUpdated, $server))->toHaveCount(1);
    $this->withToken($token)->deleteJson("/api/v1/mcp-servers/{$id}")->assertNoContent();
    expect(eventsOf(EventType::McpServerDeleted, $server))->toHaveCount(1);
    forgetApiAuth();

    // a member's token: the right, not the token, decides
    $this->withToken(apiToken(User::factory()->create(), ['read', 'write']))->postJson('/api/v1/mcp-servers', $http())->assertForbidden()->assertJsonPath('reason', 'forbidden');
    expect(McpServer::query()->count())->toBe(0);
});

it('lets only org admins read and write', function () use ($http) {
    $admin = User::factory()->admin()->create();
    $server = McpServer::factory()->create();

    $this->actingAs(User::factory()->create());
    $this->getJson('/api/v1/mcp-servers')->assertForbidden();
    $this->getJson("/api/v1/mcp-servers/{$server->id}")->assertForbidden();

    $this->actingAs($admin);
    $this->putJson("/api/v1/mcp-servers/{$server->id}", [...$http(), 'url' => 'https://other.example.com/mcp', 'headers' => [['name' => 'Authorization']]])
        ->assertUnprocessable();
    $this->deleteJson("/api/v1/mcp-servers/{$server->id}")->assertNoContent();
    $this->getJson("/api/v1/mcp-servers/{$server->id}")->assertNotFound();
    expect(McpServer::query()->count())->toBe(0);
});

it('keeps run tokens away from the servers, even of an org admin bot', function () {
    McpServer::factory()->create();
    $project = Project::factory()->create();
    $agent = AgentWorld::agent([$project]);
    app(RoleAssignments::class)->setOrgRole($agent, OrgRole::Admin);
    $token = AgentWorld::token(AgentWorld::run($agent, WorkItem::factory()->create(['project_id' => $project->id])));

    $this->withToken($token)->getJson('/api/v1/mcp-servers')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $mcp = McpClient::for($this, $token)->call('agents', ['action' => 'list-mcp-servers']);
    expect($mcp['isError'])->toBeTrue()
        ->and($mcp['structuredContent']['reason'])->toBe('agent_forbidden');
});

it('refuses every write of a run token, even of an org admin bot, over REST and MCP (WEBU-145)', function () use ($http) {
    $server = McpServer::factory()->create();
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $agent = AgentWorld::agent([$project]);
    app(RoleAssignments::class)->setOrgRole($agent, OrgRole::Admin);
    $token = AgentWorld::token(AgentWorld::run($agent, WorkItem::factory()->create(['project_id' => $project->id])));

    $this->withToken($token)->postJson('/api/v1/mcp-servers', $http())->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->putJson("/api/v1/mcp-servers/{$server->id}", $http())->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->deleteJson("/api/v1/mcp-servers/{$server->id}")->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->putJson('/api/v1/projects/WEB/mcp-servers', ['mcp_server_ids' => [$server->id]])->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');

    $mcp = McpClient::for($this, $token);
    foreach ([
        ['action' => 'create-mcp-server', 'input' => $http()],
        ['action' => 'update-mcp-server', 'mcp_server' => $server->id, 'input' => $http()],
        ['action' => 'delete-mcp-server', 'mcp_server' => $server->id],
        ['action' => 'set-project-mcp-servers', 'project' => 'WEB', 'input' => ['mcp_server_ids' => [$server->id]]],
    ] as $arguments) {
        $answer = $mcp->call('manage-agents', $arguments);
        expect($answer['isError'])->toBeTrue($arguments['action'])
            ->and($answer['structuredContent']['reason'])->toBe('agent_forbidden', $arguments['action']);
    }

    expect(McpServer::query()->count())->toBe(1)
        ->and(McpServer::query()->sole()->updated_at?->eq($server->updated_at))->toBeTrue()
        ->and(DB::table('project_mcp_servers')->count())->toBe(0);
});

it('creates a server with a header over MCP, switches it on in a project, changes and deletes it (WEBU-145)', function () {
    $admin = User::factory()->admin()->create();
    $project = Project::factory()->create(['identifier' => 'KRIM']);
    $mcp = McpClient::for($this, apiToken($admin, ['read', 'write', 'mcp']));
    $body = ['name' => 'Krimi', 'slug' => 'krimi', 'kind' => 'http', 'active' => true,
        'url' => 'https://mcp.krimi.example.com/mcp', 'headers' => [['name' => 'X-Api-Key', 'value' => 'header-secret-2222']]];

    $created = $mcp->call('manage-agents', ['action' => 'create-mcp-server', 'input' => $body]);
    expect($created['isError'] ?? false)->toBeFalse((string) json_encode($created));
    $id = $created['structuredContent']['data']['id'];
    $on = $mcp->call('manage-agents', ['action' => 'set-project-mcp-servers', 'project' => 'KRIM', 'input' => ['mcp_server_ids' => [$id]]]);
    $read = $mcp->call('agents', ['action' => 'list-project-mcp-servers', 'project' => 'KRIM']);
    $changed = $mcp->call('manage-agents', ['action' => 'update-mcp-server', 'mcp_server' => $id, 'input' => [...$body, 'name' => 'Krimi-Archiv', 'headers' => [['name' => 'X-Api-Key', 'value' => null]]]]);

    expect($created['structuredContent']['data'])->toMatchArray(['slug' => 'krimi', 'host' => 'mcp.krimi.example.com', 'url' => null, 'value_names' => ['X-Api-Key']])
        ->and($on['structuredContent']['data'])->toBe([['id' => $id, 'name' => 'Krimi', 'slug' => 'krimi', 'kind' => 'http', 'host' => 'mcp.krimi.example.com', 'command' => null, 'active' => true, 'enabled' => true]])
        ->and($read['structuredContent']['data'])->toBe($on['structuredContent']['data'])
        ->and($changed['structuredContent']['data']['name'])->toBe('Krimi-Archiv')
        ->and(McpServer::query()->findOrFail($id)->headers)->toBe([['name' => 'X-Api-Key', 'value' => 'header-secret-2222']])
        ->and(eventsOf(EventType::ProjectMcpServerEnabled, $project))->toHaveCount(1);
    // what the interface reads: the same server, switched on in KRIM
    $this->actingAs($admin)->getJson('/api/v1/projects/KRIM/mcp-servers')->assertOk()
        ->assertJsonPath('data.0.name', 'Krimi-Archiv')->assertJsonPath('data.0.enabled', true);

    $deleted = $mcp->call('manage-agents', ['action' => 'delete-mcp-server', 'mcp_server' => $id]);
    expect($deleted['structuredContent'])->toBe(['done' => true])
        ->and(McpServer::query()->count())->toBe(0)
        ->and(DB::table('project_mcp_servers')->count())->toBe(0);
    foreach ([$created, $on, $read, $changed] as $answer) {
        expect((string) json_encode($answer))->not->toContain('header-secret-2222');
    }
});

it('answers no address or arguments a new APP_KEY cannot decrypt', function () {
    $this->actingAs(User::factory()->admin()->create());
    $server = McpServer::factory()->create();
    DB::table('mcp_servers')->where('id', $server->id)->update(['url' => 'not-encrypted']);

    $this->getJson("/api/v1/mcp-servers/{$server->id}")->assertOk()
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.host', 'mcp.analytics.example.com');
});
