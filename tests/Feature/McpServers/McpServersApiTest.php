<?php

use App\Access\OrgRole;
use App\Access\RoleAssignments;
use App\Models\McpServer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The MCP servers over REST and MCP (WEBU-129, spec MCP-Server 7): org admins read with a token too, write only from the
 * session; the whole address and the arguments only in the session, every other answer names host or command; a value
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

it('writes only from the session, and lets only org admins read', function () use ($http) {
    $admin = User::factory()->admin()->create();
    $server = McpServer::factory()->create();
    $token = apiToken($admin, ['read', 'write']);

    $this->withToken($token)->postJson('/api/v1/mcp-servers', $http())->assertForbidden()->assertJsonPath('reason', 'session_required');
    $this->withToken($token)->deleteJson("/api/v1/mcp-servers/{$server->id}")->assertForbidden()->assertJsonPath('reason', 'session_required');
    forgetApiAuth();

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

it('answers no address or arguments a new APP_KEY cannot decrypt', function () {
    $this->actingAs(User::factory()->admin()->create());
    $server = McpServer::factory()->create();
    DB::table('mcp_servers')->where('id', $server->id)->update(['url' => 'not-encrypted']);

    $this->getJson("/api/v1/mcp-servers/{$server->id}")->assertOk()
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.host', 'mcp.analytics.example.com');
});
