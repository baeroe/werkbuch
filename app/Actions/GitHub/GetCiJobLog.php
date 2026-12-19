<?php

namespace App\Actions\GitHub;

use App\Access\Authorize;
use App\Domain\GitHub\CiJob;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Support\Actor;
use Closure;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A job of GitHub Actions in the repo of a project and the end of its log (WEBU-256): who sees the project reads it,
 * as the checks at an item, a run token too; werkbuch asks GitHub with a token of its own (`actions: read`), the
 * caller never holds one. The ID of a job is the one of its check run. The other CI actions (ListCiJobHistory,
 * RerunFailedJobs) take the repo, the token and the answers to GitHub's refusals from here.
 */
final class GetCiJobLog
{
    use AsAction;

    public const READ = ['actions' => 'read', 'metadata' => 'read'];

    /**
     * @return array{job: array<string, mixed>, log: array{text: string, truncated: bool, bytes: int}}
     *
     * @throws Problem 403, 404 (also without a repo), 503 `github_unavailable`
     */
    public function handle(Actor $actor, Project|string $project, string $job): array
    {
        $link = self::repository($actor, $project, 'view');
        $id = self::id($job);

        return self::github(function () use ($link, $id): array {
            $token = InstallationTokens::forLink($link, self::READ)['token'];
            $name = $link->repository->full_name;
            $job = CiJob::of(GitHubApi::job($token, $name, $id));

            return ['job' => $job, 'log' => GitHubApi::jobLog($token, $name, $id, CiJob::LOG_TAIL)];
        });
    }

    /**
     * The repo of the project, once the actor may do `$ability` with the project. Without one a read is 404 (no repo, no
     * jobs: a read answers no 409), a write 409 `no_repository`.
     *
     * @throws Problem 403, 404, 409 `no_repository`
     */
    public static function repository(Actor $actor, Project|string $project, string $ability, bool $write = false): ProjectRepository
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, $ability, $project);

        return ProjectRepository::query()->with('repository.installation.app')->where('project_id', $project->id)->first()
            ?? throw ($write ? Problem::conflict('no_repository', detail: __('problem.detail.ci_no_repository')) : Problem::notFound());
    }

    /**
     * A job or run ID at GitHub as the path has it: digits only, else 404.
     *
     * @throws Problem 404
     */
    public static function id(string $id): int
    {
        return preg_match('/'.CiJob::ID.'/', $id) === 1 ? (int) $id : throw Problem::notFound();
    }

    /**
     * Asks GitHub: a repo the app no longer reaches is 409 `repository_unavailable` for a write (`$refused` given) and
     * 503 `github_unavailable` with that sentence for a read, an ID GitHub does not know in the repo 404, any other
     * refusal (`$refused` names a 4xx, else 503) and no answer 503 `github_unavailable`.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  (Closure(GitHubUnavailable): Problem)|null  $refused
     * @return T
     *
     * @throws Problem
     */
    public static function github(Closure $call, ?Closure $refused = null): mixed
    {
        try {
            return $call();
        } catch (GitHubUnavailable $e) {
            throw match (true) {
                $e->reason === GitHubUnavailable::UNREACHABLE => $refused !== null ? Problem::conflict('repository_unavailable')
                    : Problem::unavailable('github_unavailable', __('problem.reason.repository_unavailable')),
                $e->status === 404 => Problem::notFound(),
                $refused !== null && $e->status !== null && $e->status >= 400 && $e->status < 500 => $refused($e),
                default => Problem::unavailable('github_unavailable'),
            };
        }
    }
}
