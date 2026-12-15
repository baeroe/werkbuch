<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A commit of the base branch whose CI werkbuch found red (WEBU-221), with the ticket it made or commented: one row per
 * project and commit.
 *
 * @property string $id
 * @property string $project_id
 * @property string $work_item_id
 * @property int $repository_github_id
 * @property string $sha
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read WorkItem $item
 */
#[Fillable(['project_id', 'work_item_id', 'repository_github_id', 'sha'])]
final class BaseCiFailure extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['repository_github_id' => 'integer'];
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class, 'work_item_id');
    }
}
