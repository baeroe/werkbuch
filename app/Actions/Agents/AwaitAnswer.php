<?php

namespace App\Actions\Agents;

use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Question;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A strand waits for the answer to a question its agent asked at its item (WEBU-246, spec Zu tun 6.2): paused with
 * `question`, the item stays with the bot and on its state. The answer wakes it through the door with `answer`
 * (FollowEvent); a withdrawal (the item closed, archived, deleted) ends the wait without a run. Unlike `needs_person`
 * nothing goes to a person: the question is what the person sees.
 */
final class AwaitAnswer
{
    use AsAction;

    public const REASON = 'question';

    /**
     * At the end of a session (HandleRunResult): the open strand waits while a question one of its runs asked at its item
     * is open. Answers whether it waits.
     */
    public function handle(Actor $actor, AgentThread $thread): bool
    {
        return DB::transaction(function () use ($thread): bool {
            // the item before the runs and the strand (A592); AskQuestion and AnswerQuestion lock the item too
            ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            [, $locked] = AgentFlow::lockStrand($thread);
            if ($locked->status !== AgentThread::OPEN || ! self::asks($locked)) {
                return false;
            }
            $locked->forceFill(['status' => AgentThread::PAUSED, 'pause_reason' => self::REASON])->save();

            return true;
        }, 3);
    }

    /**
     * In the transaction of an answer or a withdrawal, the item locked: the strand of the run that asked stops waiting. It
     * wakes nothing, the answer does that after the commit; the end of that session waits again for a question still open.
     */
    public static function release(Question $question): void
    {
        $threadId = $question->run_id === null ? null : AgentRun::query()->whereKey($question->run_id)->value('thread_id');
        $locked = $threadId === null ? null : AgentThread::query()->lockForUpdate()->whereKey($threadId)->where('work_item_id', $question->work_item_id)
            ->where('status', AgentThread::PAUSED)->where('pause_reason', self::REASON)->first();
        $locked?->forceFill(['status' => AgentThread::OPEN, 'pause_reason' => null])->save();
    }

    /** Whether a question a run of the strand asked at its item is open. */
    private static function asks(AgentThread $thread): bool
    {
        return Question::query()->where('work_item_id', $thread->work_item_id)->where('state', Question::OPEN)
            ->whereIn('run_id', AgentRun::query()->select('id')->where('thread_id', $thread->id))->exists();
    }
}
