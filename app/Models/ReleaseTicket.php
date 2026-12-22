<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A release ticket werkbuch made (A815, A816): the only way it knows its tickets, never by label or title. Its comment
 * that names the merged Dependabot PRs without an item is `updates_comment_id` (WEBU-305).
 *
 * @property string $id
 * @property string $project_id
 * @property string $work_item_id
 * @property string|null $updates_comment_id
 * @property Carbon|null $created_at
 */
#[Fillable(['project_id', 'work_item_id', 'updates_comment_id'])]
final class ReleaseTicket extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;
}
