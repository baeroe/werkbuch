<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A `relates` relation werkbuch made for a release ticket (A814, A815): the only relations it ever removes.
 *
 * @property string $id
 * @property string $release_ticket_id
 * @property string $relation_id
 * @property Carbon|null $created_at
 */
#[Fillable(['release_ticket_id', 'relation_id'])]
final class ReleaseRelation extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;
}
