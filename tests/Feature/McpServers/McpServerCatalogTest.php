<?php

use App\Actions\McpServers\DeleteMcpServer;
use App\Actions\McpServers\GetMcpServer;
use App\Actions\McpServers\ListMcpServers;
use App\Events\EventType;
use App\Models\McpServer;
use App\Models\User;

// Reading and deleting MCP servers of the organization (WEBU-128): org admins only, values never in toArray() or an event.

it('lists the servers by name and gets one, without their values', function () {
    $admin = User::factory()->admin()->create();
    $b = McpServer::factory()->create(['name' => 'Beta']);
    $a = McpServer::factory()->local()->create(['name' => 'Alpha']);

    $list = ListMcpServers::run(actor($admin), []);
    expect(collect($list->page->items())->pluck('id')->all())->toBe([$a->id, $b->id])
        ->and(GetMcpServer::run(actor($admin), $b)->id)->toBe($b->id)
        ->and(array_keys($b->toArray()))->not->toContain('url', 'headers', 'args', 'env')
        ->and(json_encode([$a->toArray(), $b->toArray()]))->not->toContain('demo-key')->not->toContain('@example/mcp-server')->not->toContain('/mcp');
});

it('lets only accounts with org.manage read and delete servers', function () {
    $member = actor(User::factory()->create());
    $server = McpServer::factory()->create();
    $denied = __('problem.detail.mcp_servers_admins_only');

    expect(problemOf(fn () => ListMcpServers::run($member, []))->detail)->toBe($denied)
        ->and(problemOf(fn () => GetMcpServer::run($member, $server))->status)->toBe(403)
        ->and(problemOf(fn () => DeleteMcpServer::run($member, $server))->status)->toBe(403)
        ->and($server->fresh())->not->toBeNull();
});

it('deletes a server and records it without a value, once', function () {
    $admin = actor(User::factory()->admin()->create());
    $server = McpServer::factory()->local()->create(['name' => 'Shop', 'slug' => 'shop']);

    DeleteMcpServer::run($admin, $server);

    $event = eventsOf(EventType::McpServerDeleted, $server)->sole();
    expect($server->fresh())->toBeNull()
        ->and($event->changes)->toBeNull()
        ->and($event->meta)->toMatchArray(['name' => 'Shop', 'slug' => 'shop', 'kind' => 'local', 'host' => null, 'command' => 'npx'])
        ->and(json_encode($event->toArray()))->not->toContain('demo-key')->not->toContain('@example')
        ->and(problemOf(fn () => DeleteMcpServer::run($admin, $server))->status)->toBe(404)
        ->and(eventsOf(EventType::McpServerDeleted, $server))->toHaveCount(1);
});
