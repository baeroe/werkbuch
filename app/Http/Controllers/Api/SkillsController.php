<?php

namespace App\Http\Controllers\Api;

use App\Actions\Skills\DeleteSkill;
use App\Actions\Skills\GetSkill;
use App\Actions\Skills\ListSkills;
use App\Actions\Skills\SaveSkill;
use App\Http\Api\ApiList;
use App\Http\Api\Body;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\SkillResource;
use App\Models\Skill;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The skills of the organization (WEBU-166, spec Skills 4 and 8): org admins, also with a personal token; the token of
 * a run only lists them (WEBU-310). `{skill}` is bound by ULID only (any case).
 */
final class SkillsController extends Controller
{
    /**
     * List the skills.
     *
     * By name, without their text; org admins and the token of a run.
     */
    #[ListOf(ListSkills::class)]
    public function index(Request $request): JsonResponse
    {
        return ApiList::respond(ListSkills::run(Actor::fromRequest($request), $request->query()), SkillResource::class);
    }

    /**
     * Create a skill.
     *
     * Its first version.
     */
    #[Body(AgentSchemas::class, 'skill')]
    public function store(Request $request): JsonResponse
    {
        return (new SkillResource(SaveSkill::run(Actor::fromRequest($request), $request->all())))->response()->setStatusCode(201);
    }

    /**
     * Read a skill.
     *
     * With its valid text.
     */
    public function show(Request $request, Skill $skill): SkillResource
    {
        return new SkillResource(GetSkill::run(Actor::fromRequest($request), $skill));
    }

    /**
     * Change a skill.
     *
     * Only the keys sent change; a new description or text is the next version.
     */
    #[Body(AgentSchemas::class, 'skillPatch')]
    public function update(Request $request, Skill $skill): SkillResource
    {
        return new SkillResource(SaveSkill::run(Actor::fromRequest($request), $request->all(), $skill));
    }

    /**
     * Delete a skill.
     *
     * With all its versions; the next run no longer gets it.
     */
    public function destroy(Request $request, Skill $skill): Response
    {
        DeleteSkill::run(Actor::fromRequest($request), $skill);

        return response()->noContent();
    }
}
