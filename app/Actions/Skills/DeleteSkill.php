<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Deletes a skill of the organization with its versions (WEBU-166, org admins); the next run no longer gets it. Read
 * afresh under `lockForUpdate`: a second deletion finds it gone (404, no second event). The event names the skill and
 * its version, never description or text.
 */
final class DeleteSkill
{
    use AsAction;

    /**
     * @throws Problem 403, or 404 for a skill deleted meanwhile
     */
    public function handle(Actor $actor, Skill $skill): void
    {
        Authorize::check($actor, 'manageSkills', Organization::class);

        DB::transaction(function () use ($actor, $skill): void {
            $current = Skill::query()->lockForUpdate()->find($skill->id) ?? throw Problem::notFound();

            EventRecorder::record(EventType::SkillDeleted, $actor, $current, null, meta: SaveSkill::names($current));
            $current->delete();
        });
    }
}
