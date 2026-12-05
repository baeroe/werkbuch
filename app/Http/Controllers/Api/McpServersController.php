<?php

namespace App\Http\Controllers\Api;

use App\Actions\McpServers\DeleteMcpServer;
use App\Actions\McpServers\GetMcpServer;
use App\Actions\McpServers\ListMcpServers;
use App\Actions\McpServers\SaveMcpServer;
use App\Http\Api\ApiList;
use App\Http\Api\Body;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\McpServerResource;
use App\Models\McpServer;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The MCP servers of the organization (WEBU-129, spec MCP-Server 7): org admins. Reading also with a token, then without
 * the address and the arguments; creating, replacing and deleting only from the session (no value passes through the
 * context of an agent). `{mcpServer}` is bound by ULID only (any case).
 */
final class McpServersController extends Controller
{
    /**
     * List the MCP servers.
     *
     * By name; never a value of a header or variable. The address and the arguments only in the session.
     */
    #[ListOf(ListMcpServers::class)]
    public function index(Request $request): JsonResponse
    {
        return ApiList::respond(ListMcpServers::run(Actor::fromRequest($request), $request->query()), McpServerResource::class);
    }

    /**
     * Create an MCP server.
     *
     * Only from the session.
     */
    #[Body(AgentSchemas::class, 'mcpServer')]
    public function store(Request $request): JsonResponse
    {
        return (new McpServerResource(SaveMcpServer::run(Actor::fromRequest($request), $request->all())))->response()->setStatusCode(201);
    }

    /**
     * Read an MCP server.
     */
    public function show(Request $request, McpServer $mcpServer): McpServerResource
    {
        return new McpServerResource(GetMcpServer::run(Actor::fromRequest($request), $mcpServer));
    }

    /**
     * Replace an MCP server.
     *
     * The server as a whole; only from the session.
     */
    #[Body(AgentSchemas::class, 'mcpServer')]
    public function update(Request $request, McpServer $mcpServer): McpServerResource
    {
        return new McpServerResource(SaveMcpServer::run(Actor::fromRequest($request), $request->all(), $mcpServer));
    }

    /**
     * Delete an MCP server.
     *
     * Only from the session; the next run no longer gets it.
     */
    public function destroy(Request $request, McpServer $mcpServer): Response
    {
        DeleteMcpServer::run(Actor::fromRequest($request), $mcpServer);

        return response()->noContent();
    }
}
