<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved state of a skill (WEBU-166, spec Skills 4): description and text under that number, by `author_id`, at
 * `created_at`, `approved_by` the org admin who approved it when it came from a proposal (WEBU-168). Never changed after it was written; one per skill and number. The newest is the valid one.
 *
 * @property string $id
 * @property string $skill_id
 * @property int $version
 * @property string $description
 * @property string $body
 * @property string $author_id
 * @property string|null $approved_by
 * @property Carbon|null $created_at
 */
#[Fillable(['skill_id', 'version', 'description', 'body', 'author_id', 'approved_by', 'created_at'])]
final class SkillVersion extends Model
{
    use HasUlids;

    public $timestamps = false;

    /** Set by the action that reads one version, never stored: whether SkillVersionResource carries the text. */
    public bool $with_body = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['version' => 'int', 'created_at' => 'datetime'];
    }
}
