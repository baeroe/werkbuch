<?php

namespace App\Actions\Agents;

use App\Actions\Links\MergeDependabotPullRequests;
use App\Actions\Releases\PublishRelease;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Domain\GitHub\CiState;
use App\Domain\Workflow\StateCategory;
use App\Jobs\LoadPullRequestChecks;
use App\Models\AgentThread;
use App\Models\DependabotPullRequest;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Every minute (spec 7.2): a strand without an open PR whose item a person closed or archived ends (EndClosedThread, A804); an epic on its own branch with no child at work gets its PR or gets ready (AdvanceEpic, WEBU-71); a strand whose run ended two minutes ago with commits but without a PR never got one
 * (`unfinished`, spec Agenten 7.2), nor did a commit a run reported five minutes ago reach its PR (A610: committed, not pushed); for a PR whose head commit came two minutes ago without any check GitHub is asked for its check runs
 * (LoadPullRequestChecks, A591: only a commit GitHub has none for counts green), and again for one whose checks still
 * waited when GitHub was last asked, or ever since the head came when it never was (A608, WEBU-209, WEBU-210), with a pause that grows with the wait (WEBU-185); a merge queue nobody is
 * at the turn of lets its next strand come (AdvanceMergeQueue, WEBU-225), and a Dependabot PR that waited for the strands goes on once none is left (WEBU-295); a strand on `review` that
 * stayed quiet (not one waiting approved in a merge queue) is nudged once per head, then held for a person (`quiet`, WEBU-222), and so is a PR without a strand whose CI finished (`quietPullRequest`, WEBU-223). Looks back a day at most (a quiet strand however long), the oldest first. Answers how
 * many it handled.
 */
final class SweepAgentThreads
{
    use AsAction;

    public function handle(Actor $actor): int
    {
        $settled = now()->subMinutes(AgentFlow::SETTLE_MINUTES);
        $count = 0;

        // a strand without an open PR whose item a person closed or archived (WEBU-90, A804): it ends; also the ones of before
        foreach (AgentThread::query()->whereIn('status', [AgentThread::OPEN, AgentThread::PAUSED])
            ->whereExists(fn ($item) => $item->selectRaw('1')->from('work_items')->join('workflow_states', 'workflow_states.id', '=', 'work_items.state_id')
                ->whereColumn('work_items.id', 'agent_threads.work_item_id')
                ->where(fn ($closed) => $closed->whereNotNull('work_items.archived_at')->orWhereIn('workflow_states.category', [StateCategory::Completed->value, StateCategory::Canceled->value])))
            ->where(fn ($noPr) => $noPr->whereNull('pr_number')->orWhereExists(fn ($link) => $link->selectRaw('1')->from('work_item_links')
                ->whereColumn('work_item_links.repository_github_id', 'agent_threads.repository_github_id')->whereColumn('work_item_links.number', 'agent_threads.pr_number')
                ->whereIn('work_item_links.state', [WorkItemLink::MERGED, WorkItemLink::CLOSED])))
            ->orderBy('id')->limit(200)->get() as $thread) {
            $count += EndClosedThread::run($actor, $thread) ? 1 : 0;
        }

        foreach (AgentThread::query()->where('status', AgentThread::OPEN)->whereNull('pr_number')->where('awaiting_pr_since', '<=', $settled)
            ->orderBy('awaiting_pr_since')->orderBy('id')->limit(200)->get() as $thread) {
            $count += self::noPr($actor, $thread);
        }

        // a run reported a commit the PR never got (committed, not pushed, A610)
        foreach (AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('pushed_sha')->where('pushed_at', '<=', now()->subMinutes(self::PUSH_MINUTES))
            ->orderBy('pushed_at')->orderBy('id')->limit(200)->get() as $thread) {
            $count += self::noPush($actor, $thread);
        }

        // an epic on its own branch with no child at work: its PR, or ready (WEBU-71)
        foreach (AgentThread::query()->where('status', AgentThread::OPEN)->where('per_child', true)->whereNull('ready_requested_at')
            ->whereIn('project_id', Project::query()->whereNull('deleting_at')->select('id'))
            ->whereNotExists(fn ($child) => $child->selectRaw('1')->from('agent_threads as children')->whereColumn('children.parent_thread_id', 'agent_threads.id')
                ->where('children.status', AgentThread::OPEN))
            ->orderBy('id')->limit(200)->pluck('id') as $epic) {
            $count += in_array(AdvanceEpic::run($actor, $epic), ['stale', 'waiting'], true) ? 0 : 1;
        }

        // a head without any check: GitHub is asked once more after it settled (A591), only that may count it green
        $quiet = WorkItemLink::query()->selectRaw('repository_github_id, head_sha, min(head_seen_at) as seen')->where('state', WorkItemLink::OPEN)->where('draft', false)
            ->whereBetween('head_seen_at', [now()->subDay(), $settled])
            ->where(fn ($unasked) => $unasked->whereNull('checks_loaded_at')->orWhereColumn('checks_loaded_sha', '!=', 'head_sha')
                ->orWhereRaw('checks_loaded_at < head_seen_at + interval '.AgentFlow::SETTLE_MINUTES.' minute'))
            ->whereNotExists(fn ($checks) => $checks->selectRaw('1')->from('work_item_link_checks')->whereColumn('work_item_link_checks.work_item_link_id', 'work_item_links.id')
                ->whereColumn('work_item_link_checks.head_sha', 'work_item_links.head_sha'))
            ->groupBy('repository_github_id', 'head_sha')->orderBy('seen')->limit(200)->get();
        foreach ($quiet as $link) {
            LoadPullRequestChecks::dispatch((int) $link->repository_github_id, (string) $link->head_sha);
            $count++;
        }

        // a check that waits: no delivery says when a workflow run or a commit status ends (A608), and the one of a check run
        // may get lost (WEBU-209); asked again after as long as the head had waited when GitHub was last asked, two minutes at
        // least and WAIT_MINUTES at most (WEBU-185), for a day after the head came; a head never asked counts as asked when it came (WEBU-210)
        $loaded = 'if(checks_loaded_sha = head_sha, checks_loaded_at, head_seen_at)';
        $waiting = WorkItemLink::query()->selectRaw("repository_github_id, head_sha, min({$loaded}) as loaded")->where('state', WorkItemLink::OPEN)->where('draft', false)
            ->where('head_seen_at', '>=', now()->subDay())
            ->whereRaw("timestampdiff(second, {$loaded}, ?) >= least(greatest(timestampdiff(second, head_seen_at, {$loaded}), ?), ?)",
                [now(), AgentFlow::SETTLE_MINUTES * 60, self::WAIT_MINUTES * 60])
            ->whereExists(fn ($checks) => $checks->selectRaw('1')->from('work_item_link_checks')->whereColumn('work_item_link_checks.work_item_link_id', 'work_item_links.id')
                ->whereColumn('work_item_link_checks.head_sha', 'work_item_links.head_sha')->where('work_item_link_checks.status', '!=', 'completed'))
            ->groupBy('repository_github_id', 'head_sha')->orderBy('loaded')->limit(200)->get();
        foreach ($waiting as $link) {
            LoadPullRequestChecks::dispatch((int) $link->repository_github_id, (string) $link->head_sha);
            $count++;
        }

        // a merge queue whose strand at the turn left it without a word (a red CI, a person took it): the next one comes (WEBU-225)
        foreach (AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('merge_queued_at')
            ->whereNotIn('project_id', ProjectRepository::query()->whereNotNull('guard_detected_at')->select('project_id'))
            ->orderBy('merge_queued_at')->orderBy('id')->limit(200)->get()->unique(fn (AgentThread $thread) => $thread->repository_github_id.' '.$thread->base_branch) as $thread) {
            $count += AdvanceMergeQueue::run($actor, $thread) === null ? 0 : 1;
        }

        // a Dependabot PR that waited for the agents of its repo: once no strand is at the turn or waits for it, its queue goes on (WEBU-295)
        foreach (DependabotPullRequest::query()->whereNotNull('merge_queued_at')
            ->whereNotIn('project_id', ProjectRepository::query()->whereNotNull('guard_detected_at')->select('project_id'))
            ->orderBy('merge_queued_at')->orderBy('id')->limit(200)->get()->unique('repository_github_id') as $row) {
            $link = ProjectRepository::query()->where('project_id', $row->project_id)->first();
            if ($link !== null && AdvanceMergeQueue::turn($row->project_id, $row->repository_github_id, $link->base_branch) === null) {
                $count += MergeDependabotPullRequests::goOn($row->repository_github_id) ? 1 : 0;
            }
        }

        // a strand on `review` that stayed quiet: no run waits or runs, nothing of it moved, though werkbuch may be at its turn (WEBU-222)
        $quiet = now()->subMinutes(self::QUIET_MINUTES);
        foreach (AgentThread::query()->where('status', AgentThread::OPEN)->whereNotNull('pr_number')->whereNotNull('head_sha')->where('updated_at', '<=', $quiet)
            ->where('pr_draft', false)->whereNull('pushed_sha')->where(fn ($undecided) => $undecided->whereNull('merge_sha')->orWhereColumn('merge_sha', '!=', 'head_sha'))
            // an approved strand in a merge queue waits for its turn (WEBU-225)
            ->where(fn ($unqueued) => $unqueued->whereNull('merge_queued_at')->orWhereNull('review_sha')->orWhereColumn('review_sha', '!=', 'head_sha')->orWhere('review_verdict', '!=', 'approve'))
            ->whereIn('project_id', Project::query()->whereNull('deleting_at')->select('id'))
            ->whereNotIn('project_id', ProjectRepository::query()->whereNotNull('guard_detected_at')->select('project_id'))
            ->whereExists(fn ($item) => $item->selectRaw('1')->from('work_items')->whereColumn('work_items.id', 'agent_threads.work_item_id')
                ->whereColumn('work_items.assignee_id', 'agent_threads.bot_id')->where('work_items.updated_at', '<=', $quiet))
            ->whereNotExists(fn ($run) => $run->selectRaw('1')->from('agent_runs')->whereColumn('agent_runs.thread_id', 'agent_threads.id')
                ->where(fn ($busy) => $busy->whereIn('agent_runs.status', [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value])
                    ->orWhere('agent_runs.updated_at', '>', $quiet)))
            ->whereNotExists(fn ($check) => $check->selectRaw('1')->from('work_item_link_checks')
                ->join('work_item_links', 'work_item_links.id', '=', 'work_item_link_checks.work_item_link_id')
                ->whereColumn('work_item_links.repository_github_id', 'agent_threads.repository_github_id')->whereColumn('work_item_links.number', 'agent_threads.pr_number')
                ->where(fn ($moving) => $moving->where('work_item_link_checks.updated_at', '>', $quiet)
                    ->orWhere(fn ($waiting) => $waiting->whereColumn('work_item_link_checks.head_sha', 'work_item_links.head_sha')->where('work_item_link_checks.status', '!=', 'completed'))))
            ->orderBy('updated_at')->orderBy('id')->limit(200)->get() as $thread) {
            $count += self::quiet($actor, $thread);
        }

        // a PR without a strand whose CI finished while no delivery reached the flow (WEBU-223): its head is looked at once as that delivery would
        foreach (WorkItemLink::query()->with('checks')->where('state', WorkItemLink::OPEN)->where('draft', false)->whereBetween('head_seen_at', [now()->subDay(), $quiet])
            ->where(fn ($unnudged) => $unnudged->whereNull('nudged_sha')->orWhereColumn('nudged_sha', '!=', 'head_sha'))
            ->whereNotExists(fn ($thread) => $thread->selectRaw('1')->from('agent_threads')->whereColumn('agent_threads.repository_github_id', 'work_item_links.repository_github_id')
                ->whereColumn('agent_threads.pr_number', 'work_item_links.number')->whereIn('agent_threads.status', [AgentThread::OPEN, AgentThread::PAUSED]))
            // checks at the head, or GitHub had none once the head settled (AgentFlow::askedLate)
            ->where(fn ($judged) => $judged->whereExists(fn ($checks) => $checks->selectRaw('1')->from('work_item_link_checks')->whereColumn('work_item_link_checks.work_item_link_id', 'work_item_links.id')
                ->whereColumn('work_item_link_checks.head_sha', 'work_item_links.head_sha'))
                ->orWhere(fn ($asked) => $asked->whereColumn('checks_loaded_sha', 'head_sha')->whereRaw('checks_loaded_at >= head_seen_at + interval '.AgentFlow::SETTLE_MINUTES.' minute')))
            ->whereNotExists(fn ($check) => $check->selectRaw('1')->from('work_item_link_checks')->whereColumn('work_item_link_checks.work_item_link_id', 'work_item_links.id')
                ->where(fn ($moving) => $moving->where('work_item_link_checks.updated_at', '>', $quiet)
                    ->orWhere(fn ($waiting) => $waiting->whereColumn('work_item_link_checks.head_sha', 'work_item_links.head_sha')->where('work_item_link_checks.status', '!=', 'completed'))))
            ->orderBy('head_seen_at')->orderBy('id')->limit(200)->get()
            ->filter(fn (WorkItemLink $link) => in_array(AgentFlow::ci($link), [CiState::SUCCESS, CiState::FAILURE], true))
            ->unique(fn (WorkItemLink $link) => "{$link->repository_github_id}:{$link->head_sha}") as $link) {
            $count += self::quietPullRequest($actor, $link);
        }

        return $count;
    }

    /**
     * A PR without a strand whose CI finished and stayed quiet (WEBU-223): every open link at its head is marked, and the head
     * goes to HandleCheckResult as the delivery of its last check would (a review of a PR of a person, once per head; the
     * merge of the Dependabot PRs of the repo); the switches and the guard decide there. A nudge that starts something goes to the log.
     */
    public static function quietPullRequest(Actor $actor, WorkItemLink $link): int
    {
        WorkItemLink::query()->where('repository_github_id', $link->repository_github_id)->where('head_sha', $link->head_sha)->where('state', WorkItemLink::OPEN)
            ->toBase()->update(['nudged_sha' => $link->head_sha]);
        $outcome = HandleCheckResult::run($actor, $link->repository_github_id, $link->head_sha);
        if (in_array($outcome, ['nothing', 'ignored'], true)) {
            return 0;
        }

        Log::warning("PR {$link->number} ({$link->repository}): nudged at ".substr($link->head_sha, 0, 7)." ({$outcome}).");

        return 1;
    }

    /**
     * A strand on `review` that stayed quiet (WEBU-222): when its CI finished at its head, the first time it is looked at
     * again as the delivery of its last check would (HandleCheckResult: green starts the review, red the correction, an
     * approve the merge, each once per head); quiet again at the same head, it holds for a person with a comment. Not a
     * green, approved release PR (it waits for the approval of the release, WEBU-265), a draft, an epic at its children, a guarded project, a commit on its way, a merge decided. Read again under its lock;
     * every nudge and hold goes to the log.
     */
    public static function quiet(Actor $actor, AgentThread $thread): int
    {
        // most of them wait for a person or a blocker: no lock for those
        if (! AgentFlow::onReview($thread, WorkItem::query()->findOrFail($thread->work_item_id))) {
            return 0;
        }

        $step = DB::transaction(function () use ($actor, $thread): ?array {
            $item = ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
            [$runs, $locked] = AgentFlow::lockStrand($thread);
            $link = AgentFlow::linkOf($locked);
            if ($runs->isNotEmpty() || ! AgentFlow::onReview($locked, $item) || $link === null || $link->state !== WorkItemLink::OPEN || $link->head_sha !== $locked->head_sha
                || $locked->pr_draft || $locked->pushed_sha !== null || $locked->merge_sha === $locked->head_sha
                || ! in_array(AgentFlow::ci($link), [CiState::SUCCESS, CiState::FAILURE], true) || AgentFlow::epicPending($locked) || AgentFlow::guarded($locked->project_id)
                // a green, approved release PR is not stuck: it waits for the approval of the release (WEBU-265)
                || (AgentFlow::ci($link) === CiState::SUCCESS && $locked->review_sha === $locked->head_sha && $locked->review_verdict === 'approve' && PublishRelease::holds($locked))) {
                return null;
            }

            $head = (string) $locked->head_sha;
            $at = "Strand {$locked->id} ({$item->key}, PR {$locked->pr_number})";
            if ($locked->nudged_sha !== $head) {
                $locked->forceFill(['nudged_sha' => $head])->save();

                return [$at, $head, true];
            }

            PauseThread::run($actor, $locked, Pause::Person, __('agents.comment.stuck', ['sha' => substr($head, 0, 7)], AgentFlow::locale()), cause: Hold::Stuck);

            return [$at, $head, false];
        }, 3);
        if ($step === null) {
            return 0;
        }

        [$at, $head, $nudge] = $step;
        Log::warning($nudge ? "{$at}: nudged at ".substr($head, 0, 7).' ('.HandleCheckResult::run($actor, (int) $thread->repository_github_id, $head).').'
            : "{$at}: still quiet at ".substr($head, 0, 7).' after its nudge, held for a person.');

        return 1;
    }

    /** The longest pause before the sweep asks GitHub again for the checks of a head that still wait (WEBU-185). */
    public const WAIT_MINUTES = 15;

    /** How long a strand on `review` stays quiet before the sweep nudges it, and again before it goes to a person (WEBU-222). */
    public const QUIET_MINUTES = 10;

    /** How long a commit a run reported may take to reach the PR. */
    public const PUSH_MINUTES = 5;

    /** A commit a run reported that never reached the PR: the strand pauses for a person with a comment (spec Agenten 7.3); read again under its lock. */
    public static function noPush(Actor $actor, AgentThread $thread): int
    {
        return DB::transaction(function () use ($actor, $thread): int {
            $item = WorkItem::query()->findOrFail($thread->work_item_id);
            ItemLock::take($item);
            [, $locked] = AgentFlow::lockStrand($thread);
            if ($locked->pushed_sha === null || $locked->pushed_at === null || $locked->pushed_at->gt(now()->subMinutes(self::PUSH_MINUTES))) {
                return 0;
            }

            $sha = $locked->pushed_sha;
            $locked->forceFill(['pushed_sha' => null, 'pushed_at' => null])->save();
            PauseThread::run($actor, $locked, Pause::Person, __('agents.comment.no_push', ['sha' => substr($sha, 0, 7)], AgentFlow::locale()), cause: Hold::NoPush);

            return 1;
        }, 3);
    }

    /** A strand without a PR two minutes after its run reported commits (spec Agenten 7.2): `unfinished`; read again under its lock. */
    public static function noPr(Actor $actor, AgentThread $thread): int
    {
        return DB::transaction(function () use ($actor, $thread): int {
            $item = WorkItem::query()->findOrFail($thread->work_item_id);
            ItemLock::take($item);
            $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
            if ($locked->pr_number !== null || $locked->awaiting_pr_since === null) {
                return 0;
            }

            $locked->forceFill(['awaiting_pr_since' => null])->save();
            HandleRunResult::unfinished($actor, $locked, $item, 'no_pr');

            return 1;
        }, 3);
    }
}
