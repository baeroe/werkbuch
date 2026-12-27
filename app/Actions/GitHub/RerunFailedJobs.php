<?php

namespace App\Actions\GitHub;

use App\Access\RunTokenGuard;
use App\Domain\GitHub\RepoPermissions;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\ManagerRounds;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

/**
 * Starts the failed jobs of a finished workflow run in the repo of a project again (WEBU-256): a new attempt of the run
 * at GitHub, with a token of werkbuch's own (`actions: write`), for who may change items of the project. An installation
 * that has not accepted `actions: write` is 409 `github_permission_missing` before GitHub is asked. The event
 * `github.ci_rerun` (subject the project) names the run and the items whose PR has its commit as head, so a nudge of a
 * ticket can be counted (`meta.item_ids`; a run token adds `meta.run_id` through the actor).
 * The token of a run that changes code may do it only for runs at the branch of its own strand in its repo (WEBU-238, else 403
 * `agent_forbidden`). Its strand keeps the run (`ci_reruns`, `attempt` the one werkbuch started, null while queued,
 * `from` the attempt it had then): one that has not finished yet is queued (`queued`) and werkbuch starts its failed
 * jobs once no check of the commit waits (`queued()`, through HandleCheckResult, WEBU-293); red CI at that commit wakes
 * the agent no more until the attempt werkbuch started finished, so neither the end of its session nor a check of the
 * old attempt does. Everyone else gets 409 `ci_run_not_finished` for such a run.
 */
final class RerunFailedJobs
{
    use AsAction;

    public const PERMISSIONS = ['actions' => 'write', 'metadata' => 'read'];

    /**
     * @return array{workflow_run_id: int, workflow_name: string|null, head_branch: string|null, head_sha: string, run_attempt: int, item_ids: list<string>, queued: bool}
     *
     * @throws Problem 403, 404, 409 `no_repository`, `repository_unavailable`, `github_permission_missing`,
     *                 `ci_run_not_finished`, `ci_rerun_refused`, 503 `github_unavailable`
     */
    public function handle(Actor $actor, Project|string $project, string $workflowRun): array
    {
        $link = GetCiJobLog::repository($actor, $project, 'rerunCi', true);
        $id = GetCiJobLog::id($workflowRun);
        $installation = $link->repository->installation;
        // permissions werkbuch has not read yet count as missing: the detail says to accept and read again
        if (RepoPermissions::missing(['actions' => 'write'], $installation->permissions ?? []) !== []) {
            throw Problem::conflict('github_permission_missing', detail: __('problem.detail.github_actions_write_missing', ['account' => $installation->account_login]));
        }

        $items = fn (string $sha): array => array_values(array_unique(WorkItemLink::query()->where('repository_github_id', $link->repository->github_id)->where('head_sha', $sha)->whereNotNull('work_item_id')
            ->orderBy('work_item_id')->pluck('work_item_id')->map(fn (mixed $id) => is_string($id) ? $id : '')->all()));

        $strand = self::strand($actor);
        [$run, $queued] = GetCiJobLog::github(function () use ($actor, $link, $id, $items, $strand): array {
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            $name = $link->repository->full_name;
            $run = GitHubApi::workflowRun($token, $name, $id);
            if ($strand !== null && ($strand->repository_github_id !== $link->repository->github_id || ($run['head_branch'] ?? null) !== $strand->branch)) {
                throw Problem::forbidden(__('problem.detail.ci_rerun_own_branch'), 'agent_forbidden');
            }
            if (($run['status'] ?? null) !== 'completed') {
                return $strand !== null ? [$run, true] : throw Problem::conflict('ci_run_not_finished');
            }
            ManagerRounds::brake($actor, $items(is_string($run['head_sha'] ?? null) ? $run['head_sha'] : ''));
            GitHubApi::rerunFailedJobs($token, $name, $id);

            return [$run, false];
        }, fn (GitHubUnavailable $e) => Problem::conflict('ci_rerun_refused', detail: __('problem.detail.ci_rerun_refused', ['status' => $e->status])));

        $sha = is_string($run['head_sha'] ?? null) ? $run['head_sha'] : '';
        $answer = [
            'workflow_run_id' => $id,
            'workflow_name' => is_string($run['name'] ?? null) ? $run['name'] : null,
            'head_branch' => is_string($run['head_branch'] ?? null) ? $run['head_branch'] : null,
            'head_sha' => $sha,
            // the attempt the restart makes
            'run_attempt' => (is_int($run['run_attempt'] ?? null) ? $run['run_attempt'] : 1) + 1,
            'item_ids' => $items($sha),
            'queued' => $queued,
        ];

        DB::transaction(function () use ($actor, $link, $answer, $strand, $sha, $id) {
            if ($strand !== null) {
                $locked = AgentThread::query()->lockForUpdate()->findOrFail($strand->id);
                // what an earlier commit asked for no longer counts
                $kept = array_filter($locked->ci_reruns ?? [], fn (array $entry) => $entry['sha'] === $sha && $entry['run'] !== $id);
                $locked->forceFill(['ci_reruns' => [...array_values($kept), ['sha' => $sha, 'run' => $id, 'attempt' => $answer['queued'] ? null : $answer['run_attempt'], 'from' => $answer['run_attempt'] - 1]]])->save();
            }
            EventRecorder::record(EventType::GitHubCiRerun, $actor, $link->project, $link->project, [], ['repository' => $link->repository->full_name, ...$answer]);
        });

        return $answer;
    }

    /**
     * No check of this commit of the repo of the project waits any more: of what agents asked for at the strands whose
     * head it is, a queued run that finished starts its failed jobs again (its `attempt` noted), one someone else
     * started meanwhile counts as started, an attempt started that finished leaves, one GitHub refuses leaves too
     * (reported), one of an earlier head leaves unasked; the rest stays. Answers whether one left: red CI of the commit
     * may then wake the agent.
     */
    public static function queued(ProjectRepository $link, string $sha): bool
    {
        $link->loadMissing('repository.installation.app');
        $left = false;

        foreach (AgentThread::query()->where('project_id', $link->project_id)->where('head_sha', $sha)->whereNotNull('ci_reruns')->orderBy('id')->get() as $thread) {
            $now = [];
            foreach ($thread->ci_reruns ?? [] as $entry) {
                // a commit the strand has left is no longer its CI: dropped without asking GitHub
                $now[$entry['run']] = $entry['sha'] === $sha ? self::advance($link, $entry) : null;
                $left = $left || $now[$entry['run']] === null;
            }

            DB::transaction(function () use ($thread, $now) {
                $locked = AgentThread::query()->lockForUpdate()->whereKey($thread->id)->firstOrFail();
                // an entry the agent added meanwhile stays as it is
                $entries = array_values(array_filter(array_map(fn (array $entry) => array_key_exists($entry['run'], $now) ? $now[$entry['run']] : $entry, $locked->ci_reruns ?? [])));
                $locked->forceFill(['ci_reruns' => $entries === [] ? null : $entries])->save();
            });
        }

        return $left;
    }

    /**
     * An entry of `ci_reruns` after a look at its run: started (with the attempt), as it was, or null when it is through.
     *
     * @param  array{sha: string, run: int, attempt: int|null, from?: int}  $entry
     * @return array{sha: string, run: int, attempt: int|null, from?: int}|null
     */
    private static function advance(ProjectRepository $link, array $entry): ?array
    {
        try {
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            $run = GitHubApi::workflowRun($token, $link->repository->full_name, $entry['run']);
            $attempt = is_int($run['run_attempt'] ?? null) ? $run['run_attempt'] : 1;
            // someone else (a round of the manager, a person at GitHub) started it meanwhile: that attempt counts (WEBU-293;
            // an entry queued before has no `from`)
            if ($entry['attempt'] === null && $attempt > ($entry['from'] ?? $attempt)) {
                $entry = [...$entry, 'attempt' => $attempt];
            }
            if (($run['status'] ?? null) !== 'completed') {
                return $entry;
            }
            if ($entry['attempt'] !== null) {
                return $attempt >= $entry['attempt'] ? null : $entry;
            }
            GitHubApi::rerunFailedJobs($token, $link->repository->full_name, $entry['run']);

            return [...$entry, 'attempt' => $attempt + 1];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * The strand of the token of a run that changes code, null for anyone else (people, other tokens, a round of the
     * manager); the token of any other run (a review, an answer) is 403.
     *
     * @throws Problem
     */
    private static function strand(Actor $actor): ?AgentThread
    {
        if (! RunTokenGuard::isRunToken($actor) || RunTokenGuard::isRound($actor)) {
            return null;
        }
        $run = AgentRun::query()->find($actor->token?->agent_run_id);
        $thread = $run === null || $run->light || $run->thread_id === null ? null : AgentThread::query()->find($run->thread_id);

        return $thread?->branch !== null ? $thread : throw Problem::forbidden(__('problem.detail.ci_rerun_own_branch'), 'agent_forbidden');
    }
}
