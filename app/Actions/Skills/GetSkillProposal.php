<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\SkillProposal;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * One proposal of an agent with its text (WEBU-168, org admins).
 */
final class GetSkillProposal
{
    use AsAction;

    /**
     * @throws Problem 403
     */
    public function handle(Actor $actor, SkillProposal $proposal): SkillProposal
    {
        Authorize::check($actor, 'manageSkills', Organization::class);
        $proposal->with_body = true;

        return $proposal;
    }
}
