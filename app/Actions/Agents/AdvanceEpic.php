<?php

namespace App\Actions\Agents;

use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentThread;
use App\Models\ProjectRepository;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\Cache;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * The technique of an epic on its own branch (WEBU-71, spec Agenten 8), after a strand of a child ended and every minute
 * (the sweep): its draft PR into the base of the project, once a child merged into the branch of the epic (GitHub takes
 * no PR without a difference); werkbuch opens it with a token of its own (no HTTP under a lock). Then an epic that
 * waits on `review` gets ready (ReadyEpic); a ready one decides the merge it held again. Which child comes next the agent
 * decides. Answers what it did.
 */
final class AdvanceEpic
{
    use AsAction;

    public const PERMISSIONS = ['contents' => 'write', 'pull_requests' => 'write'];

    /** How long the sweep leaves a PR of the epic GitHub refused (422) without an open one of its branch. */
    public const RETRY_HOURS = 1;

    public function handle(Actor $actor, string $threadId): string
    {
        $thread = AgentThread::query()->find($threadId);
        if ($thread === null || ! $thread->per_child || $thread->status !== AgentThread::OPEN) {
            return 'stale';
        }
        if ($thread->ready_requested_at !== null) {
            return ReadyEpic::decideAgain($actor, $thread) ?? 'stale';
        }

        if ($thread->pr_number === null && $thread->repository_github_id !== null
            && AgentThread::query()->where('parent_thread_id', $thread->id)->where('status', AgentThread::MERGED)->whereNotNull('pr_number')->exists()) {
            self::openPr($thread);
        }

        return ReadyEpic::run($actor, $thread);
    }

    /**
     * Opens the draft PR of the epic and notes it at the strand; the delivery `opened` that follows links it. A PR
     * GitHub refuses (422): an open PR of the branch (a person opened it) becomes the PR of the epic, else (no
     * difference, the branch merged into the base already) the sweep asks again only after `RETRY_HOURS`. GitHub
     * without an answer: the sweep tries again.
     */
    private static function openPr(AgentThread $thread): void
    {
        $link = ProjectRepository::query()->with('repository.installation.app')->where('project_id', $thread->project_id)->first();
        $epic = WorkItem::query()->find($thread->work_item_id);
        $refused = "epic-pr-refused:{$thread->id}";
        if ($link === null || $epic === null || Cache::has($refused)) {
            return;
        }

        try {
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            try {
                $pr = GitHubApi::createPullRequest($token, $link->repository->full_name, (string) $thread->branch, (string) $thread->base_branch,
                    "{$epic->key}: {$epic->title}", "Fixes {$epic->key}", true);
            } catch (GitHubUnavailable $e) {
                if ($e->status !== 422) {
                    throw $e;
                }
                $pr = ['number' => GitHubApi::openPullOf($token, $link->repository->full_name, (string) $thread->branch)];
                if ($pr['number'] === null) {
                    Cache::put($refused, true, now()->addHours(self::RETRY_HOURS));
                }
            }
        } catch (GitHubUnavailable $e) {
            report(new RuntimeException("The PR of the epic strand {$thread->id} could not be opened.", 0, $e));

            return;
        }

        if (is_int($pr['number'] ?? null)) {
            $head = is_array($pr['head'] ?? null) && is_string($pr['head']['sha'] ?? null) ? $pr['head']['sha'] : null;
            AgentThread::query()->whereKey($thread->id)->whereNull('pr_number')->update(['pr_number' => $pr['number'], 'pr_draft' => true, 'head_sha' => $head]);
        }
    }
}
