<?php

namespace App\Http\Resources;

use App\Models\Skill;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A skill of the organization (WEBU-166): its valid state; the text (`body`) only where one skill is answered
 * (`Skill::$with_body`), never in the list.
 *
 * @mixin Skill
 */
final class SkillResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Skill $skill */
        $skill = $this->resource;

        return [
            'id' => $skill->id,
            'name' => $skill->name,
            'description' => $skill->description,
            'body' => $this->when($skill->with_body, fn () => $skill->body),
            'active' => $skill->active,
            'version' => $skill->version,
            'created_by' => $skill->created_by,
            'created_at' => $skill->created_at?->toJSON(),
            'updated_at' => $skill->updated_at?->toJSON(),
        ];
    }
}
