<?php

namespace App\Http\Controllers\Api;

use App\Actions\Skills\ApproveSkillProposal;
use App\Actions\Skills\GetSkillProposal;
use App\Actions\Skills\ListSkillProposals;
use App\Actions\Skills\ProposeSkill;
use App\Actions\Skills\RejectSkillProposal;
use App\Http\Api\ApiList;
use App\Http\Api\Body;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\SkillProposalResource;
use App\Http\Resources\SkillResource;
use App\Models\SkillProposal;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The proposals of agents (WEBU-168, spec Skills 5): an agent proposes through the token of a run of the kind work; org
 * admins propose too and read, approve and reject them, also with a personal token. `{skillProposal}` is bound by ULID only.
 */
final class SkillProposalsController extends Controller
{
    /**
     * List the proposals of skills.
     *
     * Newest first, without their text; org admins. The token of a run gets only `id`, `skill_id`, `name`, `status`
     * and the times.
     */
    #[ListOf(ListSkillProposals::class)]
    public function index(Request $request): JsonResponse
    {
        return ApiList::respond(ListSkillProposals::run(Actor::fromRequest($request), $request->query()), SkillProposalResource::class);
    }

    /**
     * Propose a skill.
     *
     * A new skill or a new description and text of one switched on in the project of the run, with the reason. An agent
     * through the token of a run of the kind work, or an org admin; nothing changes for runs until an org admin approves it.
     */
    #[Body(AgentSchemas::class, 'skillProposal')]
    public function store(Request $request): JsonResponse
    {
        return (new SkillProposalResource(ProposeSkill::run(Actor::fromRequest($request), $request->all())))->response()->setStatusCode(201);
    }

    /**
     * Read a proposal of a skill.
     *
     * With its text; org admins.
     */
    public function show(Request $request, SkillProposal $skillProposal): SkillProposalResource
    {
        return new SkillProposalResource(GetSkillProposal::run(Actor::fromRequest($request), $skillProposal));
    }

    /**
     * Approve a proposal of a skill.
     *
     * It becomes the next version of its skill, or a new active skill switched on in the project of its run,
     * `{data: Skill}`. With `description` or `body` the admin takes it over with changes.
     */
    #[Body(AgentSchemas::class, 'skillProposalApproval')]
    public function approve(Request $request, SkillProposal $skillProposal): JsonResponse
    {
        // 200 also for a new skill: the answer of a decision, not of `POST /skills`
        return (new SkillResource(ApproveSkillProposal::run(Actor::fromRequest($request), $skillProposal, $request->all())))->response()->setStatusCode(200);
    }

    /**
     * Reject a proposal of a skill.
     *
     * With a reason, which goes as a comment to the item the proposal came from.
     */
    #[Body(AgentSchemas::class, 'skillProposalRejection')]
    public function reject(Request $request, SkillProposal $skillProposal): SkillProposalResource
    {
        return new SkillProposalResource(RejectSkillProposal::run(Actor::fromRequest($request), $skillProposal, $request->all()));
    }
}
