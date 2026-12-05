<?php

namespace App\Http\Controllers\Api;

use App\Actions\McpServers\ListProjectMcpServers;
use App\Actions\McpServers\SetProjectMcpServers;
use App\Http\Api\Answer;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectMcpServerResource;
use App\Models\Project;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The MCP servers of a project (WEBU-130, spec MCP-Server 5 and 7): its admins read them, also with a token; only org
 * admins switch them on, and only from the session.
 */
final class ProjectMcpServersController extends Controller
{
    /**
     * List the MCP servers of a project.
     *
     * Every active server and every one switched on here, by name, with `enabled`; never an address, argument or value.
     * The admins of the project.
     */
    #[Answer(200, AgentSchemas::class, 'projectMcpServers', 'The MCP servers of the project.')]
    public function index(Request $request, Project $project): JsonResponse
    {
        return ProjectMcpServerResource::collection(ListProjectMcpServers::run(Actor::fromRequest($request), $project))->response();
    }

    /**
     * Set the MCP servers of a project.
     *
     * Which servers the project switches on, as a whole; org admins only, from the session. Every run of the project
     * gets the active ones.
     */
    #[Body(AgentSchemas::class, 'projectMcpServersBody')]
    #[Answer(200, AgentSchemas::class, 'projectMcpServers', 'The MCP servers of the project after the change.')]
    public function update(Request $request, Project $project): JsonResponse
    {
        return ProjectMcpServerResource::collection(SetProjectMcpServers::run(Actor::fromRequest($request), $project, $request->all()))->response();
    }
}
