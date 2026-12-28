<?php

namespace App\OpenApi;

use App\Actions\GitHub\LinkRepository;
use App\Actions\GitHub\ListCiJobHistory;
use App\Actions\GitHub\StartManifest;
use App\Domain\GitHub\CiJob;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\ReleasePrepare;
use App\Domain\Releases\TagPatterns;

/**
 * The hand-written bodies and answers of the GitHub apps (one per GitHub account, A680) and the repo of a project (WEBU-24, spec 10.2, 10.3, 11.3):
 * plain JSON Schema (OpenAPI 3.1). Never a private key or a secret (A510). The bodies are open (`x-werkbuch-open`): the
 * actions pass over keys they do not know (K2).
 */
final class GitHubSchemas
{
    private const ULID = PathParameters::ULID;

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function object(string $description, array $properties, array $required = [], bool $open = false): array
    {
        return array_filter([
            'type' => 'object',
            'description' => $description,
            'x-werkbuch-open' => $open ?: null,
            'properties' => $properties,
            'required' => $required ?: null,
        ], fn (mixed $value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function data(array $schema): array
    {
        return self::object('', ['data' => $schema], ['data']);
    }

    /** @return array<string, mixed> */
    private static function time(bool $nullable = true): array
    {
        return ['type' => $nullable ? ['string', 'null'] : 'string', 'format' => 'date-time'];
    }

    /**
     * The repo of a project.
     *
     * @return array<string, mixed>
     */
    private static function link(): array
    {
        return self::object('The repo of a project (spec 10.3).', [
            'project_id' => ['type' => 'string', 'pattern' => self::ULID],
            'repository' => self::object('The repo at GitHub.', [
                'id' => ['type' => 'string', 'pattern' => self::ULID],
                'full_name' => ['type' => 'string', 'description' => '`owner/name`.'],
                'private' => ['type' => 'boolean'],
                'default_branch' => ['type' => 'string'],
                'html_url' => ['type' => 'string', 'format' => 'uri'],
                'removed_at' => [...self::time(), 'description' => 'When the installation stopped reaching it; then no run gets a token for it.'],
            ], ['id', 'full_name', 'private', 'default_branch', 'html_url', 'removed_at']),
            'base_branch' => ['type' => 'string', 'description' => 'What agents branch from and werkbuch merges into.'],
            'read_repositories' => ['type' => 'array', 'description' => 'Other repos of the same installation a run of the project may clone and read (never push), by name.', 'items' => self::object('A repo.', [
                'id' => ['type' => 'string', 'pattern' => self::ULID],
                'full_name' => ['type' => 'string'],
            ], ['id', 'full_name'])],
            'protected' => ['type' => ['boolean', 'null'], 'description' => 'Whether a ruleset keeps a direct push off the base branch (only a hint); `null`: GitHub did not say.'],
            'protected_checked_at' => self::time(),
            'guard' => ['anyOf' => [self::object('A push of the app of the repo to the base branch (or deleting it) no merge of werkbuch explains (spec 11.3): every strand of the project pauses until an admin of the project confirms.', [
                'detected_at' => self::time(false),
                'sha' => ['type' => 'string', 'description' => 'The commit of the push.'],
                'branch' => ['type' => 'string'],
                'runs' => ['type' => 'array', 'description' => 'The runs werkbuch takes for the push: the code runs that reported its commit, else the code runs of the project within the life of a token; empty when there was none.', 'items' => self::object('A run.', [
                    'run_id' => ['type' => 'string', 'pattern' => self::ULID],
                    'item_id' => ['type' => ['string', 'null']],
                    'bot_id' => ['type' => 'string', 'pattern' => self::ULID],
                ], ['run_id', 'item_id', 'bot_id'])],
            ], ['detected_at', 'sha', 'branch', 'runs']), ['type' => 'null']]],
            'release' => self::object('Release tickets (spec `2026-12-03-release-tickets-design.md`): the setting and what werkbuch last read.', [
                'mode' => ['type' => 'string', 'enum' => ReleaseMode::VALUES, 'description' => '`off` (the default), `tags` or `branches`.'],
                'tag_patterns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The tag patterns (the default ones when none were saved).'],
                'branch' => ['type' => ['string', 'null'], 'description' => 'The release branch of the mode `branches`.'],
                'prepare' => ['type' => 'string', 'enum' => ReleasePrepare::VALUES, 'description' => 'For `tags`: what comes before the tag an approval sets, nothing (`tag`) or a release PR (`pull_request`).'],
                'label_id' => ['type' => ['string', 'null'], 'description' => 'The label release tickets get; `null` after it was deleted until the setting is saved again.'],
                'released_sha' => ['type' => ['string', 'null'], 'description' => 'The last released commit; `null` until werkbuch read it.'],
                'released_name' => ['type' => ['string', 'null'], 'description' => 'Its tag, or the date of the branch release.'],
                'open_item_id' => ['type' => ['string', 'null'], 'description' => 'The open release ticket.'],
                'last_item_id' => ['type' => ['string', 'null'], 'description' => 'The release ticket closed last.'],
                'synced_at' => [...self::time(), 'description' => 'The last update that worked.'],
                'error' => ['type' => ['string', 'null'], 'description' => 'Why the last update failed; `null` when it worked.'],
            ], ['mode', 'tag_patterns', 'branch', 'prepare', 'label_id', 'released_sha', 'released_name', 'open_item_id', 'last_item_id', 'synced_at', 'error']),
            'updated_at' => self::time(),
        ], ['project_id', 'repository', 'base_branch', 'read_repositories', 'protected', 'protected_checked_at', 'guard', 'release', 'updated_at']);
    }

    /**
     * `GET /github`, `POST /github/sync`.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $installation = self::object('An installation of the app on its GitHub account.', [
            'id' => ['type' => 'string', 'pattern' => self::ULID],
            'installation_id' => ['type' => 'integer'],
            'account_login' => ['type' => 'string'],
            'account_type' => ['type' => 'string'],
            'repository_selection' => ['type' => 'string', 'description' => '`all` or `selected`.'],
            'suspended_at' => self::time(),
            'removed_at' => [...self::time(), 'description' => 'When it was uninstalled at GitHub.'],
            'missing_permissions' => ['type' => ['object', 'null'], 'additionalProperties' => ['type' => 'string'],
                'description' => 'The permissions of the manifest (permission → `read` or `write`) the owner has not accepted for it yet, e.g. `actions: write` for restarting CI jobs; `null` until werkbuch read them from GitHub.'],
        ], ['id', 'installation_id', 'account_login', 'account_type', 'repository_selection', 'suspended_at', 'removed_at', 'missing_permissions']);

        return self::data(self::object('The GitHub apps of the instance, one per GitHub account (spec 10.2); never a private key or webhook secret.', [
            'apps' => ['type' => 'array', 'description' => 'By the login of their account.', 'items' => self::object('An app from the manifest flow.', [
                'id' => ['type' => 'string', 'pattern' => self::ULID],
                'app_id' => ['type' => 'integer', 'description' => 'The ID of the app at GitHub.'],
                'slug' => ['type' => 'string'],
                'name' => ['type' => 'string'],
                'owner_login' => ['type' => 'string', 'description' => 'The GitHub account it belongs to (one app per account).'],
                'owner_type' => ['type' => 'string', 'description' => '`User` or `Organization`.'],
                'html_url' => ['type' => 'string', 'format' => 'uri'],
                'install_url' => ['type' => 'string', 'format' => 'uri', 'description' => 'Where to install it on more repos.'],
                'permissions' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Permission → `read` or `write`.'],
                'events' => ['type' => 'array', 'items' => ['type' => 'string']],
                'created_at' => self::time(),
                'installations' => ['type' => 'array', 'items' => $installation],
            ], ['id', 'app_id', 'slug', 'name', 'owner_login', 'owner_type', 'html_url', 'install_url', 'permissions', 'events', 'created_at', 'installations'])],
            'repositories' => ['type' => 'array', 'items' => self::object('A repo an installation reaches.', [
                'id' => ['type' => 'string', 'pattern' => self::ULID],
                'installation_id' => ['type' => 'string', 'pattern' => self::ULID, 'description' => 'The installation (of one app) that reaches it.'],
                'full_name' => ['type' => 'string'],
                'private' => ['type' => 'boolean'],
                'default_branch' => ['type' => 'string'],
                'html_url' => ['type' => 'string', 'format' => 'uri'],
                'removed_at' => self::time(),
                'taken' => ['type' => 'boolean', 'description' => 'Whether a project has it (also one the reader does not see).'],
                'project' => ['anyOf' => [self::object('The project that has it, if the reader sees it.', [
                    'id' => ['type' => 'string', 'pattern' => self::ULID],
                    'identifier' => ['type' => 'string'],
                    'name' => ['type' => 'string'],
                    'base_branch' => ['type' => 'string'],
                    'protected' => ['type' => ['boolean', 'null']],
                    'guarded' => ['type' => 'boolean', 'description' => 'Whether the guard against an unauthorized merge holds the project.'],
                ], ['id', 'identifier', 'name', 'base_branch', 'protected', 'guarded']), ['type' => 'null']]],
            ], ['id', 'installation_id', 'full_name', 'private', 'default_branch', 'html_url', 'removed_at', 'taken', 'project'])],
        ], ['apps', 'repositories']));
    }

    /**
     * `POST /github/manifest`.
     *
     * @return array<string, mixed>
     */
    public static function manifestBody(): array
    {
        return self::object('Org admins, only from the session; one app per GitHub account: an account that has one is 409 `github_connected`. Keys: `'.implode('`, `', StartManifest::FIELDS).'`; every error comes in one 422.', [
            'owner' => ['type' => 'string', 'description' => 'The login of the GitHub account the app belongs to (it names the app: `<login> werkbuch`).'],
            'owner_type' => ['type' => 'string', 'enum' => StartManifest::OWNER_TYPES, 'description' => '`User`: the own account of the person at GitHub; `Organization`: a GitHub organization.'],
        ], ['owner', 'owner_type'], true);
    }

    /**
     * The answer of `POST /github/manifest`.
     *
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        return self::data(self::object('What the browser posts to GitHub; the `state` is good for an hour and for this person once.', [
            'url' => ['type' => 'string', 'format' => 'uri', 'description' => 'The form action (with the state).'],
            'manifest' => ['type' => 'object', 'x-werkbuch-open' => true, 'description' => 'The manifest, as JSON in the form field `manifest`.'],
            'state' => ['type' => 'string'],
        ], ['url', 'manifest', 'state']));
    }

    /**
     * The answer of `DELETE /github/apps/{githubApp}`.
     *
     * @return array<string, mixed>
     */
    public static function disconnected(): array
    {
        return self::object('The app is disconnected.', ['canceled' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many runs ended as canceled or are being canceled.']], ['canceled']);
    }

    /**
     * `PUT /projects/{project}/repository`.
     *
     * @return array<string, mixed>
     */
    public static function repositoryBody(): array
    {
        return self::object('The admins of the project; every error comes in one 422; while the guard holds the project 409 `merge_guard_open`.', [
            'repository_id' => ['type' => ['string', 'null'], 'description' => 'A repo an app reaches (ULID or `owner/name`) no other project has; `null`: none.'],
            'base_branch' => ['type' => ['string', 'null'], 'maxLength' => LinkRepository::BRANCH_MAX, 'description' => 'Left out or `null`: the default branch.'],
            'read_repository_ids' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'Other repos of its installation runs may only read; left out: kept.'],
            'release' => self::object('Release tickets; a key left out stays, another repo starts at `off`.', [
                'mode' => ['type' => 'string', 'enum' => ReleaseMode::VALUES],
                'tag_patterns' => ['type' => ['array', 'null'], 'minItems' => 1, 'maxItems' => TagPatterns::MAX, 'items' => ['type' => 'string', 'maxLength' => TagPatterns::LENGTH], 'description' => 'With one of `{'.implode('}`, `{', TagPatterns::PLACEHOLDERS).'}`; `null`: the default.'],
                'branch' => ['type' => ['string', 'null'], 'maxLength' => LinkRepository::BRANCH_MAX, 'description' => 'Required for `branches`, not the base branch.'],
                'prepare' => ['type' => 'string', 'enum' => ReleasePrepare::VALUES],
            ], [], true),
        ], ['repository_id'], true);
    }

    /**
     * The answer with the repo of a project.
     *
     * @return array<string, mixed>
     */
    public static function repositoryAnswer(): array
    {
        return self::data(['anyOf' => [self::link(), ['type' => 'null']]]);
    }

    /**
     * A job of GitHub Actions (WEBU-256).
     *
     * @return array<string, mixed>
     */
    private static function ciJob(): array
    {
        $text = ['type' => ['string', 'null']];

        return self::object('A job of GitHub Actions in the repo of the project.', [
            'id' => ['type' => 'integer', 'description' => 'The ID of the job at GitHub, the same as of its check run.'],
            'name' => ['type' => 'string', 'description' => 'As the check run is named (a matrix job with its values).'],
            'workflow_name' => $text,
            'workflow_run_id' => ['type' => 'integer', 'description' => 'The workflow run it belongs to.'],
            'run_attempt' => ['type' => 'integer', 'description' => 'The attempt of the run, 1 for the first.'],
            'head_branch' => $text,
            'head_sha' => ['type' => 'string'],
            'status' => ['type' => 'string', 'description' => '`queued`, `in_progress`, `completed` and other values of GitHub.'],
            'conclusion' => [...$text, 'description' => '`success`, `failure`, `cancelled`, `timed_out` and other values of GitHub; `null` while it runs.'],
            'html_url' => $text,
            'started_at' => $text,
            'completed_at' => $text,
            'failed_steps' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The names of its failed steps: a failure in a step of the setup (checkout, a runner gone) points at GitHub, one in the tests at the code.'],
        ], ['id', 'name', 'workflow_name', 'workflow_run_id', 'run_attempt', 'head_branch', 'head_sha', 'status', 'conclusion', 'html_url', 'started_at', 'completed_at', 'failed_steps']);
    }

    /**
     * `GET /projects/{project}/ci/jobs/{job}/log`.
     *
     * @return array<string, mixed>
     */
    public static function ciJobLog(): array
    {
        return self::data(self::object('A job and the end of its log.', [
            'job' => self::ciJob(),
            'log' => self::object('The end of the log as plain text, never all of it.', [
                'text' => ['type' => 'string', 'description' => 'At most '.CiJob::LOG_TAIL.' bytes, from the start of a line.'],
                'truncated' => ['type' => 'boolean', 'description' => 'Whether the log is longer than `text`.'],
                'bytes' => ['type' => 'integer', 'description' => 'The size of the whole log.'],
            ], ['text', 'truncated', 'bytes']),
        ], ['job', 'log']));
    }

    /**
     * `GET /projects/{project}/ci/jobs/{job}/history`.
     *
     * @return array<string, mixed>
     */
    public static function ciJobHistory(): array
    {
        return self::data(self::object('A job and its history at its branch.', [
            'job' => self::ciJob(),
            'history' => ['type' => 'array', 'description' => 'The job of the same name in the newest '.ListCiJobHistory::RUNS.' runs of the same workflow at the same branch, every attempt a row, newest first (the job itself too). Red and green at the same commit: a flaky test.', 'items' => self::object('The job in one attempt of a run.', [
                'job_id' => ['type' => 'integer'],
                'workflow_run_id' => ['type' => 'integer'],
                'run_attempt' => ['type' => 'integer'],
                'head_sha' => ['type' => 'string'],
                'status' => ['type' => 'string'],
                'conclusion' => ['type' => ['string', 'null']],
                'failed_steps' => ['type' => 'array', 'items' => ['type' => 'string']],
                'started_at' => ['type' => ['string', 'null']],
                'html_url' => ['type' => ['string', 'null']],
            ], ['job_id', 'workflow_run_id', 'run_attempt', 'head_sha', 'status', 'conclusion', 'failed_steps', 'started_at', 'html_url'])],
        ], ['job', 'history']));
    }

    /**
     * `POST /projects/{project}/ci/runs/{workflowRun}/rerun-failed-jobs`.
     *
     * @return array<string, mixed>
     */
    public static function ciRerun(): array
    {
        return self::data(self::object('The run whose failed jobs GitHub starts again.', [
            'workflow_run_id' => ['type' => 'integer'],
            'workflow_name' => ['type' => ['string', 'null']],
            'head_branch' => ['type' => ['string', 'null']],
            'head_sha' => ['type' => 'string'],
            'run_attempt' => ['type' => 'integer', 'description' => 'The attempt the restart makes.'],
            'item_ids' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => self::ULID], 'description' => 'The items whose pull request has this commit as head.'],
            'queued' => ['type' => 'boolean', 'description' => 'Only the token of a run that changes code: the run has not finished, werkbuch starts its failed jobs once its check suite completed.'],
        ], ['workflow_run_id', 'workflow_name', 'head_branch', 'head_sha', 'run_attempt', 'item_ids', 'queued']));
    }

    /**
     * `GET /projects/{project}/ci/environments/{environment}`.
     *
     * @return array<string, mixed>
     */
    public static function ciEnvironment(): array
    {
        $names = fn (string $what) => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => "The names of its {$what}, as GitHub orders them; never a value."];

        return self::data(self::object('An environment of the repo at GitHub with the names of its keys.', [
            'environment' => ['type' => 'string', 'description' => 'Its name, as in the path.'],
            'secrets' => $names('secrets'),
            'variables' => $names('variables'),
        ], ['environment', 'secrets', 'variables']));
    }
}
