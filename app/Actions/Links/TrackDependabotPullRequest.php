<?php

namespace App\Actions\Links;

use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\CreateWorkItem;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Domain\GitHub\DependabotUpdates;
use App\Domain\Workflow\StateCategory;
use App\Enums\Locale;
use App\Exceptions\Problem;
use App\Models\AgentProjectSettings;
use App\Models\DependabotPullRequest;
use App\Models\ProjectRepository;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\CatalogLock;
use App\Support\ItemLock;
use App\Support\OwnMerges;
use App\Support\ProjectLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Takes a Dependabot PR as an item (WEBU-215), before SyncPullRequest links it: with `merge_dependabot` on, an open PR of
 * `dependabot[bot]` into the base branch of the project gets an item of the default type with the title of the PR, made
 * by the default bot (`pr_link`), once per PR (DependabotPullRequest, under the lock of the repo row); SyncPullRequest
 * then links it as a PR that closes it. A merged PR settles a merge of werkbuch whose answer got lost (OwnMerges, A600). A PR closed later notes the end: merged, or closed without a merge, which
 * cancels its item unless it is closed or archived already. A new head other than the commit of the base werkbuch made in the
 * PR ends its turn in the merge queue (`base_merge_sha`, WEBU-295). Answers `taken` (a new item), `open` (taken before),
 * `merged`, `closed`, or null for a PR werkbuch does not take.
 */
final class TrackDependabotPullRequest
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $payload  the payload of a `pull_request` delivery
     */
    public function handle(Actor $actor, array $payload): ?string
    {
        $pr = is_array($payload['pull_request'] ?? null) ? $payload['pull_request'] : [];
        $repositoryId = is_array($payload['repository'] ?? null) ? ($payload['repository']['id'] ?? null) : null;
        $author = is_array($pr['user'] ?? null) ? ($pr['user']['login'] ?? null) : null;
        $number = $pr['number'] ?? null;
        if (! is_int($repositoryId) || ! is_int($number) || ! is_string($author) || ! DependabotUpdates::isAuthor($author)) {
            return null;
        }

        $link = ProjectRepository::query()->with('project', 'repository')->whereHas('repository', fn ($query) => $query->where('github_id', $repositoryId))->first();
        if ($link === null) {
            return null;
        }

        if (($pr['state'] ?? null) !== 'open') {
            $row = DependabotPullRequest::query()->where('project_id', $link->project_id)->where('repository_github_id', $repositoryId)->where('number', $number)->first();

            $label = "[{$link->repository->full_name}#{$number}](".(is_string($pr['html_url'] ?? null) ? $pr['html_url'] : '').')';
            $merged = ($pr['merged'] ?? false) === true || is_string($pr['merged_at'] ?? null);
            // GitHub tells of a merge werkbuch asked for whose answer got lost (A600): the push of the merge is werkbuch's own
            if ($merged && is_string($pr['merge_commit_sha'] ?? null)) {
                OwnMerges::settle($link->repository_id, $number, $pr['merge_commit_sha']);
            }

            return $row === null ? null : self::end($row, $merged, $label);
        }

        // a new head that is not the commit of the base werkbuch made ends the turn of the PR in the merge queue (WEBU-295)
        $head = is_array($pr['head'] ?? null) ? ($pr['head']['sha'] ?? null) : null;
        DependabotPullRequest::query()->where('project_id', $link->project_id)->where('repository_github_id', $repositoryId)->where('number', $number)
            ->where('base_merge_sha', '!=', is_string($head) ? $head : '')->update(['base_merge_sha' => null]);

        $base = is_array($pr['base'] ?? null) ? ($pr['base']['ref'] ?? null) : null;
        if ($base !== $link->base_branch || $link->project->archived_at !== null || $link->project->deleting_at !== null || ! AgentProjectSettings::of($link->project_id)->merge_dependabot) {
            return null;
        }

        return self::take($link, $repositoryId, $number, mb_substr(is_string($pr['title'] ?? null) ? trim($pr['title']) : '', 0, 255));
    }

    /**
     * Moves the item of a Dependabot PR (`$pr` names the PR as a Markdown link); a move the workflow forbids leaves the
     * state and says so at the item, as SyncPullRequest does. Under the lock of the item.
     */
    public static function move(WorkItem $locked, string $state, string $pr): void
    {
        $actor = Actor::automation(SyncPullRequest::REASON);
        try {
            TransitionWorkItem::move($actor, $locked, $state, null);
        } catch (Problem) {
            $names = WorkflowState::query()->whereKey([$locked->state_id, $state])->pluck('name', 'id');
            AddComment::run($actor, $locked, ['body' => __('github.links.not_moved', ['pr' => $pr, 'from' => $names[$locked->state_id], 'to' => $names[$state]], Locale::default()->value)]);
        }
    }

    /** A new item for the PR, unless a delivery of it made one before (the repo row holds them apart): `open` while werkbuch may merge it. */
    private static function take(ProjectRepository $link, int $repositoryId, int $number, string $title): ?string
    {
        $creator = Actor::automation(SyncPullRequest::REASON);
        try {
            $prepared = CreateWorkItem::prepare($creator, ['project_id' => $link->project_id, 'title' => $title === '' ? "Dependabot #{$number}" : $title]);

            return DB::transaction(function () use ($creator, $link, $repositoryId, $number, $prepared): ?string {
                CatalogLock::share();
                $project = ProjectLock::lock($link->project);
                ProjectRepository::query()->lockForUpdate()->find($link->id);
                $row = DependabotPullRequest::query()->where('project_id', $project->id)->where('repository_github_id', $repositoryId)->where('number', $number)->first();
                if ($row !== null) {
                    return $row->status === DependabotPullRequest::OPEN ? DependabotPullRequest::OPEN : null;
                }

                $item = CreateWorkItem::insert($creator, $project, $prepared);
                DependabotPullRequest::query()->create([
                    'project_id' => $project->id, 'work_item_id' => $item->id, 'repository_github_id' => $repositoryId, 'number' => $number, 'status' => DependabotPullRequest::OPEN,
                ]);

                return 'taken';
            }, 3);
        } catch (Problem|ValidationException $e) {
            // a default type that requires a property without a default: no item, the PR stays as it is
            report(new RuntimeException("The Dependabot PR #{$number} of repo {$repositoryId} could not become an item.", 0, $e));

            return null;
        }
    }

    /** The PR closed: merged, or not, which cancels its item when no person closed it before. */
    private static function end(DependabotPullRequest $row, bool $merged, string $label): string
    {
        return DB::transaction(function () use ($row, $merged, $label): string {
            $item = ItemLock::take(WorkItem::query()->findOrFail($row->work_item_id));
            $locked = DependabotPullRequest::query()->lockForUpdate()->findOrFail($row->id);
            $locked->forceFill(['status' => $merged ? DependabotPullRequest::MERGED : DependabotPullRequest::CLOSED])->save();

            $canceled = WorkflowState::query()->where('workflow_id', $item->project->workflow_id)->where('category', StateCategory::Canceled->value)->orderBy('position')->value('id');
            if (! $merged && is_string($canceled) && $item->archived_at === null && ! $item->state->category->isClosed()) {
                self::move($item, $canceled, $label);
            }

            return $locked->status;
        }, 3);
    }
}
