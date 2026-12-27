<?php

namespace App\Http\Controllers\Api;

use App\Actions\GitHub\GetCiJobLog;
use App\Actions\GitHub\ListCiJobHistory;
use App\Actions\GitHub\ListEnvironmentKeys;
use App\Actions\GitHub\RerunFailedJobs;
use App\Http\Api\Answer;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\OpenApi\GitHubSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The CI of the repo of a project at GitHub Actions (WEBU-256): the end of the log of a job, the history of a job at its
 * branch, starting failed jobs again, the names of the secrets and variables of an environment (WEBU-327). werkbuch
 * asks GitHub with the app; the caller holds no GitHub token. `{job}` and `{workflowRun}` are the IDs at GitHub.
 */
final class CiController extends Controller
{
    /**
     * Read the log of a CI job.
     *
     * The job with its failed steps and the end of its log (at most 16 000 bytes, from the start of a line).
     */
    #[Answer(200, GitHubSchemas::class, 'ciJobLog', 'The job and the end of its log.')]
    public function log(Request $request, Project $project, string $job): JsonResponse
    {
        return response()->json(['data' => GetCiJobLog::run(Actor::fromRequest($request), $project, $job)]);
    }

    /**
     * Read the history of a CI job.
     *
     * The job of the same name in the newest runs of its workflow at its branch, every attempt a row, newest first.
     */
    #[Answer(200, GitHubSchemas::class, 'ciJobHistory', 'The job and its history at its branch.')]
    public function history(Request $request, Project $project, string $job): JsonResponse
    {
        return response()->json(['data' => ListCiJobHistory::run(Actor::fromRequest($request), $project, $job)]);
    }

    /**
     * Start the failed jobs of a workflow run again.
     *
     * A new attempt of the finished run at GitHub; needs `actions: write` at the installation of the repo.
     */
    #[Answer(202, GitHubSchemas::class, 'ciRerun', 'GitHub starts the failed jobs again.')]
    public function rerun(Request $request, Project $project, string $workflowRun): JsonResponse
    {
        return response()->json(['data' => RerunFailedJobs::run(Actor::fromRequest($request), $project, $workflowRun)], 202);
    }

    /**
     * Read the names of the keys of an environment.
     *
     * The names of the secrets and variables of a GitHub environment of the repo, never a value; needs
     * `environments: read` at the installation of the repo.
     */
    #[Answer(200, GitHubSchemas::class, 'ciEnvironment', 'The names of the secrets and variables of the environment.')]
    public function environment(Request $request, Project $project, string $environment): JsonResponse
    {
        return response()->json(['data' => ListEnvironmentKeys::run(Actor::fromRequest($request), $project, $environment)]);
    }
}
