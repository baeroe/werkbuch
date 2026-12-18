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
 * open questions the same way (`openOf`, with the reason of the move). Each writes `question.withdrawn` on the item with
 * `meta.question_id`; the strand of the agent that asked stops waiting without a run (AwaitAnswer).
 */
final class WithdrawQuestion
{
    use AsAction;

    /** The reasons of a withdrawal by werkbuch, by what happened to the item. */
    public const ITEM_CLOSED = 'item_closed';

    public const ITEM_ARCHIVED = 'item_archived';

    public const ITEM_DELETED = 'item_deleted';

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

    private static function write(Actor $actor, WorkItem $locked, Question $question): void
    {
        $question->forceFill(['state' => Question::WITHDRAWN, 'withdrawn_at' => $question->freshTimestamp()])->save();
        AwaitAnswer::release($question);
        EventRecorder::record(EventType::QuestionWithdrawn, $actor, $locked, $locked->project, null, ['question_id' => $question->id]);
    }
}
