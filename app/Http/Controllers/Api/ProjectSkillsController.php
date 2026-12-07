<?php

namespace App\Http\Controllers\Api;

use App\Actions\Skills\ListProjectSkills;
use App\Actions\Skills\ReadProjectSkill;
use App\Actions\Skills\SetProjectSkills;
use App\Http\Api\Answer;
use App\Http\Api\Body;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProjectSkillResource;
use App\Http\Resources\SkillResource;
use App\Models\Project;
use App\Models\Skill;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The skills of a project (WEBU-167, spec Skills 6 and 7): its admins read and switch them on, also with a personal
 * token; whoever sees the project, an agent through the token of its run too, reads the text of one switched on there.
 */
final class ProjectSkillsController extends Controller
{
    /**
     * List the skills of a project.
     *
     * Every active skill and every one switched on here, by name, with `enabled`; without the text. The admins of the
     * project.
     */
    #[Answer(200, AgentSchemas::class, 'projectSkills', 'The skills of the project.')]
    public function index(Request $request, Project $project): JsonResponse
    {
        return ProjectSkillResource::collection(ListProjectSkills::run(Actor::fromRequest($request), $project))->response();
    }

    /**
     * Set the skills of a project.
     *
     * Which skills the project switches on, as a whole; org admins and the admins of the project. Every run of the
     * project names the active ones.
     */
    #[Body(AgentSchemas::class, 'projectSkillsBody')]
    #[Answer(200, AgentSchemas::class, 'projectSkills', 'The skills of the project after the change.')]
    public function update(Request $request, Project $project): JsonResponse
    {
        return ProjectSkillResource::collection(SetProjectSkills::run(Actor::fromRequest($request), $project, $request->all()))->response();
    }

    /**
     * Read a skill of a project.
     *
     * Its valid text, while it is active and switched on in the project; otherwise 404. Whoever sees the project, the
     * token of a run only in the project of its run.
     */
    public function show(Request $request, Project $project, Skill $skill): SkillResource
    {
        return new SkillResource(ReadProjectSkill::run(Actor::fromRequest($request), $project, $skill));
    }
}
