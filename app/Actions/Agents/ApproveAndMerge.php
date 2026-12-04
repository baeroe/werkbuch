<?php

namespace App\Actions\Agents;

use App\Jobs\MergeAgentPullRequest;
use App\Models\AgentThread;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Decides the merge of the PR of a strand (spec 7.2): its item on `review` with the bot of an open strand (Agenten 7.1,
 * AgentFlow::onReview, under the lock of the item), an approve of the review and a green CI on the same head commit,
 * a PR that is open and no draft; no run of the strand that changes code at work (a conflict included, A593), an epic
 * through its children (A594), no guard against an unauthorized merge in the project (spec 11.3). Under the lock of the strand, once per head commit (`merge_sha`): two who decide at
 * once (the end of the review, the last check) merge once (MergeDecisionRaceTest). The merge itself asks GitHub, in a job
 * after the commit (MergeThread). Answers whether it decided now.
 */
final class ApproveAndMerge
{
    use AsAction;

    public function handle(Actor $actor, AgentThread $thread): bool
    {
        return DB::transaction(function () use ($thread): bool {
            // the item before the strand (A592): a move of a person waits for the decision or the decision for the move
            $item = ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
            $link = AgentFlow::linkOf($locked);

            if (! AgentFlow::onReview($locked, $item) || $link === null || $locked->pr_draft || $link->state !== 'open'
                || $locked->head_sha === null || $locked->merge_sha === $locked->head_sha || $link->head_sha !== $locked->head_sha
                || $locked->review_sha !== $locked->head_sha || $locked->review_verdict !== 'approve' || AgentFlow::ci($link) !== 'success'
                || AgentFlow::coding($locked) || AgentFlow::epicPending($locked) || AgentFlow::guarded($locked->project_id)) {
                return false;
            }

            $head = (string) $locked->head_sha;
            $locked->forceFill(['merge_sha' => $head])->save();
            MergeAgentPullRequest::dispatch($locked->id, $head)->afterCommit();

            return true;
        }, 3);
    }
}
