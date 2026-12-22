<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A Dependabot PR werkbuch took in a project (WEBU-215): `open` while werkbuch may merge it, `merged` or `closed` after.
 * It gets an item only once werkbuch holds it (WEBU-305, `work_item_id`; one taken before has had it from the start). Handed to a person, it notes why (`held_reason`) and, for a reason of one head only (red CI, a
 * conflict, GitHub refused, since WEBU-304 also a major update or none named), that head (`held_sha`); a new head lets
 * werkbuch look again. A major update or none named notes what the commits update (`held_updates`): a new head with the
 * same updates (a rebase) is held as before, without a new word. Without `held_sha` (held before WEBU-304) it stays with
 * the person. Every reason goes to the manager when there is one (`MANAGER_REASONS`, WEBU-303); `held_at` says since when.
 * In the merge queue of its repo and base (WEBU-295) it notes the commit of the base werkbuch made in it (`base_merge_sha`)
 * and since when it waits for the agents (`merge_queued_at`).
 *
 * @property string $id
 * @property string $project_id
 * @property string|null $work_item_id
 * @property int $repository_github_id
 * @property int $number
 * @property string $status
 * @property string|null $held_reason
 * @property string|null $held_sha
 * @property Carbon|null $held_at
 * @property string|null $held_updates
 * @property string|null $base_merge_sha
 * @property Carbon|null $merge_queued_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkItem|null $item
 */
#[Fillable(['project_id', 'work_item_id', 'repository_github_id', 'number', 'status', 'held_reason', 'held_sha', 'held_at', 'held_updates', 'base_merge_sha', 'merge_queued_at'])]
final class DependabotPullRequest extends Model
{
    use HasUlids;

    public const OPEN = 'open';

    public const MERGED = 'merged';

    public const CLOSED = 'closed';

    /** The reasons that go to the manager instead of the lead (WEBU-303, a major update or none named since WEBU-304). */
    public const MANAGER_REASONS = ['ci', 'conflict', 'refused', 'major', 'unknown'];

    protected function casts(): array
    {
        return ['repository_github_id' => 'integer', 'number' => 'integer', 'held_at' => 'datetime', 'merge_queued_at' => 'datetime'];
    }

    /** Whether werkbuch leaves the PR at this head to the person it handed it to. */
    public function heldAt(string $head): bool
    {
        return $this->held_reason !== null && ($this->held_sha === null || $this->held_sha === $head);
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class, 'work_item_id');
    }
}
