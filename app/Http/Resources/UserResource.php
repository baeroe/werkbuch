<?php

namespace App\Http\Resources;

use App\Access\Visibility;
use App\Models\User;
use App\Support\ImageInput;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account as `User` of resources/js/types.ts (lists, `GET /users/{user}`; `GET /me` adds the rights, MeResource):
 * language and time zone are the effective ones, the inherited setting of the organization when the account has none of
 * its own, and sending them back changes nothing (A391); the description, `wakes_agents` and `all_projects` only come with bots. The role in the
 * organization comes from the RoleIndex (one query for all accounts per request); lists load the avatars with the
 * accounts (`with('media')`).
 *
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'id' => $user->id,
            'type' => $user->type->value,
            'name' => $user->name,
            'handle' => $user->handle,
            'email' => $user->email,
            'org_role' => Visibility::orgRole($user)->value,
            'is_default_bot' => $user->is_default_bot,
            'owner_id' => $user->owner_id,
            'description' => $this->when($user->isBot(), fn () => (string) $user->description),
            'wakes_agents' => $this->when($user->isBot(), fn () => (bool) $user->wakes_agents),
            // in every project that is not archived, also in later ones (WEBU-273)
            'all_projects' => $this->when($user->isBot(), fn () => (bool) $user->all_projects),
            /** @format date-time */
            'disabled_at' => $user->disabled_at?->toJSON(),
            /** @format uri */
            'avatar_url' => ImageInput::url($user, 'avatar'),
            'locale' => $user->effectiveLocale()->value,
            'timezone' => $user->effectiveTimezone(),
        ];
    }
}
