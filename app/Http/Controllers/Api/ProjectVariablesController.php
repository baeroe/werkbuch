<?php

namespace App\Http\Controllers\Api;

use App\Actions\Agents\ListProjectVariables;
use App\Actions\Agents\SetProjectVariables;
use App\Http\Api\Answer;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectVariableResource;
use App\Models\Project;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The variables of a project for the setup and stop commands of a worktree (WEBU-176, spec Projekt-Variablen 6): who
 * sees the project reads the names, its admins set them, also with a personal token; never a run token, never a value.
 */
final class ProjectVariablesController extends Controller
{
    /**
     * List the variables of a project.
     *
     * The names, never a value. Whoever sees the project.
     */
    #[Answer(200, AgentSchemas::class, 'projectVariables', 'The variables of the project.')]
    public function index(Request $request, Project $project): JsonResponse
    {
        return ProjectVariableResource::collection(ListProjectVariables::run(Actor::fromRequest($request), $project))->response();
    }

    /**
     * Set the variables of a project.
     *
     * As a whole; a value left empty keeps the stored one. The admins of the project.
     */
    #[Body(AgentSchemas::class, 'projectVariablesBody')]
    #[Answer(200, AgentSchemas::class, 'projectVariables', 'The variables of the project after the change.')]
    public function update(Request $request, Project $project): JsonResponse
    {
        return ProjectVariableResource::collection(SetProjectVariables::run(Actor::fromRequest($request), $project, $request->all()))->response();
    }
}
