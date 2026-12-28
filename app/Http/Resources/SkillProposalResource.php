<?php

namespace App\Http\Resources;

use App\Models\SkillProposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A proposal of an agent (WEBU-168): what it proposes, why, where it came from and what became of it; the text
 * (`body`) only where one proposal is answered (`SkillProposal::$with_body`), never in the list. To a run token the
 * list gives only ID, name, skill and status (`SkillProposal::$names_only`, WEBU-310).
 *
 * @mixin SkillProposal
 */
final class SkillProposalResource extends JsonResource
{
    /**
     * @return array<array-key, mixed> the fields by name, the ones a run token does not get as one merged entry
     */
    public function toArray(Request $request): array
    {
        /** @var SkillProposal $proposal */
        $proposal = $this->resource;

        return [
            'id' => $proposal->id,
            'skill_id' => $proposal->skill_id,
            'name' => $proposal->name,
            'status' => $proposal->status,
            $this->mergeUnless($proposal->names_only, fn () => [
                'description' => $proposal->description,
                'body' => $this->when($proposal->with_body, fn () => $proposal->body),
                'reason' => $proposal->reason,
                'agent_run_id' => $proposal->agent_run_id,
                'work_item_id' => $proposal->work_item_id,
                'project_id' => $proposal->project_id,
                'proposed_by' => $proposal->proposed_by,
                'decided_by' => $proposal->decided_by,
                'decided_at' => $proposal->decided_at?->toJSON(),
                'decision_reason' => $proposal->decision_reason,
            ]),
            'created_at' => $proposal->created_at?->toJSON(),
            'updated_at' => $proposal->updated_at?->toJSON(),
        ];
    }
}
