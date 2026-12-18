<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The projects of a bot as they are kept at the bot (WEBU-273): `all` or the projects it is a member of that are not
 * archived, and the role a chosen project gives it. Archived projects stay out: the setting leaves them as they are.
 *
 * @mixin User
 */
final class BotProjectsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $bot */
        $bot = $this->resource;

        return [
            'all' => $bot->all_projects,
            'role' => $bot->projects_role,
            /** @var list<string> */
            'project_ids' => $bot->activeProjectIds(),
        ];
    }
}
