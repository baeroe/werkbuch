<?php

namespace App\Http\Resources;

use App\Models\Skill;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A skill as the admins of a project see it (WEBU-167, spec Skills 6): name, description, version, whether it is active
 * and whether the project switched it on; never the text.
 *
 * @mixin Skill
 */
final class ProjectSkillResource extends JsonResource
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
            'version' => $skill->version,
            'active' => $skill->active,
            'enabled' => (bool) $skill->enabled,
        ];
    }
}
