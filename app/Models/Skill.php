<?php

namespace App\Models;

use Database\Factories\SkillFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A skill of the organization (WEBU-166, spec Skills 4): a procedure for agents with a name fixed once created, a
 * description of when it helps and a text in Markdown. `description`, `body` and `version` are the valid state, the
 * newest of its versions (SkillVersion); `active` switches it for the next run without a version.
 *
 * @property string $id
 * @property string $name
 * @property string $description
 * @property string $body
 * @property bool $active
 * @property int $version
 * @property string $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'description', 'body', 'active', 'version', 'created_by'])]
final class Skill extends Model
{
    /** @use HasFactory<SkillFactory> */
    use HasFactory, HasUlids;

    public const NAME_MAX = 64;

    public const DESCRIPTION_MAX = 1000;

    public const BODY_MAX = 20000;

    /** Set by the actions that answer one skill, never stored: whether SkillResource carries the text. */
    public bool $with_body = false;

    /**
     * @return HasMany<SkillVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(SkillVersion::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'bool', 'version' => 'int'];
    }
}
