<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Actions\Comments\AddComment;
use App\Actions\Questions\WithdrawQuestion;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\SkillProposal;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\CatalogInput;
use App\Support\CatalogLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * An org admin rejects an open proposal with a reason (WEBU-168, spec Skills 5). The reason goes as a comment of the
 * admin to the item the proposal came from, so the agent reads it in its next run; an item gone or archived (or in an
 * archived project) takes none, the reason stays on the proposal. Every open question about the proposal is withdrawn (WEBU-311). A proposal no longer open is 409
 * `skill_proposal_closed`. The event names the skill, never the texts.
 */
final class RejectSkillProposal
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $input  `reason`
     *
     * @throws Problem 403, 404, 409
     * @throws ValidationException
     */
    public function handle(Actor $actor, SkillProposal $proposal, array $input): SkillProposal
    {
        Authorize::check($actor, 'manageSkills', Organization::class);

        /** @var array{reason: string} $valid */
        $valid = Validator::make(CatalogInput::trim($input, ['reason']), [
            'reason' => ['required', 'filled', 'string', 'max:'.SkillProposal::REASON_MAX],
        ], [
            'reason.required' => __('field.required'),
            'reason' => __('field.skill_proposal.reason_invalid', ['max' => SkillProposal::REASON_MAX]),
        ])->validate();

        $rejected = DB::transaction(function () use ($actor, $proposal, $valid): SkillProposal {
            CatalogLock::take();
            $current = ApproveSkillProposal::open($proposal);
            $current->update(['status' => SkillProposal::REJECTED, 'decided_by' => $actor->user->id, 'decided_at' => now(), 'decision_reason' => $valid['reason']]);
            EventRecorder::record(EventType::SkillProposalRejected, $actor, $current, null, meta: ProposeSkill::names($current));
            WithdrawQuestion::ofProposals($actor, [$current->id]);

            $item = $current->work_item_id === null ? null : WorkItem::query()->whereNull('archived_at')->find($current->work_item_id);
            if ($item !== null && $item->project->archived_at === null) {
                AddComment::run($actor, $item, ['body' => __('comment.skill_proposal_rejected', ['name' => $current->name, 'reason' => $valid['reason']])]);
            }

            return $current;
        }, 3);

        $rejected->with_body = true;

        return $rejected;
    }
}
