<?php

namespace App\Http\Controllers\Api;

use App\Actions\Skills\GetSkillVersion;
use App\Actions\Skills\ListSkillVersions;
use App\Actions\Skills\RestoreSkillVersion;
use App\Http\Api\ApiList;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\SkillResource;
use App\Http\Resources\SkillVersionResource;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The versions of a skill (WEBU-166, org admins). `{skill}` and `{skillVersion}` are bound by ULID only; whether the
 * version belongs to the skill, the actions decide.
 */
final class SkillVersionsController extends Controller
{
    /**
     * List the versions of a skill.
     *
     * Newest (the valid one) first, without text.
     */
    #[ListOf(ListSkillVersions::class)]
    public function index(Request $request, Skill $skill): JsonResponse
    {
        return ApiList::respond(ListSkillVersions::run(Actor::fromRequest($request), $skill, $request->query()), SkillVersionResource::class);
    }

    /**
     * Read a version of a skill.
     *
     * With its description and text.
     */
    public function show(Request $request, Skill $skill, SkillVersion $skillVersion): SkillVersionResource
    {
        return new SkillVersionResource(GetSkillVersion::run(Actor::fromRequest($request), $skill, $skillVersion));
    }

    /**
     * Restore a version of a skill.
     *
     * Its description and text become the next version, `{data: Skill}`.
     */
    public function restore(Request $request, Skill $skill, SkillVersion $skillVersion): SkillResource
    {
        return new SkillResource(RestoreSkillVersion::run(Actor::fromRequest($request), $skill, $skillVersion));
    }
}
