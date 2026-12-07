<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Restores a version of a skill (WEBU-166, spec Skills 4, org admins): its description and text become the next version
 * by the restorer, as in the wiki; `active` stays. A version of another skill is the 404 of an unknown one. Under
 * `lockForUpdate` of the skill (deleted meanwhile: 404; its versions went with it, a version never changes). `skill.updated` names the new
 * version and `meta.restored_version` the number restored, never description or text.
 */
final class RestoreSkillVersion
{
    use AsAction;

    /**
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Skill $skill, SkillVersion $version): Skill
    {
        Authorize::check($actor, 'manageSkills', Organization::class);
        if ($version->skill_id !== $skill->id) {
            throw Problem::notFound();
        }

        $restored = DB::transaction(function () use ($actor, $skill, $version): Skill {
            $current = Skill::query()->lockForUpdate()->find($skill->id) ?? throw Problem::notFound();
            $before = $current->version;
            $current->update(['description' => $version->description, 'body' => $version->body, 'version' => $before + 1]);
            SaveSkill::keep($current, $actor);
            EventRecorder::record(EventType::SkillUpdated, $actor, $current, null, ['version' => ['old' => $before, 'new' => $current->version]], [
                ...SaveSkill::names($current), 'restored_version' => $version->version,
            ]);

            return $current;
        }, 3);

        $restored->with_body = true;

        return $restored;
    }
}
