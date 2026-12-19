<?php

namespace App\Actions\GitHub;

use App\Domain\GitHub\CiJob;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\InstallationTokens;
use App\Models\Project;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The history of a job of GitHub Actions at its branch (WEBU-256): the job of the same name in the newest `RUNS` runs of
 * the same workflow at the same branch, every attempt a row, newest first. A test that fails and passes at the same
 * commit is flaky, one that fails at every commit since one is broken by it. Who sees the project reads it.
 */
final class ListCiJobHistory
{
    use AsAction;

    /** How many runs of the workflow it reads (one call to GitHub each). */
    public const RUNS = 10;

    /**
     * @return array{job: array<string, mixed>, history: list<array<string, mixed>>}
     *
     * @throws Problem 403, 404 (also without a repo), 503 `github_unavailable`
     */
    public function handle(Actor $actor, Project|string $project, string $job): array
    {
        $link = GetCiJobLog::repository($actor, $project, 'view');
        $id = GetCiJobLog::id($job);

        return GetCiJobLog::github(function () use ($link, $id): array {
            $token = InstallationTokens::forLink($link, GetCiJobLog::READ)['token'];
            $name = $link->repository->full_name;
            $job = CiJob::of(GitHubApi::job($token, $name, $id));
            $workflow = GitHubApi::workflowRun($token, $name, $job['workflow_run_id'])['workflow_id'] ?? null;
            if (! is_int($workflow) || $job['head_branch'] === null) {
                return ['job' => $job, 'history' => []];
            }

            $history = [];
            foreach (GitHubApi::workflowRunsAt($token, $name, $workflow, $job['head_branch'], self::RUNS) as $run) {
                $jobs = is_int($run['id'] ?? null) ? GitHubApi::runJobs($token, $name, $run['id']) : [];
                $same = array_filter(array_map(CiJob::of(...), $jobs), fn (array $of) => $of['name'] === $job['name']);
                usort($same, fn (array $a, array $b) => $b['run_attempt'] <=> $a['run_attempt']);
                array_push($history, ...array_map(fn (array $of) => [
                    'job_id' => $of['id'],
                    'workflow_run_id' => $of['workflow_run_id'],
                    'run_attempt' => $of['run_attempt'],
                    'head_sha' => $of['head_sha'],
                    'status' => $of['status'],
                    'conclusion' => $of['conclusion'],
                    'failed_steps' => $of['failed_steps'],
                    'started_at' => $of['started_at'],
                    'html_url' => $of['html_url'],
                ], $same));
            }

            return ['job' => $job, 'history' => $history];
        });
    }
}
