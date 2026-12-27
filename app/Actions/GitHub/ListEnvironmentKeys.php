<?php

namespace App\Actions\GitHub;

use App\Domain\GitHub\RepoPermissions;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\InstallationTokens;
use App\Models\Project;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The names of the secrets and variables of a GitHub environment of the repo of a project (WEBU-327), so an agent can
 * show which keys a release needs are missing: who sees the project reads them, a run token too. werkbuch asks GitHub
 * with a token of its own (`environments: read`) and answers only names: that permission also reads the values of
 * variables, so no caller gets it. An installation that has not accepted it is 503 with a sentence that says so (a
 * `GET` answers no 409), before GitHub is asked; an environment GitHub does not know is 404.
 */
final class ListEnvironmentKeys
{
    use AsAction;

    public const READ = ['environments' => 'read', 'metadata' => 'read'];

    /**
     * @return array{environment: string, secrets: list<string>, variables: list<string>}
     *
     * @throws Problem 403, 404 (also without a repo), 503 `github_unavailable`
     */
    public function handle(Actor $actor, Project|string $project, string $environment): array
    {
        $link = GetCiJobLog::repository($actor, $project, 'view');
        $installation = $link->repository->installation;
        // permissions werkbuch has not read yet count as missing: the detail says to accept and read again
        if (RepoPermissions::missing(self::READ, $installation->permissions ?? []) !== []) {
            throw Problem::unavailable('github_unavailable', __('problem.detail.github_environments_read_missing', ['account' => $installation->account_login]));
        }

        return ['environment' => $environment, ...GetCiJobLog::github(fn (): array => GitHubApi::environmentKeys(
            InstallationTokens::forLink($link, self::READ)['token'], $link->repository->full_name, $environment,
        ))];
    }
}
