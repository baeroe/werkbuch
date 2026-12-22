<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Actions\Questions\WithdrawQuestion;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\Actor;
use App\Support\CatalogLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Deletes a skill of the organization with its versions (WEBU-166, org admins); the next run no longer gets it. Read
 * afresh under `lockForUpdate`: a second deletion finds it gone (404, no second event). The event names the skill and
 * its version, never description or text. The open questions about its open proposals are withdrawn first (WEBU-311).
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
            CatalogLock::take();
            $current = Skill::query()->lockForUpdate()->find($skill->id) ?? throw Problem::notFound();
            // the cascade takes its open proposals: the questions about them could never be answered (WEBU-311)
            WithdrawQuestion::ofProposals($actor, array_values(SkillProposal::query()->where('skill_id', $current->id)->where('status', SkillProposal::OPEN)->get()->map(fn (SkillProposal $open) => $open->id)->all()));

            EventRecorder::record(EventType::SkillDeleted, $actor, $current, null, meta: SaveSkill::names($current));
            $current->delete();
        });
    }
}
