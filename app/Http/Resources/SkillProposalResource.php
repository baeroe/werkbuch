<?php

namespace App\Http\Resources;

use App\Models\SkillProposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A proposal of an agent (WEBU-168): what it proposes, why, where it came from and what became of it; the text
 * (`body`) only where one proposal is answered (`SkillProposal::$with_body`), never in the list.
 *
 * @mixin SkillProposal
 */
final class SkillProposalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SkillProposal $proposal */
        $proposal = $this->resource;

        return [
            'id' => $proposal->id,
            'skill_id' => $proposal->skill_id,
            'name' => $proposal->name,
            'description' => $proposal->description,
            'body' => $this->when($proposal->with_body, fn () => $proposal->body),
            'reason' => $proposal->reason,
            'status' => $proposal->status,
            'agent_run_id' => $proposal->agent_run_id,
            'work_item_id' => $proposal->work_item_id,
            'project_id' => $proposal->project_id,
            'proposed_by' => $proposal->proposed_by,
            'decided_by' => $proposal->decided_by,
            'decided_at' => $proposal->decided_at?->toJSON(),
            'decision_reason' => $proposal->decision_reason,
            'created_at' => $proposal->created_at?->toJSON(),
            'updated_at' => $proposal->updated_at?->toJSON(),
        ];
    }
}
