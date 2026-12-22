<?php

namespace App\Http\Resources;

use App\Domain\Releases\TagPatterns;
use App\Models\ProjectRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The repo of a project (spec 10.3): the repo (loaded with it), the base branch, whether a ruleset protects it (`null`:
 * not known), the guard against an unauthorized merge (`null` while none holds the project) and the release tickets
 * (setting and state, A815) and the repos its runs may read besides (WEBU-301).
 *
 * @mixin ProjectRepository
 */
final class ProjectRepositoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ProjectRepository $link */
        $link = $this->resource;
        $repository = $link->repository;

        return [
            'project_id' => $link->project_id,
            'repository' => [
                'id' => $repository->id,
                'full_name' => $repository->full_name,
                'private' => $repository->private,
                'default_branch' => $repository->default_branch,
                'html_url' => $repository->html_url,
                'removed_at' => $repository->removed_at?->toJSON(),
            ],
            'base_branch' => $link->base_branch,
            'read_repositories' => $link->readRepositories()->map(fn ($read) => ['id' => $read->id, 'full_name' => $read->full_name])->values()->all(),
            'protected' => $link->protected,
            'protected_checked_at' => $link->protected_checked_at?->toJSON(),
            'guard' => ! $link->guarded() ? null : [
                'detected_at' => $link->guard_detected_at?->toJSON(),
                'sha' => $link->guard_sha,
                'branch' => $link->guard_branch,
                'runs' => $link->guard_runs ?? [],
            ],
            'release' => [
                'mode' => $link->release_mode,
                'tag_patterns' => $link->release_tag_patterns ?? TagPatterns::DEFAULT,
                'branch' => $link->release_branch,
                'prepare' => $link->release_prepare,
                'label_id' => $link->release_label_id,
                'released_sha' => $link->released_sha,
                'released_name' => $link->released_name,
                'open_item_id' => $link->release_open_item_id,
                'last_item_id' => $link->release_last_item_id,
                'synced_at' => $link->release_synced_at?->toJSON(),
                'error' => $link->release_error,
            ],
            'updated_at' => $link->updated_at?->toJSON(),
        ];
    }
}
