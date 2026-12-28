<?php

namespace App\Actions\Agents;

use App\Actions\GitHub\RerunFailedJobs;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\GitHub\CiState;
use App\Jobs\MergeDependabotPullRequestsJob;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\DependabotPullRequest;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemLinkCheck;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The CI of a head commit of the repo of a project changed (spec 7.2; a `check_run`, a `check_suite`, or two minutes
 * without any check): for every open PR at that commit,
 * - of an agent (a strand at that head commit): red makes a correction with the failed checks (once per commit, the
 *   agent reads their logs, A511; not while failed jobs it had started again are not through, WEBU-238; those move on
 *   here once no check of the commit waits, WEBU-293), green starts the review (not for a draft) and may merge (ApproveAndMerge), cancelled
 *   does nothing until someone starts the run again or pushes (WEBU-287);
 * - of a person: green and ready starts the review of the review agent, when the project reviews PRs of persons;
 * - of Dependabot, taken as an item (WEBU-215): green or red lets the repo merge its Dependabot PRs, never a review;
 *   cancelled waits.
 * Results of older commits count nothing. While a run of a strand that changes code waits or runs, red CI only leaves
 * its findings at the strand (A593, A607: its end looks again), and nothing at all while an epic still works through
 * its children (A594). Else the PR of an agent counts only while its item stands on `review` with the bot of an open
 * strand (Agenten 7.1); a move back to `review` looks again (`recheck`).
 */
final class HandleCheckResult
{
    use AsAction;

    public function handle(Actor $actor, int $repositoryGithubId, string $sha): string
    {
        $link = ProjectRepository::query()->with('project', 'repository')->whereHas('repository', fn ($query) => $query->where('github_id', $repositoryGithubId))->first();
        if ($link === null || $link->project->deleting_at !== null) {
            return 'ignored';
        }

        $links = WorkItemLink::query()->with('checks')->where('repository_github_id', $repositoryGithubId)->where('head_sha', $sha)
            ->where('state', WorkItemLink::OPEN)->orderBy('id')->get()->groupBy('number');
        $outcome = 'nothing';

        foreach ($links as $number => $ofPr) {
            /** @var WorkItemLink $first */
            $first = $ofPr->first();
            $ci = AgentFlow::ci($first);
            $pr = ['repository_github_id' => $repositoryGithubId, 'repository' => $first->repository, 'number' => (int) $number, 'head_sha' => $sha, 'base_branch' => $first->base_branch];
            $thread = AgentThread::query()->where('repository_github_id', $repositoryGithubId)->where('pr_number', $number)
                ->whereIn('status', [AgentThread::OPEN, AgentThread::PAUSED])->first();

            if ($thread !== null) {
                // the CI jobs the agent had started again move on once nothing of the commit waits, whichever look at its CI came last (WEBU-293)
                $restarted = $thread->ci_reruns !== null && collect($first->headChecks())->every(fn (WorkItemLinkCheck $check) => $check->status === 'completed')
                    && RerunFailedJobs::queued($link, $sha);
                if ($restarted) {
                    $thread->refresh();
                }
                $outcome = self::agent($actor, $link->project, $thread, $first, $ci, $pr, $restarted) ?? $outcome;

                continue;
            }

            // a Dependabot PR werkbuch took merges without an agent (WEBU-215): finished CI lets the repo look at its PRs
            if (DependabotPullRequest::query()->where('project_id', $link->project_id)->where('repository_github_id', $repositoryGithubId)->where('number', $number)->exists()) {
                if (in_array($ci, [CiState::SUCCESS, CiState::FAILURE], true)) {
                    MergeDependabotPullRequestsJob::dispatch($repositoryGithubId);
                    $outcome = 'dependabot';
                }

                continue;
            }

            if ($ci === 'success' && ! $first->draft && $first->thread_id === null && AgentProjectSettings::of($link->project_id)->review_person_prs) {
                $item = WorkItem::query()->whereKey($ofPr->pluck('work_item_id'))->orderBy('id')->first();
                $outcome = StartReview::run($actor, $link->project, $pr, null, $item) === null ? $outcome : 'review';
            }
        }

        return $outcome;
    }

    /**
     * The item of a strand came (back) to `review`, or a run of it ended (Agenten 7.1): CI and verdict of the head are
     * looked at again. Unless the strand still holds the approve of its head, the reviews of that head and the
     * corrections at it that ended count no more (`superseded`): without a new commit the same head is reviewed again,
     * with the comments since, and a second finding makes a correction the brake counts. Null when the item is not on
     * `review` with the bot, the strand has no PR or a reported commit is on its way.
     */
    public static function recheck(Actor $actor, AgentThread $thread): ?string
    {
        $head = DB::transaction(function () use ($thread): ?string {
            // item → runs → strand (A592)
            $item = ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            [, $locked] = AgentFlow::lockStrand($thread);
            // a commit a run reported is on its way to the PR (A610): its webhook looks at the new head
            if ($locked->head_sha === null || $locked->repository_github_id === null || $locked->pushed_sha !== null || ! AgentFlow::onReview($locked, $item)) {
                return null;
            }

            if ($locked->review_sha !== $locked->head_sha || $locked->review_verdict !== 'approve') {
                AgentRun::query()->where('thread_id', $locked->id)->where('head_sha', $locked->head_sha)
                    ->whereIn('status', [RunStatus::Succeeded->value, RunStatus::Failed->value, RunStatus::TimedOut->value, RunStatus::Lost->value])->orderBy('id')->get()
                    ->filter(fn (AgentRun $run) => $run->type === RunType::Review || $run->wokeBy('pull_request', ...WakeAgent::SOURCES))
                    ->each(fn (AgentRun $run) => $run->forceFill(['flow' => $run->flow->withSuperseded()])->save());
            }

            return $locked->head_sha;
        }, 3);

        return $head === null ? null : self::run($actor, (int) $thread->repository_github_id, $head);
    }

    /**
     * @param  array{repository_github_id: int, repository: string, number: int, head_sha: string, base_branch: string}  $pr
     */
    private static function agent(Actor $actor, Project $project, AgentThread $thread, WorkItemLink $link, string $ci, array $pr, bool $restarted): ?string
    {
        // a run that changes code is at work (a push of it in between is no state to judge, A593), an epic is not
        // through its children (A594): its end looks again
        if ($thread->head_sha !== $pr['head_sha'] || $thread->status !== AgentThread::OPEN || AgentFlow::epicPending($thread)) {
            return null;
        }

        // while a run changes code only red CI counts, as findings that wait at the strand (A607); else only while the
        // item stands on `review` with the bot (Agenten 7.1), a move back looks again (recheck)
        $item = WorkItem::query()->findOrFail($thread->work_item_id);
        if (AgentFlow::coding($thread) ? $ci !== 'failure' : ! AgentFlow::onReview($thread, $item)) {
            return null;
        }

        if ($ci === 'failure') {
            // the agent had the failed jobs started again (WEBU-238): until that attempt is through, it decides
            if ($thread->rerunQueuedAt($pr['head_sha'])) {
                return null;
            }
            // only the newest attempt of each check: a job started again replaces its red one (WEBU-62, WEBU-332)
            $failed = collect($link->headChecks())->filter(fn (WorkItemLinkCheck $check) => $check->status === 'completed' && ! in_array($check->conclusion, CiState::PASSING, true));
            $findings = $failed->map(fn (WorkItemLinkCheck $check) => "- {$check->name}: {$check->conclusion}".($check->url === null ? '' : " ({$check->url})"))->implode("\n");

            // a restart the agent asked for that ended (GitHub refused it, WEBU-238) is news even with the same red jobs: no `checks`
            $checks = $restarted ? null : array_values($failed->map(fn (WorkItemLinkCheck $check) => $check->kind.':'.$check->check_run_id)->all());

            return WakeAgent::pullRequest($actor, $thread, 'ci', __('agents.findings.ci', ['sha' => substr($pr['head_sha'], 0, 7)], AgentFlow::locale())."\n\n".$findings, $pr['head_sha'], checks: $checks) === null ? null : 'correction';
        }

        if ($ci !== 'success' || $thread->pr_draft) {
            return null;
        }

        $review = StartReview::run($actor, $project, $pr, $thread, $item);

        return ApproveAndMerge::run($actor, $thread) ? 'merge' : ($review === null ? null : 'review');
    }
}
