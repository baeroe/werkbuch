<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * One version of a skill with description and text (WEBU-166, org admins); a version of another skill is the 404 of an
 * unknown one.
 */
final class GetSkillVersion
{
    use AsAction;

    /**
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Skill $skill, SkillVersion $version): SkillVersion
    {
        Authorize::check($actor, 'manageSkills', Organization::class);
        if ($version->skill_id !== $skill->id) {
            throw Problem::notFound();
        }
        $version->with_body = true;

        return $version;
    }
}
