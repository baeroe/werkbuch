<?php

namespace App\Actions\Agents;

use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Workflow\StateCategory;
use App\Jobs\CheckPullRequestMergeability;
use App\Jobs\MarkPullRequestReady;
use App\Models\AgentThread;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * An epic is ready (spec Agenten 8, 6) once it stands on `review` with the bot of its strand and no child and no child
 * strand is open (`done`): werkbuch notes it (`ready_requested_at`: CI and review count from there, A594), asks GitHub
 * whether its PR still merges into the base (WEBU-183) and marks a draft PR ready; a PR the agent opened as no draft
 * has its CI looked at at once. Never with open children: the move waits on `review`, the last child that closes goes
 * on (FollowEvent). Without a repo, or with only children that needed no code (WEBU-94), the epic is done („Gemergt“).
 * A PR that a merged child awaits comes first (AdvanceEpic); without a PR and without one awaited the strand holds for
 * a person with a comment (spec Agenten 7.3). Not while a run at the epic is open: the end of its session looks again
 * (HandleRunResult). Answers what it did.
 */
final class ReadyEpic
{
    use AsAction;

    public function handle(Actor $actor, AgentThread $thread): string
    {
        $outcome = DB::transaction(function () use ($actor, $thread): string {
            $epic = ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            // the epic, the runs of the strand, then the strand (A592)
            [$runs, $locked] = AgentFlow::lockStrand($thread);

            if ($locked->ready_requested_at !== null || ! AgentFlow::onReview($locked, $epic) || ! self::done($locked, $epic) || $runs->isNotEmpty()) {
                return 'waiting';
            }

            // children on the branch of the epic that all needed no code (WEBU-94): the branch has no commit and
            // GitHub takes no PR without one; the epic is done as one without a repo
            if ($locked->repository_github_id === null || ($locked->pr_number === null && self::withoutCode($locked))) {
                CompleteThread::run($actor, $locked, 'merged');

                return 'done';
            }

            if ($locked->pr_number === null) {
                if (self::merged($locked)->whereNotNull('pr_number')->exists()) {
                    return 'waiting'; // AdvanceEpic opens it, then asks again
                }
                PauseThread::run($actor, $locked, Pause::Person, __('agents.comment.no_pr', [], AgentFlow::locale()), cause: Hold::NoPr);

                return 'no_pr';
            }

            $locked->forceFill(['ready_requested_at' => now()])->save();
            // pushes to the base went unchecked while the epic ran (CheckThreadMergeability, WEBU-71): a conflict now
            // wakes the agent, GitHub runs no CI for it (WEBU-183)
            CheckPullRequestMergeability::dispatch($locked->id)->afterCommit();
            if ($locked->pr_draft) {
                MarkPullRequestReady::dispatch($locked->id)->afterCommit();
            }

            return 'ready';
        }, 3);

        // a PR that is no draft has its CI already: it counts now
        $fresh = $thread->fresh();
        if ($outcome === 'ready' && $fresh !== null && ! $fresh->pr_draft && $fresh->repository_github_id !== null && $fresh->head_sha !== null) {
            HandleCheckResult::run($actor, $fresh->repository_github_id, $fresh->head_sha);
        }

        return $outcome;
    }

    /**
     * A ready epic whose last open child closed or left, or whose last child strand ended (WEBU-150): the merge
     * MergeThread held for it (an approve at the head, no `merge_sha`) is decided again. Null when there is none.
     */
    public static function decideAgain(Actor $actor, AgentThread $thread): ?string
    {
        $epic = WorkItem::query()->find($thread->work_item_id);
        $held = $thread->merge_sha === null && $thread->head_sha !== null
            && $thread->review_sha === $thread->head_sha && $thread->review_verdict === 'approve';

        return $held && $epic !== null && self::done($thread, $epic) ? HandleCheckResult::recheck($actor, $thread) : null;
    }

    /** Whether the children of an epic merged and none of them with a PR (all needed no code). */
    public static function withoutCode(AgentThread $thread): bool
    {
        return self::merged($thread)->exists() && ! self::merged($thread)->whereNotNull('pr_number')->exists();
    }

    /** @return Builder<AgentThread> */
    private static function merged(AgentThread $thread): Builder
    {
        return AgentThread::query()->where('parent_thread_id', $thread->id)->where('status', AgentThread::MERGED);
    }

    /**
     * The children of an epic that are open: not archived, neither Completed nor Canceled.
     *
     * @return Builder<WorkItem>
     */
    public static function openChildren(WorkItem $epic): Builder
    {
        return WorkItem::query()->where('parent_id', $epic->id)->whereNull('archived_at')
            ->whereHas('state', fn ($query) => $query->whereNotIn('category', [StateCategory::Completed->value, StateCategory::Canceled->value]));
    }

    /** Whether no child of the epic is open, nor a strand of one (a child closed while its PR is open still merges). */
    public static function done(AgentThread $thread, WorkItem $epic): bool
    {
        return ! self::openChildren($epic)->exists() && ! self::atWork($thread);
    }

    /** Whether a child of the epic is with an agent: its strand is open (queued, at work, in review). */
    public static function atWork(AgentThread $thread): bool
    {
        return AgentThread::query()->where('parent_thread_id', $thread->id)->where('status', AgentThread::OPEN)->exists();
    }
}
