<?php

namespace App\Actions\Links;

use App\Models\AgentConfig;
use App\Models\DependabotPullRequest;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The open items of Dependabot PRs held before WEBU-303 for a reason the manager takes go to him as a new hold would give
 * them (MergeDependabotPullRequests::handOver), while they are held at the head of their PR and lie with the lead of their
 * project or nobody: one a person took stays. Without a manager nothing changes. Run once by the migration that brought `held_at`.
 */
final class HandHeldDependabotToManager
{
    use AsAction;

    public function handle(Actor $actor): void
    {
        if (AgentConfig::manager() === null) {
            return;
        }

        $rows = DependabotPullRequest::query()->where('status', DependabotPullRequest::OPEN)->whereIn('held_reason', DependabotPullRequest::MANAGER_REASONS)
            ->whereNotNull('work_item_id')->orderBy('id')->get();
        foreach ($rows as $row) {
            // a new head is werkbuch's to look at again: the next hold hands it over
            $pr = MergeDependabotPullRequests::linkOf($row)->first();
            if ($pr === null || ! $row->heldAt($pr->head_sha)) {
                continue;
            }
            DB::transaction(function () use ($actor, $row): void {
                $item = ItemLock::take(WorkItem::query()->findOrFail($row->work_item_id));
                if ($item->archived_at === null && ! $item->state->category->isClosed() && in_array($item->assignee_id, [null, $item->project->lead_id], true)) {
                    MergeDependabotPullRequests::handOver($actor, $item, (string) $row->held_reason);
                }
            }, 3);
        }
    }
}
