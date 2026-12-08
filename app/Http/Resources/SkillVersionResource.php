<?php

namespace App\Http\Resources;

use App\Models\SkillVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A version of a skill (WEBU-166): number, author and time; description and text only where one version is read
 * (`SkillVersion::$with_body`), never in the list.
 *
 * @mixin SkillVersion
 */
final class SkillVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var SkillVersion $version */
        $version = $this->resource;

        return [
            'id' => $version->id,
            'skill_id' => $version->skill_id,
            'version' => $version->version,
            'author_id' => $version->author_id,
            'approved_by' => $version->approved_by,
            'created_at' => $version->created_at?->toJSON(),
            'description' => $this->when($version->with_body, fn () => $version->description),
            'body' => $this->when($version->with_body, fn () => $version->body),
        ];
    }
}
