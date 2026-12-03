<?php

namespace App\OpenApi;

use App\Actions\GitHub\LinkRepository;
use App\Actions\GitHub\StartManifest;
use App\Domain\Releases\ReleaseMode;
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
                'label_id' => ['type' => ['string', 'null'], 'description' => 'The label release tickets get; `null` after it was deleted until the setting is saved again.'],
                'released_sha' => ['type' => ['string', 'null'], 'description' => 'The last released commit; `null` until werkbuch read it.'],
                'released_name' => ['type' => ['string', 'null'], 'description' => 'Its tag, or the date of the branch release.'],
                'open_item_id' => ['type' => ['string', 'null'], 'description' => 'The open release ticket.'],
                'last_item_id' => ['type' => ['string', 'null'], 'description' => 'The release ticket closed last.'],
                'synced_at' => [...self::time(), 'description' => 'The last update that worked.'],
                'error' => ['type' => ['string', 'null'], 'description' => 'Why the last update failed; `null` when it worked.'],
            ], ['mode', 'tag_patterns', 'branch', 'label_id', 'released_sha', 'released_name', 'open_item_id', 'last_item_id', 'synced_at', 'error']),
            'updated_at' => self::time(),
        ], ['project_id', 'repository', 'base_branch', 'protected', 'protected_checked_at', 'guard', 'release', 'updated_at']);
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
        ], ['id', 'installation_id', 'account_login', 'account_type', 'repository_selection', 'suspended_at', 'removed_at']);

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
        return self::object('The admins of the project (`'.implode('`, `', LinkRepository::FIELDS).'`); every error comes in one 422. While the guard holds the project it is 409 `merge_guard_open`.', [
            'repository_id' => ['type' => ['string', 'null'], 'description' => 'A repo an app reaches, by its ULID or `owner/name`; another project having it is 422; `null` takes the repo away.'],
            'base_branch' => ['type' => ['string', 'null'], 'maxLength' => LinkRepository::BRANCH_MAX, 'description' => 'The base branch; left out or `null`: the default branch of the repo.'],
            'release' => self::object('Release tickets; a key left out keeps its value, another repo starts at `off`.', [
                'mode' => ['type' => 'string', 'enum' => ReleaseMode::VALUES],
                'tag_patterns' => ['type' => ['array', 'null'], 'minItems' => 1, 'maxItems' => TagPatterns::MAX, 'items' => ['type' => 'string', 'maxLength' => TagPatterns::LENGTH], 'description' => 'Text with at least one of `{'.implode('}`, `{', TagPatterns::PLACEHOLDERS).'}`; `null`: the default.'],
                'branch' => ['type' => ['string', 'null'], 'maxLength' => LinkRepository::BRANCH_MAX, 'description' => 'Required for `branches`, not the base branch.'],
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
}
