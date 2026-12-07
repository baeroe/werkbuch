<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A saved state of a skill (WEBU-166, spec Skills 4): description and text under that number, by `author_id`, at
 * `created_at`. Never changed after it was written; one per skill and number. The newest is the valid one.
 *
 * @property string $id
 * @property string $skill_id
 * @property int $version
 * @property string $description
 * @property string $body
 * @property string $author_id
 * @property Carbon|null $created_at
 */
#[Fillable(['skill_id', 'version', 'description', 'body', 'author_id', 'created_at'])]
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
