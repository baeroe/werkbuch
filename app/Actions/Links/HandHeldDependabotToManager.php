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
 * them (MergeDependabotPullRequests::handOver), while they lie with the lead of their project or nobody: one a person took
 * stays. Without a manager nothing changes. Run once by the migration that brought `held_at`.
 */
final class HandHeldDependabotToManager
{
    use AsAction;

    public function handle(Actor $actor): void
    {
        if (AgentConfig::manager() === null) {
            return;
        }

        $rows = DependabotPullRequest::query()->where('status', DependabotPullRequest::OPEN)->whereIn('held_reason', DependabotPullRequest::MANAGER_REASONS)->orderBy('id')->get();
        foreach ($rows as $row) {
            DB::transaction(function () use ($actor, $row): void {
                $item = ItemLock::take(WorkItem::query()->findOrFail($row->work_item_id));
                if ($item->archived_at === null && ! $item->state->category->isClosed() && in_array($item->assignee_id, [null, $item->project->lead_id], true)) {
                    MergeDependabotPullRequests::handOver($actor, $item, (string) $row->held_reason);
                }
            }, 3);
        }
    }
}
