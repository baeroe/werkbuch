<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * One skill of the organization with its valid text (WEBU-166, org admins).
 */
final class GetSkill
{
    use AsAction;

    /**
     * @throws Problem 403
     */
    public function handle(Actor $actor, Skill $skill): Skill
    {
        Authorize::check($actor, 'manageSkills', Organization::class);
        $skill->with_body = true;

        return $skill;
    }
}
