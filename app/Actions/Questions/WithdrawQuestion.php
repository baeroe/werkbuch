<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Actions\Agents\AwaitAnswer;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Question;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Withdraws an open question (`POST /api/v1/questions/{question}/withdraw`, WEBU-244): its asker, a run token too. A
 * question that is no longer open is 409 `question_not_open`, one in an archived project 409 `project_archived`. Closing, archiving or deleting the item withdraws its
 * open questions the same way (`openOf`, with the reason of the move), deciding a skill proposal those about it (`ofProposals`). Each writes `question.withdrawn` on the item with
 * `meta.question_id`; the strand of the agent that asked stops waiting without a run (AwaitAnswer).
 */
final class WithdrawQuestion
{
    use AsAction;

    /** The reasons of a withdrawal by werkbuch, by what happened to the item. */
    public const ITEM_CLOSED = 'item_closed';

    public const ITEM_ARCHIVED = 'item_archived';

    public const ITEM_DELETED = 'item_deleted';

    /** The skill proposal a question decides was approved, rejected or replaced meanwhile (WEBU-311). */
    public const PROPOSAL_DECIDED = 'skill_proposal_decided';

    /**
     * @throws Problem
     */
    public function handle(Actor $actor, Question $question): Question
    {
        Authorize::check($actor, 'withdraw', $question);

        return DB::transaction(function () use ($actor, $question): Question {
            $locked = ItemLock::take($question->workItem);
            ItemLock::refuseArchived($locked);
            $fresh = AnswerQuestion::open($question);
            self::write($actor, $locked, $fresh);

            return GetQuestion::loaded($fresh, $actor->user);
        }, 3);
    }

    /**
     * Withdraws every open question of an item in the caller's transaction, as `$reason`. The caller holds the row of the
     * item (ItemLock, or the update of RemapStates), so AskQuestion, which locks it too, cannot add one meanwhile.
     */
    public static function openOf(Actor $actor, WorkItem $locked, string $reason): void
    {
        $open = Question::query()->where('work_item_id', $locked->id)->where('state', Question::OPEN)->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $question) {
            self::write($actor->withReason($reason), $locked, $question);
        }
    }

    /**
     * Withdraws every open question with an option about one of the proposals (WEBU-311), in the caller's transaction,
     * which holds the catalog: it locks each item after it, as AnswerQuestion does.
     *
     * @param  list<string>  $proposals
     */
    public static function ofProposals(Actor $actor, array $proposals): void
    {
        // without proposals the nested where would be empty and match every open question
        $open = $proposals === [] ? [] : Question::query()->where('state', Question::OPEN)
            ->where(fn ($query) => array_map(fn (string $id) => $query->orWhereJsonContains('options', [['proposal_id' => $id]]), $proposals))->orderBy('id')->get()->all();
        foreach ($open as $question) {
            $locked = ItemLock::take($question->workItem);
            $fresh = Question::query()->lockForUpdate()->findOrFail($question->id);
            if ($fresh->state === Question::OPEN) {
                self::write($actor->withReason(self::PROPOSAL_DECIDED), $locked, $fresh);
            }
        }
    }

    private static function write(Actor $actor, WorkItem $locked, Question $question): void
    {
        $question->forceFill(['state' => Question::WITHDRAWN, 'withdrawn_at' => $question->freshTimestamp()])->save();
        AwaitAnswer::release($question);
        EventRecorder::record(EventType::QuestionWithdrawn, $actor, $locked, $locked->project, null, ['question_id' => $question->id]);
    }
}
