<?php

namespace App\Actions\Agents;

use App\Actions\Releases\PublishRelease;
use App\Domain\GitHub\CiState;
use App\Models\AgentProjectSettings;
use App\Models\AgentThread;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use Illuminate\Database\Eloquent\Builder;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The merge queue of a repo and base (WEBU-225): a project that merges only PRs up to date with their base (WEBU-211)
 * brings the base into one approved PR at a time and merges it, the others wait (MergeThread, `queued`). At its turn is
 * the strand whose commit of the base (`base_merge_sha`) still stands: open, on `review` with its bot, no run at its
 * code, its CI not red there. Without one it is the strand waiting longest (`merge_queued_at`) that is still approved at
 * its head, else whoever comes. Advancing decides the merge of the first waiting strand again (ApproveAndMerge); one
 * that cannot merge any more leaves the queue and the next one comes. Switched off, the queue dissolves at the next advance.
 * The release PR (WEBU-265, PublishRelease::holds) is outside the queue: its approval merges it, and it never holds a turn.
 */
final class AdvanceMergeQueue
{
    use AsAction;

    /**
     * Decides the merge of the next waiting strand in the queue of this strand when nobody is at the turn; answers that
     * strand. With the setting switched off the queue dissolves: every waiting strand is decided again and merges without it.
     */
    public function handle(Actor $actor, AgentThread $thread): ?AgentThread
    {
        if (! AgentProjectSettings::of($thread->project_id)->merge_up_to_date) {
            $decided = null;
            foreach (self::waiting($thread)->get() as $waiting) {
                AgentThread::query()->whereKey($waiting->id)->update(['merge_queued_at' => null]);
                if ($waiting->merge_sha === null && ApproveAndMerge::run($actor, $waiting)) {
                    $decided ??= $waiting;
                }
            }

            return $decided;
        }
        if (self::members($thread)->get()->contains(fn (AgentThread $other) => self::holds($other))) {
            return null;
        }

        foreach (self::waiting($thread)->get() as $next) {
            // its merge job is at it
            if ($next->merge_sha !== null) {
                return null;
            }
            if (ApproveAndMerge::run($actor, $next)) {
                return $next;
            }
            AgentThread::query()->whereKey($next->id)->whereNull('merge_sha')->update(['merge_queued_at' => null]);
        }

        return null;
    }

    /** The strand at the turn in the queue of this one, null when it is its own. */
    public static function ahead(AgentThread $thread): ?AgentThread
    {
        // the release PR merges when a person approves the release (WEBU-265), not at a turn
        if (self::holds($thread) || PublishRelease::holds($thread)) {
            return null;
        }

        $holder = self::members($thread)->whereKeyNot($thread->id)->get()->first(fn (AgentThread $other) => self::holds($other));
        $first = $holder ?? self::waiting($thread)->whereNotNull('review_sha')->whereColumn('review_sha', 'head_sha')->where('review_verdict', 'approve')->first();

        return $first === null || $first->id === $thread->id ? null : $first;
    }

    /** Whether a strand is at its turn: the commit of the base werkbuch made still stands and nothing took it out. */
    private static function holds(AgentThread $thread): bool
    {
        if ($thread->status !== AgentThread::OPEN || $thread->base_merge_sha === null || AgentFlow::coding($thread) || PublishRelease::holds($thread)
            || ! AgentFlow::onReview($thread, WorkItem::query()->findOrFail($thread->work_item_id))) {
            return false;
        }
        $link = AgentFlow::linkOf($thread);

        return $link === null || $link->head_sha !== $thread->base_merge_sha || ! in_array(AgentFlow::ci($link), [CiState::FAILURE, CiState::CANCELLED], true);
    }

    /** @return Builder<AgentThread> the open strands with a PR into the same base of the same repo */
    private static function members(AgentThread $thread): Builder
    {
        return AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('pr_number')
            ->where('repository_github_id', $thread->repository_github_id)->where('base_branch', $thread->base_branch);
    }

    /** @return Builder<AgentThread> the waiting strands of the queue, longest first */
    private static function waiting(AgentThread $thread): Builder
    {
        return self::members($thread)->whereNotNull('merge_queued_at')->orderBy('merge_queued_at')->orderBy('id');
    }
}
