<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ProjectRepositoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The repo of a project (spec 4 „Repo und Projekt“: 1:1, unique on both sides) with its base branch and whether a
 * ruleset protects it (only a hint, spec 10.2). The `guard_*` columns are the guard against an unauthorized merge
 * (spec 11.3): a push of the app to the base branch no merge of werkbuch explains; while it is set, every strand of the
 * project pauses and no run of it starts until a project admin confirms.
 *
 * @property string $id
 * @property string $project_id
 * @property string $repository_id
 * @property string $base_branch
 * @property list<string>|null $read_repository_ids other repos of the installation a run may only read (WEBU-301)
 * @property bool|null $protected
 * @property CarbonImmutable|null $protected_checked_at
 * @property CarbonImmutable|null $guard_detected_at
 * @property string|null $guard_sha
 * @property string|null $guard_branch
 * @property list<array{run_id: string, item_id: string|null, bot_id: string}>|null $guard_runs
 * @property string $release_mode `off`, `tags` or `branches` (release tickets, A815)
 * @property list<string>|null $release_tag_patterns
 * @property string|null $release_branch
 * @property string $release_prepare `tag` or `pull_request`, read in the mode `tags` (WEBU-264)
 * @property string|null $release_label_id
 * @property string|null $released_sha
 * @property string|null $released_name
 * @property string|null $released_previous_sha
 * @property string|null $release_open_item_id
 * @property string|null $release_last_item_id
 * @property CarbonImmutable|null $release_synced_at
 * @property string|null $release_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read GitHubRepository $repository
 */
#[Fillable(['project_id', 'repository_id', 'base_branch', 'read_repository_ids', 'protected', 'protected_checked_at', 'guard_detected_at', 'guard_sha', 'guard_branch', 'guard_runs',
    'release_mode', 'release_tag_patterns', 'release_branch', 'release_prepare', 'release_label_id', 'released_sha', 'released_name', 'released_previous_sha',
    'release_open_item_id', 'release_last_item_id', 'release_synced_at', 'release_error'])]
final class ProjectRepository extends Model
{
    /** @use HasFactory<ProjectRepositoryFactory> */
    use HasFactory, HasUlids;

    /** The guard columns, emptied together. */
    public const GUARD = ['guard_detected_at' => null, 'guard_sha' => null, 'guard_branch' => null, 'guard_runs' => null];

    protected function casts(): array
    {
        return ['protected' => 'boolean', 'protected_checked_at' => 'immutable_datetime', 'guard_detected_at' => 'immutable_datetime', 'guard_runs' => 'array', 'read_repository_ids' => 'array', 'release_tag_patterns' => 'array', 'release_synced_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<GitHubRepository, $this> */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(GitHubRepository::class, 'repository_id');
    }

    /**
     * The repos a run of the project may read besides its own (WEBU-301): the saved ones still of the installation of the
     * repo and not removed, by name.
     *
     * @return Collection<int, GitHubRepository>
     */
    public function readRepositories(): Collection
    {
        $ids = $this->read_repository_ids ?? [];

        return $ids === [] ? new Collection : GitHubRepository::query()->whereKey($ids)->whereKeyNot($this->repository_id)->whereNull('removed_at')
            ->where('installation_id', $this->repository->installation_id)->orderBy('full_name')->get();
    }

    /** Whether an item is the open release ticket of a project (A816): its release closes it, never a merged PR. */
    public static function isOpenRelease(string $itemId): bool
    {
        return self::query()->where('release_open_item_id', $itemId)->exists();
    }

    /** Whether the guard holds the project. */
    public function guarded(): bool
    {
        return $this->guard_detected_at !== null;
    }
}
