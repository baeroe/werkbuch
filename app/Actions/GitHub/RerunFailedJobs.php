<?php

namespace App\Actions\GitHub;

use App\Domain\GitHub\RepoPermissions;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\Project;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\ManagerRounds;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Starts the failed jobs of a finished workflow run in the repo of a project again (WEBU-256): a new attempt of the run
 * at GitHub, with a token of werkbuch's own (`actions: write`), for who may change items of the project. An installation
 * that has not accepted `actions: write` is 409 `github_permission_missing` before GitHub is asked. The event
 * `github.ci_rerun` (subject the project) names the run and the items whose PR has its commit as head, so a nudge of a
 * ticket can be counted (`meta.item_ids`; a run token adds `meta.run_id` through the actor).
 */
final class RerunFailedJobs
{
    use AsAction;

    public const PERMISSIONS = ['actions' => 'write', 'metadata' => 'read'];

    /**
     * @return array{workflow_run_id: int, workflow_name: string|null, head_branch: string|null, head_sha: string, run_attempt: int, item_ids: list<string>}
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

        $run = GetCiJobLog::github(function () use ($actor, $link, $id, $items): array {
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            $name = $link->repository->full_name;
            $run = GitHubApi::workflowRun($token, $name, $id);
            if (($run['status'] ?? null) !== 'completed') {
                throw Problem::conflict('ci_run_not_finished');
            }
            ManagerRounds::brake($actor, $items(is_string($run['head_sha'] ?? null) ? $run['head_sha'] : ''));
            GitHubApi::rerunFailedJobs($token, $name, $id);

            return $run;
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
        ];

        DB::transaction(fn () => EventRecorder::record(EventType::GitHubCiRerun, $actor, $link->project, $link->project, [], [
            'repository' => $link->repository->full_name, ...$answer,
        ]));

        return $answer;
    }
}
