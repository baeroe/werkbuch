<?php

namespace App\Actions\Agents;

use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentThread;
use App\Models\ProjectRepository;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Asks GitHub whether the PR of a strand still merges into its base (spec 7.1: after every push to the PR and to its
 * base branch; GitHub computes `mergeable` late: `pending`, the job looks again). A conflict (`dirty`) becomes a
 * `conflict` run before CI and review. Only reads GitHub; no HTTP under a lock.
 */
final class CheckThreadMergeability
{
    use AsAction;

    public const PERMISSIONS = ['pull_requests' => 'read'];

    /**
     * @throws GitHubUnavailable when GitHub does not answer (the job tries again)
     */
    public function handle(Actor $actor, string $threadId): string
    {
        $thread = AgentThread::query()->find($threadId);
        $link = $thread === null ? null : ProjectRepository::query()->with('repository.installation.app')->where('project_id', $thread->project_id)->first();
        // only an item on `review` with the bot of an open strand (Agenten 7.1; a move back looks again); an epic on its
        // own branch meets a new base only at its end (WEBU-71); an epic of rule A keeps its conflict runs
        if ($thread === null || $link === null || $thread->pr_number === null || ($thread->per_child && AgentFlow::epicPending($thread))
            || ! AgentFlow::onReview($thread, WorkItem::query()->findOrFail($thread->work_item_id))) {
            return 'stale';
        }

        $pr = GitHubApi::pullRequest(InstallationTokens::forLink($link, self::PERMISSIONS)['token'], $link->repository->full_name, $thread->pr_number);
        $head = is_array($pr['head'] ?? null) ? ($pr['head']['sha'] ?? null) : null;

        return match (true) {
            ($pr['state'] ?? null) !== 'open' || ! is_string($head) => 'closed',
            ($pr['mergeable'] ?? null) === null => 'pending',
            ($pr['mergeable_state'] ?? null) === 'dirty' => WakeAgent::pullRequest($actor, $thread, 'conflict', __('agents.findings.conflict', [], AgentFlow::locale()), $head) === null ? 'held' : 'conflict',
            default => 'clean',
        };
    }
}
