<?php

namespace App\Actions\Agents;

use App\Actions\Links\LoadChecks;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\GitHub\CiState;
use App\Domain\GitHub\RepoPermissions;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentProjectSettings;
use App\Models\AgentThread;
use App\Models\GitHubMerge;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use App\Support\OwnMerges;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * werkbuch merges the PR of a strand (spec 7.2), from the job of the decision (ApproveAndMerge), with a short token of
 * its own: GitHub is asked first whether the PR can be merged (`mergeable` is `null` while it computes: `pending`, the
 * job looks again), a conflict becomes a `conflict` run, the guard of the project or a CI that GitHub does not have
 * green (its check runs read again, A591) stops it; a CI GitHub still runs or has red while werkbuch keeps it green is
 * `ci_pending` or `ci_failure` and the job looks again (WEBU-184, WEBU-190). The merge goes at the head commit decided on (GitHub refuses
 * when the head moved); werkbuch notes it as its own before it asks (OwnMerges, so the push of the merge never wakes the
 * guard) and its commit after. Then the strand is merged (CompleteThread) and the branch goes. A merge GitHub refuses
 * otherwise (a ruleset that wants an approval) pauses the strand for a person (spec Agenten 7.3). A project that merges
 * only PRs up to date with their base (WEBU-211) has the base merged into the branch first: a merge commit waits for its CI
 * (`updated`) with the approve carried on to it, a conflict is a `conflict` run, none to merge goes on as before; only the
 * strand at the turn of the merge queue of its repo and base does so, the others wait (`queued`, AdvanceMergeQueue, WEBU-225). The PR of a child of an epic opened into
 * another base than the branch of the epic goes there before it merges (WEBU-71). When the answer to a merge got lost, the
 * next attempt finds the PR merged at that head and finishes (A600). Right before the merge, under the locks of item and
 * strand, the item must still stand on `review` with the bot of an open strand (Agenten 7.1), an epic without an open
 * child (Agenten 8), else it is `held`; the same look comes before the base goes into the branch. No HTTP
 * under a lock.
 */
final class MergeThread
{
    use AsAction;

    public const PERMISSIONS = ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'actions' => 'read', 'statuses' => 'read'];

    /**
     * @throws GitHubUnavailable when GitHub does not answer (the job tries again)
     */
    public function handle(Actor $actor, string $threadId, string $sha): string
    {
        $thread = AgentThread::query()->find($threadId);
        $link = $thread === null ? null : ProjectRepository::query()->with('repository.installation.app')->where('project_id', $thread->project_id)->first();

        // a strand merged meanwhile at this head (GitHub told of the merge before its answer came) still settles it
        $settles = $thread !== null && $thread->status === AgentThread::MERGED && $thread->merge_sha === $sha;
        if ($thread === null || $link === null || ($thread->status !== AgentThread::OPEN && ! $settles) || $thread->merge_sha !== $sha || $thread->pr_number === null) {
            return 'stale';
        }

        // the guard against an unauthorized merge holds the project: nothing merges (spec 11.3)
        if ($link->guarded() && ! $settles) {
            self::forget($thread, $sha);

            return 'guarded';
        }

        // a PR that changes workflow files merges only with `workflows: write` (WEBU-142), asked when the installation has it
        $token = InstallationTokens::forLink($link, [...self::PERMISSIONS, ...($link->repository->installation->grantsWorkflows() ? RepoPermissions::WORKFLOWS : [])])['token'];
        $repository = $link->repository->full_name;
        $pr = GitHubApi::pullRequest($token, $repository, $thread->pr_number);
        $head = is_array($pr['head'] ?? null) ? ($pr['head']['sha'] ?? null) : null;

        // the answer to a merge of this head got lost (A600): GitHub has it merged, werkbuch finishes what it began
        if (($pr['merged'] ?? false) === true && $head === $sha) {
            return self::finish($actor, $thread, $link, $token, is_string($pr['merge_commit_sha'] ?? null) ? $pr['merge_commit_sha'] : null);
        }

        if ($settles || ($pr['state'] ?? null) !== 'open' || $head !== $sha) {
            self::forget($thread, $sha);

            return 'moved';
        }

        // a child of an epic merges only into the branch of the epic (WEBU-71): a PR opened into another base goes there
        // first, and the job looks again once GitHub computed it anew
        $base = is_array($pr['base'] ?? null) ? ($pr['base']['ref'] ?? null) : null;
        if ($thread->parent_thread_id !== null && is_string($base) && $base !== $thread->base_branch) {
            GitHubApi::retarget($token, $repository, (int) $thread->pr_number, (string) $thread->base_branch);

            return 'pending';
        }

        if (! array_key_exists('mergeable', $pr) || $pr['mergeable'] === null) {
            return 'pending';
        }

        if (($pr['mergeable_state'] ?? null) === 'dirty') {
            return self::conflict($actor, $thread, $sha, $pr);
        }

        // the CI of the head as GitHub has it now, not only what reached werkbuch (A591): not green, no merge
        $ci = LoadChecks::run($actor, (int) $thread->repository_github_id, $sha, $token);
        // running or red at GitHub while werkbuch keeps it green: deciding again would only start this job anew (WEBU-184,
        // WEBU-190), the job looks again after a pause and gives up after its last attempt
        $kept = AgentFlow::linkOf($thread);
        if ($ci !== CiState::SUCCESS && $ci !== CiState::NONE && $kept !== null && AgentFlow::ci($kept) === CiState::SUCCESS) {
            return 'ci_'.$ci;
        }
        if ($ci !== CiState::SUCCESS && $ci !== CiState::NONE) {
            self::forget($thread, $sha);
            HandleCheckResult::run($actor, (int) $thread->repository_github_id, $sha);

            return 'ci';
        }

        // a PR behind its base merges only with the base in it and green CI there (WEBU-211): werkbuch merges the base into
        // the branch (GitHub does only without a conflict), the approve goes on to that commit, and its CI decides anew
        if (AgentProjectSettings::of($thread->project_id)->merge_up_to_date && is_string($base)) {
            // no commit into the branch for a merge that is held: the same look as right before the merge
            if (! DB::transaction(fn () => self::stands($thread, $sha), 3)) {
                return self::held($thread, $sha);
            }
            // one PR of a repo and base at a time (WEBU-225): the others wait for their turn, their decision kept in line
            $ahead = AdvanceMergeQueue::ahead($thread);
            if ($ahead !== null) {
                return self::queued($thread, $sha, $ahead, $base);
            }
            try {
                $updated = GitHubApi::mergeInto($token, $repository, (string) $thread->branch, $base);
            } catch (GitHubUnavailable $e) {
                if ($e->transient()) {
                    throw $e;
                }
                if ($e->status !== 409) {
                    return self::refused($actor, $thread, $sha, $e, __('agents.comment.base_merge_refused', ['pr' => '#'.$thread->pr_number, 'base' => $base, 'status' => (string) $e->status], AgentFlow::locale()));
                }

                return self::conflict($actor, $thread, $sha, $pr);
            }
            if ($updated !== null) {
                return self::updated($thread, $sha, $updated, $base);
            }
        }

        // the last look under the locks of item and strand (Agenten 7.1)
        $merge = DB::transaction(fn (): ?GitHubMerge => self::stands($thread, $sha) ? OwnMerges::expect($link->repository_id, (int) $thread->pr_number) : null, 3);
        if ($merge === null) {
            return self::held($thread, $sha);
        }

        try {
            $merged = GitHubApi::mergePullRequest($token, $repository, (int) $thread->pr_number, $sha, AgentProjectSettings::of($thread->project_id)->merge_method);
        } catch (GitHubUnavailable $e) {
            if ($e->transient()) {
                throw $e;
            }

            return self::refused($actor, $thread, $sha, $e);
        }

        DB::transaction(fn () => OwnMerges::merged($merge, $merged), 3);

        return self::finish($actor, $thread, $link, $token, null);
    }

    /** The PR is merged: a merge without its commit is settled from GitHub's word, the strand merged, the branch gone. */
    private static function finish(Actor $actor, AgentThread $thread, ProjectRepository $link, string $token, ?string $commit): string
    {
        DB::transaction(function () use ($actor, $thread, $link, $commit): void {
            if ($commit !== null) {
                OwnMerges::settle($link->repository_id, (int) $thread->pr_number, $commit);
            }
            CompleteThread::run($actor, $thread, 'merged');
        }, 3);

        try {
            GitHubApi::deleteBranch($token, $link->repository->full_name, (string) $thread->branch);
        } catch (GitHubUnavailable $e) {
            report(new RuntimeException("The branch of strand {$thread->id} could not be deleted after the merge.", 0, $e));
        }

        return 'merged';
    }

    /**
     * The base came into the branch (WEBU-211): the decision of the old head goes and the item says why the merge waits.
     * The approve holds the merge commit only when GitHub made it on the approved head: `/merges` takes the tip the branch
     * has, and a commit pushed since would else merge without a review.
     *
     * @param  array{sha: string, parent: string|null}  $merge
     */
    private static function updated(AgentThread $thread, string $sha, array $merge, string $base): string
    {
        $updated = $merge['sha'];
        DB::transaction(function () use ($thread, $sha, $merge, $updated): void {
            $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
            $approved = $merge['parent'] === $sha && $locked->review_sha === $sha && $locked->review_verdict === 'approve';
            $locked->forceFill(['merge_sha' => $locked->merge_sha === $sha ? null : $locked->merge_sha, 'review_sha' => $approved ? $updated : $locked->review_sha,
                'base_merge_sha' => $updated, 'merge_queued_at' => null])->save();
        }, 3);

        AgentFlow::comment(User::query()->findOrFail($thread->bot_id), WorkItem::query()->findOrFail($thread->work_item_id),
            __('agents.comment.base_merged', ['base' => $base, 'sha' => substr($updated, 0, 7)], AgentFlow::locale()));

        return 'updated';
    }

    /**
     * Whether the decision of this head still stands, under the locks of item and strand (Agenten 7.1): a person who
     * moved the item off `review` or took it holds the merge, and an epic merges only with no child open (spec Agenten
     * 8): a child opened after it got ready holds it. Takes the locks; runs in a transaction.
     */
    private static function stands(AgentThread $thread, string $sha): bool
    {
        $item = ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));
        $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);

        return $locked->merge_sha === $sha && AgentFlow::onReview($locked, $item) && ! ($locked->per_child && ! ReadyEpic::done($locked, $item));
    }

    /** The merge is held: the decision of this head is void, a move back decides again. */
    private static function held(AgentThread $thread, string $sha): string
    {
        self::forget($thread, $sha);

        return 'held';
    }

    /**
     * Another PR of the repo and base is at its turn (WEBU-225): the decision goes, the strand keeps its place in the
     * queue (or takes the last one) and the item says behind which PR it waits, once per place.
     */
    private static function queued(AgentThread $thread, string $sha, AgentThread $ahead, string $base): string
    {
        $lined = AgentThread::query()->whereKey($thread->id)->where('merge_sha', $sha)->whereNull('merge_queued_at')->update(['merge_queued_at' => now()]) === 1;
        self::forget($thread, $sha);
        if ($lined) {
            AgentFlow::comment(User::query()->findOrFail($thread->bot_id), WorkItem::query()->findOrFail($thread->work_item_id),
                __('agents.comment.merge_queued', ['base' => $base, 'pr' => '#'.$ahead->pr_number], AgentFlow::locale()));
        }

        return 'queued';
    }

    /**
     * The PR conflicts with its base: the decision goes and a `conflict` run comes (before CI and review), with the base
     * GitHub compared it to (WEBU-225: a conflict at a new base counts anew).
     *
     * @param  array<string, mixed>  $pr
     */
    private static function conflict(Actor $actor, AgentThread $thread, string $sha, array $pr): string
    {
        self::forget($thread, $sha);
        WakeAgent::pullRequest($actor, $thread, 'conflict', __('agents.findings.conflict', [], AgentFlow::locale()), $sha, self::baseSha($pr));

        return 'conflict';
    }

    /**
     * The commit of the base GitHub compared a PR with, when it says.
     *
     * @param  array<string, mixed>  $pr
     */
    public static function baseSha(array $pr): ?string
    {
        $sha = is_array($pr['base'] ?? null) ? ($pr['base']['sha'] ?? null) : null;

        return is_string($sha) ? $sha : null;
    }

    /** The decision of a head commit is void: a new one may come. */
    private static function forget(AgentThread $thread, string $sha): void
    {
        AgentThread::query()->whereKey($thread->id)->where('merge_sha', $sha)->update(['merge_sha' => null]);
    }

    /** GitHub refused the merge: the head moved (409, a new head decides again), or it cannot merge (a comment, by default the one of the merge). */
    private static function refused(Actor $actor, AgentThread $thread, string $sha, GitHubUnavailable $e, ?string $said = null): string
    {
        self::forget($thread, $sha);
        if ($e->status === 409) {
            return 'moved';
        }

        // spec Agenten 7.3: `blocked`, to the responsible person of the bot, with the reason
        PauseThread::run($actor, $thread, Pause::Person, $said ?? __('agents.comment.merge_refused', ['status' => (string) $e->status], AgentFlow::locale()), cause: Hold::GitHub);

        return 'refused';
    }
}
