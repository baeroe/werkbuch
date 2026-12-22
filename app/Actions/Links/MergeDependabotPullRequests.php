<?php

namespace App\Actions\Links;

use App\Access\Assignable;
use App\Actions\Agents\AdvanceMergeQueue;
use App\Actions\Agents\MergeThread;
use App\Actions\Comments\AddComment;
use App\Actions\GitHub\HandleGitHubDelivery;
use App\Actions\WorkItems\CreateWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\GitHub\CiState;
use App\Domain\GitHub\DependabotUpdates;
use App\Domain\GitHub\RepoPermissions;
use App\Domain\Workflow\AgentStep;
use App\Enums\Locale;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Jobs\MergeDependabotPullRequestsJob;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\DependabotPullRequest;
use App\Models\GitHubMerge;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\CatalogLock;
use App\Support\ItemLock;
use App\Support\OwnMerges;
use App\Support\ProjectLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Merges the Dependabot PRs of a repo (WEBU-215), one at a time, without an agent: with `merge_dependabot` on and no guard
 * holding the project, the open PR of the lowest number not left to a person goes first, its item open if it has one (it
 * gets one only when werkbuch holds it, WEBU-305).
 * It waits for green CI on its head (AgentFlow::ci). Its commits must name only patch and minor updates (DependabotUpdates).
 * A major one or none, red CI, a conflict or a merge GitHub refuses hand it over for that head only, to the manager when
 * there is one (handOver, WEBU-303, WEBU-304); a rebase of a major update with the same updates stays held without a new word.
 * A PR behind its base gets the base merged into its branch first, with `[dependabot skip]` so that Dependabot still rebases it,
 * and waits for the CI of that commit (`updated`, noted as `base_merge_sha`): only one PR of the repo at a time runs CI on the new base.
 * The agents of the repo share that queue (WEBU-295): while one of their strands into the same base is at the turn or
 * waits for it (AdvanceMergeQueue::turn), the PR waits (`queued`, `merge_queued_at`) and the strand is decided again; a
 * PR whose commit of the base still stands holds the turn for the agents (`holder`).
 * Then GitHub's own CI of the head decides (LoadChecks) and the merge goes at that head with the merge method of the project,
 * noted as werkbuch's own (OwnMerges, so the guard stays quiet); an item goes to the step `merged` and the next PR comes.
 * GitHub's own word of a PR whose delivery got lost (closed, or at another head) goes the way of that delivery, and a PR that
 * is no longer werkbuch's under the locks makes room: no lost delivery stops the queue.
 * Answers why it stopped: `off`, `guarded`, `idle` (no PR to merge), `waiting` (CI), `pending` (GitHub computes),
 * `queued` (an agent goes first), `updated` or `moved` (the CI of a new head decides). No HTTP under a lock.
 */
final class MergeDependabotPullRequests
{
    use AsAction;

    /**
     * @throws GitHubUnavailable when GitHub does not answer (the job tries again)
     */
    public function handle(Actor $actor, int $repositoryGithubId): string
    {
        $link = ProjectRepository::query()->with('project', 'repository.installation.app')->whereHas('repository', fn ($query) => $query->where('github_id', $repositoryGithubId))->first();
        if ($link === null || $link->project->archived_at !== null || $link->project->deleting_at !== null || ! AgentProjectSettings::of($link->project_id)->merge_dependabot) {
            return 'off';
        }
        if ($link->guarded()) {
            return 'guarded';
        }

        // one token for the run, asked only when a PR needs GitHub
        $token = null;
        $tokenOf = function () use (&$token, $link): string {
            return $token ??= InstallationTokens::forLink($link, [...MergeThread::PERMISSIONS, ...($link->repository->installation->grantsWorkflows() ? RepoPermissions::WORKFLOWS : [])])['token'];
        };
        while (($next = self::next($link, $repositoryGithubId)) !== null) {
            [$row, $pr] = $next;
            // a PR werkbuch merged, handed over, found closed or no longer werkbuch's makes room for the next one
            $outcome = self::one($actor, $link, $row, $pr, $tokenOf);
            if (! in_array($outcome, ['merged', 'held', 'closed', 'skipped'], true)) {
                return $outcome;
            }
            // a strand waiting for the turn comes first (WEBU-295)
            self::agentFirst($actor, $link, $repositoryGithubId);
        }

        return 'idle';
    }

    /**
     * The PR whose turn it is, with its link: open, its item (if any) open and not archived, not left to a person at its head.
     *
     * @return array{DependabotPullRequest, WorkItemLink}|null
     */
    private static function next(ProjectRepository $link, int $repositoryGithubId): ?array
    {
        $rows = DependabotPullRequest::query()->where('project_id', $link->project_id)->where('repository_github_id', $repositoryGithubId)
            ->where('status', DependabotPullRequest::OPEN)->orderBy('number')->get();

        foreach ($rows as $row) {
            $pr = self::linkOf($row)->first();
            if ($pr !== null && self::takes($row, $pr)) {
                return [$row, $pr];
            }
        }

        return null;
    }

    /**
     * The number of the Dependabot PR at the turn of the merge queue of this repo and base (WEBU-295): werkbuch brought
     * the base into it and no other head came since (TrackDependabotPullRequest), its CI at that commit not red or
     * cancelled; null without one.
     */
    public static function holder(?int $repositoryGithubId, ?string $base): ?int
    {
        $rows = DependabotPullRequest::query()->where('repository_github_id', $repositoryGithubId)->where('status', DependabotPullRequest::OPEN)
            ->whereNotNull('base_merge_sha')->orderBy('number')->get();
        foreach ($rows as $row) {
            $pr = self::linkOf($row)->where('base_branch', $base)->first();
            if ($pr !== null && self::takes($row, $pr) && ($pr->head_sha !== $row->base_merge_sha || ! in_array(AgentFlow::ci($pr), [CiState::FAILURE, CiState::CANCELLED], true))
                && AgentProjectSettings::of($row->project_id)->merge_dependabot) {
                return $row->number;
            }
        }

        return null;
    }

    /**
     * The Dependabot PRs of the repo that waited for the agents look again (WEBU-295): the mark goes, so one that went to a
     * person, was closed or is off meanwhile is woken once; one that must still wait marks itself again.
     */
    public static function goOn(int $repositoryGithubId): bool
    {
        $waited = DependabotPullRequest::query()->where('repository_github_id', $repositoryGithubId)->whereNotNull('merge_queued_at')->update(['merge_queued_at' => null]) > 0;
        if ($waited) {
            MergeDependabotPullRequestsJob::dispatch($repositoryGithubId);
        }

        return $waited;
    }

    /** A strand of the repo and base that waits for the turn is decided again (AdvanceMergeQueue::turn); one at the turn stays. */
    private static function agentFirst(Actor $actor, ProjectRepository $link, int $repositoryGithubId): void
    {
        $agent = AdvanceMergeQueue::turn($link->project_id, $repositoryGithubId, $link->base_branch);
        if ($agent !== null) {
            AdvanceMergeQueue::run($actor, $agent);
        }
    }

    /** @return Builder<WorkItemLink> the open link of the PR of the row */
    public static function linkOf(DependabotPullRequest $row): Builder
    {
        return WorkItemLink::query()->with('checks', 'workItem.state')->where('work_item_id', $row->work_item_id)
            ->where('repository_github_id', $row->repository_github_id)->where('number', $row->number)->where('state', WorkItemLink::OPEN);
    }

    /** Whether werkbuch takes the PR at its head: its item (if any) open and not archived, not left to a person there. */
    private static function takes(DependabotPullRequest $row, WorkItemLink $pr): bool
    {
        return self::open($pr->workItem) && ! $row->heldAt($pr->head_sha);
    }

    /** Whether the item of a PR leaves it to werkbuch: none, or one no person closed or archived. */
    private static function open(?WorkItem $item): bool
    {
        return $item === null || ($item->archived_at === null && ! $item->state->category->isClosed());
    }

    /** The locked item of the row, null for a PR werkbuch holds no item for. */
    private static function lockedItem(DependabotPullRequest $row): ?WorkItem
    {
        return $row->work_item_id === null ? null : ItemLock::take(WorkItem::query()->findOrFail($row->work_item_id));
    }

    /**
     * @param  callable(): string  $token
     */
    private static function one(Actor $actor, ProjectRepository $link, DependabotPullRequest $row, WorkItemLink $pr, callable $token): string
    {
        $sha = $pr->head_sha;
        $ci = AgentFlow::ci($pr);
        if ($ci !== CiState::SUCCESS && $ci !== CiState::FAILURE) {
            return 'waiting';
        }

        $repository = $link->repository->full_name;
        $own = DependabotUpdates::mergeMessage($link->base_branch, $pr->head_branch);
        $messages = array_column(GitHubApi::compare($token(), $repository, $link->base_branch, $sha), 'message');
        $refusal = DependabotUpdates::refusal($messages, $own);
        if ($refusal !== null) {
            return self::hold($row, $pr, $refusal, $sha, DependabotUpdates::fingerprint($messages, $own), DependabotUpdates::notes($messages, $own));
        }
        if ($ci === CiState::FAILURE) {
            return self::hold($row, $pr, 'ci', $sha);
        }

        $answer = GitHubApi::pullRequest($token(), $repository, $row->number);
        $head = is_array($answer['head'] ?? null) ? ($answer['head']['sha'] ?? null) : null;
        if (($answer['state'] ?? null) !== 'open' || $head !== $sha) {
            return self::told($actor, $row, $pr, $answer);
        }
        if (! array_key_exists('mergeable', $answer) || $answer['mergeable'] === null) {
            return 'pending';
        }
        if (($answer['mergeable_state'] ?? null) === 'dirty') {
            return self::hold($row, $pr, 'conflict', $sha);
        }

        // one PR of a repo and base at a time, the agents first (WEBU-295): a strand at the turn or waiting for it goes on
        if ($row->base_merge_sha !== $sha && AdvanceMergeQueue::turn($link->project_id, $pr->repository_github_id, $link->base_branch) !== null) {
            // noted first: a queue that empties meanwhile finds it waiting
            DependabotPullRequest::query()->whereKey($row->id)->whereNull('merge_queued_at')->update(['merge_queued_at' => now()]);
            self::agentFirst($actor, $link, $pr->repository_github_id);

            return 'queued';
        }
        DependabotPullRequest::query()->where('repository_github_id', $pr->repository_github_id)->whereNotNull('merge_queued_at')->update(['merge_queued_at' => null]);

        // behind its base: the base comes into the branch and its CI decides; Dependabot rebases over a commit with the skip mark
        try {
            $updated = GitHubApi::mergeInto($token(), $repository, $pr->head_branch, $link->base_branch, $own);
        } catch (GitHubUnavailable $e) {
            if ($e->transient()) {
                throw $e;
            }

            return self::hold($row, $pr, $e->status === 409 ? 'conflict' : 'refused', $sha);
        }
        if ($updated !== null) {
            DependabotPullRequest::query()->whereKey($row->id)->update(['base_merge_sha' => $updated['sha']]);

            return 'updated';
        }

        // the CI of the head as GitHub has it now, not only what reached werkbuch (A591)
        $ci = LoadChecks::run($actor, $pr->repository_github_id, $sha, $token());
        if ($ci === CiState::FAILURE) {
            return self::hold($row, $pr, 'ci', $sha);
        }
        // cancelled waits as running CI does (WEBU-287): someone starts it again or Dependabot pushes
        if ($ci === CiState::PENDING || $ci === CiState::CANCELLED) {
            return 'waiting';
        }

        $merge = DB::transaction(fn (): ?GitHubMerge => self::stands($row, $sha) ? OwnMerges::expect($link->repository_id, $row->number) : null, 3);
        if ($merge === null) {
            return 'skipped';
        }

        try {
            $merged = GitHubApi::mergePullRequest($token(), $repository, $row->number, $sha, AgentProjectSettings::of($link->project_id)->merge_method);
        } catch (GitHubUnavailable $e) {
            if ($e->transient()) {
                throw $e;
            }

            // 409: the head moved, GitHub says where to
            return $e->status === 409 ? self::told($actor, $row, $pr, GitHubApi::pullRequest($token(), $repository, $row->number)) : self::hold($row, $pr, 'refused', $sha);
        }

        DB::transaction(function () use ($merge, $merged, $row, $pr): void {
            OwnMerges::merged($merge, $merged);
            $item = self::lockedItem($row);
            DependabotPullRequest::query()->whereKey($row->id)->update(['status' => DependabotPullRequest::MERGED]);
            // a person who closed or archived the item since the last look decided
            if ($item !== null && self::open($item)) {
                self::moveToMerged($item, $pr);
            }
        }, 3);

        return 'merged';
    }

    /**
     * GitHub has the PR otherwise than werkbuch (its delivery got lost): its answer goes the way of a delivery, so a new head
     * is linked and its checks load, a closed PR ends its row. `closed` lets the next PR come, `moved` waits for the new head.
     *
     * @param  array<array-key, mixed>  $answer  the PR as `GET /pulls/{n}` answers it
     */
    private static function told(Actor $actor, DependabotPullRequest $row, WorkItemLink $pr, array $answer): string
    {
        HandleGitHubDelivery::pullRequest($actor, [
            'action' => ($answer['state'] ?? null) === 'open' ? 'synchronize' : 'closed', 'pull_request' => $answer,
            'repository' => ['id' => $pr->repository_github_id, 'full_name' => $pr->repository],
        ]);

        return DependabotPullRequest::query()->whereKey($row->id)->value('status') === DependabotPullRequest::OPEN ? 'moved' : 'closed';
    }

    /** Whether the PR is still werkbuch's to merge at this head, under the locks of its item (if any) and its row. */
    private static function stands(DependabotPullRequest $row, string $sha): bool
    {
        $item = self::lockedItem($row);
        $locked = DependabotPullRequest::query()->lockForUpdate()->findOrFail($row->id);

        return $locked->status === DependabotPullRequest::OPEN && ! $locked->heldAt($sha) && self::open($item);
    }

    /** The item goes to the step `merged`, as with every merged PR; a workflow without the step leaves the state. */
    private static function moveToMerged(WorkItem $item, WorkItemLink $pr): void
    {
        $state = Workflow::query()->find($item->project->workflow_id)?->agentState(AgentStep::Merged);
        if ($state !== null) {
            TrackDependabotPullRequest::move($item, $state, self::label($pr));
        }
    }

    /** The PR as a Markdown link. */
    private static function label(WorkItemLink $pr): string
    {
        return "[{$pr->repository}#{$pr->number}]({$pr->url})";
    }

    /**
     * werkbuch leaves the PR at this head to the manager or the lead of the project (handOver): a PR without an item gets
     * one now (WEBU-305: the default type, the title of the PR, by the default bot), and the item goes there with a
     * comment that names the reason and what the commits say they update (`$notes`, as code: no mention, no reference).
     * The same updates as held before (`$updates`, a rebase) only move the hold to the new head. A default type that
     * requires a value makes no item: the PR stays held without one.
     */
    private static function hold(DependabotPullRequest $row, WorkItemLink $pr, string $reason, string $sha, ?string $updates = null, string $notes = ''): string
    {
        DB::transaction(function () use ($row, $pr, $reason, $sha, $updates, $notes): void {
            $actor = Actor::automation(SyncPullRequest::REASON);
            // a new item: the organization and the project before the item and the row
            $project = null;
            if ($row->work_item_id === null) {
                CatalogLock::share();
                $project = ProjectLock::lock(Project::query()->findOrFail($row->project_id));
            }
            $item = self::lockedItem($row);
            $locked = DependabotPullRequest::query()->lockForUpdate()->findOrFail($row->id);
            if ($updates !== null && $locked->held_reason === $reason && $locked->held_updates === $updates) {
                $locked->forceFill(['held_sha' => $sha])->save();

                return;
            }
            $locked->forceFill(['held_reason' => $reason, 'held_sha' => $sha, 'held_at' => now(), 'held_updates' => $updates])->save();
            if ($project !== null) {
                $item = self::itemFor($actor, $project, $locked, $pr);
            }
            // a person who closed or archived the item since the last look decided already
            if ($item === null || ! self::open($item)) {
                return;
            }

            self::handOver($actor, $item, $reason);
            // a fence longer than every run of backticks in the notes
            preg_match_all('/`+/', $notes, $runs);
            $fence = str_repeat('`', max([3, ...array_map(fn (string $run) => strlen($run) + 1, $runs[0])]));
            AddComment::run($actor, $item, ['body' => __("github.dependabot.held.{$reason}", ['pr' => self::label($pr)], Locale::default()->value)
                .($notes === '' ? '' : "\n\n{$fence}text\n{$notes}\n{$fence}")]);
        }, 3);

        return 'held';
    }

    /**
     * The item of a held PR without one (WEBU-305): the default type, the title of the PR, by the default bot; the link of
     * the PR goes to it. Null for a default type that requires a value without a default: the PR stays held without an
     * item. Under the locks of the project and the row.
     */
    private static function itemFor(Actor $actor, Project $project, DependabotPullRequest $locked, WorkItemLink $pr): ?WorkItem
    {
        try {
            // a savepoint: a refused item leaves nothing behind
            return DB::transaction(function () use ($actor, $project, $locked, $pr): WorkItem {
                // no text to read: prepare() is cheap under the locks
                $prepared = CreateWorkItem::prepare($actor, ['project_id' => $project->id, 'title' => mb_substr(trim($pr->title), 0, 255) ?: "Dependabot #{$locked->number}"]);
                $item = CreateWorkItem::insert($actor, $project, $prepared);
                $locked->forceFill(['work_item_id' => $item->id])->save();
                SyncPullRequest::adopt($item, $project, $locked->repository_github_id, $locked->number);

                return ItemLock::take($item);
            });
        } catch (Problem|ValidationException $e) {
            report(new RuntimeException("The Dependabot PR #{$locked->number} of repo {$locked->repository_github_id} could not become an item.", 0, $e));

            return null;
        }
    }

    /**
     * The locked item of a held PR goes to the manager for a reason of `MANAGER_REASONS` (WEBU-303), if there is one who
     * may take work in the project and the assignment does not start his work there (a workflow without the step `ready`
     * would); else to the lead of the project.
     */
    public static function handOver(Actor $actor, WorkItem $item, string $reason): void
    {
        $manager = in_array($reason, DependabotPullRequest::MANAGER_REASONS, true) ? AgentConfig::manager()?->bot : null;
        $to = $manager !== null && Assignable::check($manager, $item->project) && ! AgentFlow::readyToBegin($item) ? $manager->id : $item->project->lead_id;
        try {
            if ($item->assignee_id !== $to) {
                UpdateWorkItem::apply($actor, $item, ['assignee_id' => $to]);
            }
        } catch (Problem|ValidationException $e) {
            // a lead who may not take the item (left the project, deactivated): it stays where it is, the comment still says why
            report(new RuntimeException("The item {$item->id} of a Dependabot PR could not go to the manager or the lead of its project.", 0, $e));
        }
    }
}
