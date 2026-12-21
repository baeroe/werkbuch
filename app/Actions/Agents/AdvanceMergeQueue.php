<?php

namespace App\Actions\Agents;

use App\Actions\Links\MergeDependabotPullRequests;
use App\Actions\Releases\PublishRelease;
use App\Domain\GitHub\CiState;
use App\Jobs\MergeDependabotPullRequestsJob;
use App\Models\AgentProjectSettings;
use App\Models\AgentThread;
use App\Models\DependabotPullRequest;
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
 * The Dependabot PRs of the repo share the queue (WEBU-295): one werkbuch brought the base into holds the turn while that
 * commit stands (MergeDependabotPullRequests::holder), and they wait while a strand is at the turn or waits for it (`turn`);
 * a queue that empties without a strand to decide lets the waiting Dependabot PRs of its repo go on.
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
        if (self::members($thread->repository_github_id, $thread->base_branch)->get()->contains(fn (AgentThread $other) => self::holds($other))
            || MergeDependabotPullRequests::holder($thread->repository_github_id, $thread->base_branch) !== null) {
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

        // no strand left for the turn: the Dependabot PRs that waited for them go on
        if (DependabotPullRequest::query()->where('repository_github_id', $thread->repository_github_id)->where('status', DependabotPullRequest::OPEN)->whereNotNull('merge_queued_at')->exists()) {
            MergeDependabotPullRequestsJob::dispatch((int) $thread->repository_github_id);
        }

        return null;
    }

    /** The number of the PR at the turn in the queue of this strand, a strand's or Dependabot's; null when it is its own. */
    public static function ahead(AgentThread $thread): ?int
    {
        // the release PR merges when a person approves the release (WEBU-265), not at a turn
        if (self::holds($thread) || PublishRelease::holds($thread)) {
            return null;
        }

        $holder = self::members($thread->repository_github_id, $thread->base_branch)->whereKeyNot($thread->id)->get()->first(fn (AgentThread $other) => self::holds($other));
        if ($holder !== null) {
            return $holder->pr_number;
        }
        $dependabot = MergeDependabotPullRequests::holder($thread->repository_github_id, $thread->base_branch);
        $first = $dependabot === null ? self::approved($thread->repository_github_id, $thread->base_branch)->first() : null;

        return $dependabot ?? ($first === null || $first->id === $thread->id ? null : $first->pr_number);
    }

    /**
     * The strand a Dependabot PR of this repo and base waits for (WEBU-295): the one at the turn, else the approved one
     * waiting longest; null when there is none or the project merges PRs that are behind.
     */
    public static function turn(string $projectId, int $repositoryGithubId, string $base): ?AgentThread
    {
        if (! AgentProjectSettings::of($projectId)->merge_up_to_date) {
            return null;
        }

        return self::members($repositoryGithubId, $base)->get()->first(fn (AgentThread $thread) => self::holds($thread)) ?? self::approved($repositoryGithubId, $base)->first();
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

    /** @return Builder<AgentThread> the open strands with a PR into this base of this repo */
    private static function members(?int $repositoryGithubId, ?string $base): Builder
    {
        return AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('pr_number')
            ->where('repository_github_id', $repositoryGithubId)->where('base_branch', $base);
    }

    /** @return Builder<AgentThread> the waiting strands of the queue of this strand, longest first */
    private static function waiting(AgentThread $thread): Builder
    {
        return self::members($thread->repository_github_id, $thread->base_branch)->whereNotNull('merge_queued_at')->orderBy('merge_queued_at')->orderBy('id');
    }

    /** @return Builder<AgentThread> the waiting strands still approved at their head, longest first */
    private static function approved(?int $repositoryGithubId, ?string $base): Builder
    {
        return self::members($repositoryGithubId, $base)->whereNotNull('merge_queued_at')->whereNotNull('review_sha')->whereColumn('review_sha', 'head_sha')
            ->where('review_verdict', 'approve')->orderBy('merge_queued_at')->orderBy('id');
    }
}
