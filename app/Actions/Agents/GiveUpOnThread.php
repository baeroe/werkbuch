<?php

namespace App\Actions\Agents;

use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Models\AgentThread;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A job of a strand gave up on GitHub (A601): the merge of a head (`merge`, `ci` when GitHub never had its CI green,
 * WEBU-184, `ci_failure` when it had it red, WEBU-190, `ci_cancelled` when it had it cancelled, WEBU-287) or making the draft PR of an epic ready (`ready`). What it noted goes (`merge_sha` of that head, `ready_requested_at`: a new head, or ReadyEpic, decides
 * again), and the strand holds for a person as after a failed run (spec Agenten 7.3): a comment, „Pending“, the
 * responsible person. Nothing at a strand that ended or decided otherwise meanwhile. Locks the item, the runs of the strand, then the strand.
 */
final class GiveUpOnThread
{
    use AsAction;

    public const WHAT = ['merge', 'ci', 'ci_failure', 'ci_cancelled', 'ready'];

    public function handle(Actor $actor, string $threadId, string $what, ?string $sha = null): string
    {
        $thread = AgentThread::query()->find($threadId);
        if ($thread === null) {
            return 'stale';
        }

        return DB::transaction(function () use ($actor, $thread, $what, $sha): string {
            $item = WorkItem::query()->findOrFail($thread->work_item_id);
            ItemLock::take($item);
            [, $locked] = AgentFlow::lockStrand($thread);

            $noted = $what === 'ready' ? $locked->ready_requested_at !== null : $locked->merge_sha !== null && $locked->merge_sha === $sha;
            if ($locked->status !== AgentThread::OPEN || ! $noted) {
                return 'stale';
            }

            $locked->forceFill($what === 'ready' ? ['ready_requested_at' => null] : ['merge_sha' => null])->save();
            PauseThread::run($actor, $locked, Pause::Person, __('agents.comment.gave_up.'.$what, ['pr' => '#'.$locked->pr_number, 'sha' => substr((string) $sha, 0, 7)], AgentFlow::locale()), cause: Hold::GitHub);

            return 'gave_up';
        }, 3);
    }
}
