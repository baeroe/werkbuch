<?php

namespace App\Actions\GitHub;

use App\Access\Authorize;
use App\Actions\Links\SyncPullRequest;
use App\Domain\Catalog\Tone;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\ReleasePrepare;
use App\Domain\Releases\TagPatterns;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\Jobs\SyncReleaseTicketsJob;
use App\Models\GitHubRepository;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Support\Actor;
use App\Support\CatalogLock;
use App\Support\ProjectLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Gives a project its repo, or none (spec 4 „Repo und Projekt“, 10.3): one of the repos the apps reach (by its ULID or
 * `owner/name`), at most one project per repo and one repo per project (both unique in the database), and the base
 * branch (default: the default branch of the repo). Before the lock it asks GitHub whether a ruleset protects the base
 * branch (only a hint, A513; null when GitHub does not say). While the guard holds the project the repo stays (409
 * `merge_guard_open`: a project admin confirms first). `project.repository_changed` names the repo and branch, old and new.
 * The admins of the project (`project.manage`); an archived project stays changeable for them.
 *
 * The release tickets (WEBU-101, A815): `release` with `mode`, `tag_patterns`, `branch` and `prepare` (WEBU-264); a key not sent keeps its
 * value, another repo starts at `off`. Switched on, it takes the label „Release“ (or makes it) when it has none. A change
 * of mode, patterns, release branch or base branch while on (not of `prepare`) forgets the released state (taken anew without a release,
 * spec 5.1) and keeps the open ticket; off forgets the state and the tickets.
 *
 * The repos a run may only read (WEBU-301): `read_repository_ids`, other repos of the installation of the repo (ULID or
 * `owner/name`, at most `READ_MAX`), not removed; not sent keeps them, another repo starts without.
 */
final class LinkRepository
{
    use AsAction;

    public const READ_MAX = 20;

    public const LABEL = 'Release';

    /** What a change of the setting forgets: the released state (spec 5.1). */
    private const RELEASED = ['released_sha' => null, 'released_name' => null, 'released_previous_sha' => null, 'release_last_item_id' => null];

    /** What switching off forgets as well (spec 5.5: on again starts anew). */
    private const RELEASE_STATE = [...self::RELEASED, 'release_open_item_id' => null, 'release_synced_at' => null, 'release_error' => null];

    public const BRANCH_MAX = 255;

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws Problem 403, 404, 409 `merge_guard_open`
     * @throws ValidationException
     */
    public function handle(Actor $actor, Project|string $project, array $input): ?ProjectRepository
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'manageRepository', $project);

        $repository = self::repository($input['repository_id'] ?? null);
        $branch = $repository === null ? null : self::branch($input['base_branch'] ?? null, $repository);
        $reads = $repository === null || ! array_key_exists('read_repository_ids', $input) ? null : self::reads($input['read_repository_ids'], $repository);
        $protected = $repository === null ? null : self::protects($repository, (string) $branch);

        try {
            return DB::transaction(function () use ($actor, $project, $repository, $branch, $reads, $protected, $input): ?ProjectRepository {
                // exclusive: switching release tickets on may make the label „Release“ (a unique name of the catalog)
                CatalogLock::take();
                $locked = ProjectLock::lock($project);
                $current = ProjectRepository::query()->with('repository')->lockForUpdate()->where('project_id', $locked->id)->first();

                if ($current?->guarded()) {
                    throw Problem::conflict('merge_guard_open');
                }

                if ($repository !== null && ProjectRepository::query()->where('repository_id', $repository->id)->where('project_id', '!=', $locked->id)->exists()) {
                    throw ValidationException::withMessages(['repository_id' => __('field.repository_id.taken')]);
                }

                $kept = $current !== null && $current->repository_id === $repository?->id ? $current : null;
                $release = $repository === null ? null : self::release($input['release'] ?? null, $kept, (string) $branch);
                $reads = $repository === null ? [] : ($reads ?? $kept->read_repository_ids ?? []);

                $before = ['repository' => $current?->repository->full_name, 'base_branch' => $current?->base_branch, 'read_repositories' => self::names($current->read_repository_ids ?? []), ...self::releaseOf($current)];
                $after = ['repository' => $repository?->full_name, 'base_branch' => $branch, 'read_repositories' => self::names($reads), ...($release ?? self::releaseOf(null))];
                $label = $release === null || $release['release_mode'] === ReleaseMode::Off->value ? null : self::label($actor, $current);
                // every save while on syncs the release tickets (A816), also one that changes nothing (a retry by hand)
                if ($release !== null && $release['release_mode'] !== ReleaseMode::Off->value) {
                    SyncReleaseTicketsJob::dispatch($locked->id)->afterCommit();
                }
                if ($before === $after && $label === $current?->release_label_id) {
                    return $current;
                }

                // the PR links without an item of the repo the project leaves belong to no project any more (WEBU-316)
                if ($current !== null && $kept === null) {
                    SyncPullRequest::forgetItemless($current->repository->github_id);
                }
                if ($repository === null) {
                    $current?->delete();
                    $link = null;
                } else {
                    $state = match (true) {
                        $kept === null || $after['release_mode'] === ReleaseMode::Off->value => self::RELEASE_STATE,
                        // how a release is prepared and which repos runs read is no other release: the released state stays
                        Arr::except($before, ['release_prepare', 'read_repositories']) !== Arr::except($after, ['release_prepare', 'read_repositories']) => self::RELEASED,
                        default => [],
                    };
                    $link = ProjectRepository::query()->updateOrCreate(['project_id' => $locked->id], [
                        'repository_id' => $repository->id, 'base_branch' => (string) $branch, 'read_repository_ids' => $reads === [] ? null : $reads, 'protected' => $protected,
                        'protected_checked_at' => $protected === null ? null : now(), ...(array) $release, 'release_label_id' => $label, ...$state,
                    ])->load('repository');
                }

                $changes = [];
                foreach ($after as $key => $value) {
                    if ($before[$key] !== $value) {
                        $changes[$key] = ['old' => $before[$key], 'new' => $value];
                    }
                }
                if ($changes !== []) {
                    EventRecorder::record(EventType::ProjectRepositoryChanged, $actor, $locked, $locked, $changes);
                }

                return $link;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // another project took the repo at the same moment
            throw ValidationException::withMessages(['repository_id' => __('field.repository_id.taken')]);
        }
    }

    /**
     * The release setting of a link as the event compares it; `off` without a link.
     *
     * @return array{release_mode: string, release_tag_patterns: list<string>|null, release_branch: string|null, release_prepare: string}
     */
    private static function releaseOf(?ProjectRepository $link): array
    {
        return ['release_mode' => $link->release_mode ?? ReleaseMode::Off->value, 'release_tag_patterns' => $link?->release_tag_patterns, 'release_branch' => $link?->release_branch,
            'release_prepare' => $link->release_prepare ?? ReleasePrepare::Tag->value];
    }

    /**
     * The release setting after the input: what is sent, else what the link had (`off` for a new repo). The patterns
     * of the tag mode default to {@see TagPatterns::DEFAULT}; the release branch is required for the branch mode and
     * differs from the base branch; `prepare` is `tag` or `pull_request`. Every error comes in one 422.
     *
     * @return array{release_mode: string, release_tag_patterns: list<string>|null, release_branch: string|null, release_prepare: string}
     *
     * @throws ValidationException
     */
    private static function release(mixed $sent, ?ProjectRepository $kept, string $base): array
    {
        if ($sent !== null && ! is_array($sent)) {
            throw ValidationException::withMessages(['release' => __('field.release.invalid')]);
        }
        $sent ??= [];
        $setting = self::releaseOf($kept);
        $errors = [];

        $mode = array_key_exists('mode', $sent) ? $sent['mode'] : $setting['release_mode'];
        if (! in_array($mode, ReleaseMode::VALUES, true)) {
            $errors['release.mode'] = __('field.release_mode.invalid');
        }

        $patterns = array_key_exists('tag_patterns', $sent) ? self::patterns($sent['tag_patterns']) : $setting['release_tag_patterns'];
        if ($patterns === false) {
            $errors['release.tag_patterns'] = __('field.release_tag_patterns.invalid', ['max' => TagPatterns::MAX]);
        }

        $release = array_key_exists('branch', $sent) ? $sent['branch'] : $setting['release_branch'];
        $release = is_string($release) ? Str::trim($release) : $release;
        $release = $release === '' ? null : $release;
        if ($release !== null && (! is_string($release) || ! self::validBranch($release))) {
            $errors['release.branch'] = __('field.base_branch.invalid');
        } elseif ($mode === ReleaseMode::Branches->value && $release === null) {
            $errors['release.branch'] = __('field.release_branch.required');
        } elseif ($mode === ReleaseMode::Branches->value && $release === $base) {
            $errors['release.branch'] = __('field.release_branch.base');
        }

        $prepare = array_key_exists('prepare', $sent) ? $sent['prepare'] : $setting['release_prepare'];
        if (! in_array($prepare, ReleasePrepare::VALUES, true)) {
            $errors['release.prepare'] = __('field.release_prepare.invalid');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var string $mode */
        /** @var string $prepare */
        /** @var list<string>|null $patterns */
        /** @var string|null $release */
        return ['release_mode' => $mode, 'release_tag_patterns' => $mode === ReleaseMode::Tags->value ? ($patterns ?? TagPatterns::DEFAULT) : $patterns, 'release_branch' => $release, 'release_prepare' => $prepare];
    }

    /**
     * The tag patterns sent: one to ten valid ones, trimmed, each once; `null` for the default; false when not.
     *
     * @return list<string>|null|false
     */
    private static function patterns(mixed $patterns): array|null|false
    {
        if ($patterns === null) {
            return null;
        }
        if (! is_array($patterns) || ! array_is_list($patterns)) {
            return false;
        }
        $trimmed = array_values(array_unique(array_map(fn (mixed $pattern) => is_string($pattern) ? Str::trim($pattern) : '', $patterns)));

        return $trimmed !== [] && count($trimmed) <= TagPatterns::MAX && array_all($trimmed, TagPatterns::valid(...)) ? $trimmed : false;
    }

    /** The label of release tickets: the one the link names, else the one called „Release“, else a new one. */
    private static function label(Actor $actor, ?ProjectRepository $current): string
    {
        $label = ($current?->release_label_id === null ? null : Label::query()->find($current->release_label_id))
            ?? Label::query()->where('name', self::LABEL)->first();
        if ($label !== null) {
            return $label->id;
        }

        $label = Label::query()->create(['name' => self::LABEL, 'color' => Tone::Ochre]);
        EventRecorder::record(EventType::LabelCreated, $actor, $label, null, ['name' => ['old' => null, 'new' => $label->name], 'color' => ['old' => null, 'new' => $label->color->value]]);

        return $label->id;
    }

    /** The repo named by its ULID or `owner/name`, one the app still reaches; null for none. */
    private static function repository(mixed $reference): ?GitHubRepository
    {
        if ($reference === null) {
            return null;
        }

        $repository = ! is_string($reference) ? null : GitHubRepository::query()->whereNull('removed_at')
            ->where(fn ($query) => Str::isUlid(strtolower($reference))
                ? $query->whereKey(strtolower($reference))
                : $query->where('full_name', $reference))
            ->first();

        return $repository ?? throw ValidationException::withMessages(['repository_id' => __('field.repository_id.unknown')]);
    }

    /**
     * The repos sent to read: each once, of the installation of the repo, not the repo itself, not removed.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    private static function reads(mixed $sent, GitHubRepository $repository): array
    {
        $sent ??= [];
        $invalid = fn () => ValidationException::withMessages(['read_repository_ids' => __('field.read_repository_ids.invalid', ['max' => self::READ_MAX])]);
        if (! is_array($sent) || ! array_is_list($sent) || count($sent) > self::READ_MAX || ! array_all($sent, fn (mixed $reference) => is_string($reference))) {
            throw $invalid();
        }

        $ids = [];
        foreach ($sent as $reference) {
            $read = GitHubRepository::query()->whereNull('removed_at')->where('installation_id', $repository->installation_id)->whereKeyNot($repository->id)
                ->where(fn ($query) => Str::isUlid(strtolower($reference)) ? $query->whereKey(strtolower($reference)) : $query->where('full_name', $reference))
                ->value('id') ?? throw $invalid();
            $ids[] = $read;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The names of repos for the event, by name.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function names(array $ids): array
    {
        return $ids === [] ? [] : array_values(GitHubRepository::query()->whereKey($ids)->orderBy('full_name')->get()->map(fn (GitHubRepository $repo) => $repo->full_name)->all());
    }

    /** The base branch: the one sent, else the default branch of the repo; a name git takes for a branch. */
    private static function branch(mixed $branch, GitHubRepository $repository): string
    {
        $branch = is_string($branch) ? Str::trim($branch) : $branch;
        if ($branch === null || $branch === '') {
            return $repository->default_branch;
        }

        return is_string($branch) && self::validBranch($branch) ? $branch : throw ValidationException::withMessages(['base_branch' => __('field.base_branch.invalid')]);
    }

    /** Whether git takes the name for a branch. */
    private static function validBranch(string $branch): bool
    {
        return mb_strlen($branch) <= self::BRANCH_MAX
            && preg_match('/[\x00-\x20~^:?*\[\\\\\x7f]/', $branch) !== 1
            && ! str_starts_with($branch, '-') && ! str_starts_with($branch, '/')
            && ! str_ends_with($branch, '/') && ! str_ends_with($branch, '.') && ! str_ends_with($branch, '.lock')
            && ! str_contains($branch, '..') && ! str_contains($branch, '//') && ! str_contains($branch, '@{') && ! str_contains($branch, '/.');
    }

    /** Whether a ruleset protects the branch; null when GitHub cannot say (installation away, no answer). */
    private static function protects(GitHubRepository $repository, string $branch): ?bool
    {
        $installation = $repository->installation;
        if (! $installation->usable()) {
            return null;
        }

        try {
            // the app whose installation reaches the repo (A680)
            $token = GitHubApi::accessToken($installation->app, $installation->installation_id, [$repository->github_id], ['metadata' => 'read'])['token'];
        } catch (GitHubUnavailable) {
            return null;
        }

        return SyncGitHub::protects($token, $repository->full_name, $branch);
    }
}
