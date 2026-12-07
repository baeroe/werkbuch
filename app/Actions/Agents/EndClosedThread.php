<?php

namespace App\Actions\Agents;

use App\Actions\AgentRuns\CancelRun;
use App\Jobs\AdvanceAgentEpic;
use App\Models\AgentThread;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The end of a strand whose item a person closed (WEBU-90, A804): an open or paused strand of an item in Completed or
 * Canceled, or archived, ends (`closed`) when it has no open PR; what of it waits or runs is canceled, the item stays as
 * the person set it; the epic of a child goes on (AdvanceEpic). A strand with an open PR stays (A595). Everything is
 * read again under the locks. Answers whether it ended the strand.
 */
final class EndClosedThread
{
    use AsAction;

    public function handle(Actor $actor, AgentThread $thread): bool
    {
        return DB::transaction(function () use ($actor, $thread): bool {
            // the item before the runs and the strand, as every action of the flow locks them
            ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            [$runs, $locked] = AgentFlow::lockStrand($thread);
            $item = WorkItem::query()->with('state')->findOrFail($thread->work_item_id);

            if (! in_array($locked->status, [AgentThread::OPEN, AgentThread::PAUSED], true)
                || ($item->archived_at === null && ! $item->state->category->isClosed()) || self::openPr($locked)) {
                return false;
            }

            foreach ($runs as $run) {
                CancelRun::stop($actor, $run);
            }
            $locked->forceFill(['status' => AgentThread::CLOSED, 'awaiting_pr_since' => null])->save();
            // a child of an epic ended: the epic goes on (WEBU-150)
            if ($locked->parent_thread_id !== null) {
                AdvanceAgentEpic::dispatch($locked->parent_thread_id)->afterCommit();
            }

            return true;
        }, 3);
    }

    /** Whether the PR of a strand is open: one no delivery said is merged or closed counts as open. */
    public static function openPr(AgentThread $thread): bool
    {
        return $thread->pr_number !== null && ! WorkItemLink::query()->where('repository_github_id', $thread->repository_github_id)
            ->where('number', $thread->pr_number)->whereIn('state', [WorkItemLink::MERGED, WorkItemLink::CLOSED])->exists();
    }
}
