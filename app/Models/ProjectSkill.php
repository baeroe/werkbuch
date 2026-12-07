<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A skill switched on in a project (WEBU-167, spec Skills 6): every run of the project names it while it is active.
 * Deleting the skill or the project removes the row.
 *
 * @property string $id
 * @property string $project_id
 * @property string $skill_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['project_id', 'skill_id'])]
final class ProjectSkill extends Model
{
    use HasUlids;
}
