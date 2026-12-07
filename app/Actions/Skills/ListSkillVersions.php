<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use App\Support\ListQuery;
use App\Support\ListResult;
use App\Support\ListSpec;
use App\Support\PageArgs;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The versions of a skill (WEBU-166, org admins), the newest (the valid one) first, without their text.
 */
final class ListSkillVersions
{
    use AsAction;

    /** The columns of a listed version: everything but description and text. */
    private const COLUMNS = ['id', 'skill_id', 'version', 'author_id', 'created_at'];

    /** A fixed list (A386): no filter, sort or include. */
    public static function spec(): ListSpec
    {
        return ListSpec::fixed();
    }

    /**
     * @param  array<array-key, mixed>  $query  `cursor`, `per_page`
     * @return ListResult<SkillVersion>
     *
     * @throws Problem 403
     * @throws ValidationException at `cursor` or `per_page`
     */
    public function handle(Actor $actor, Skill $skill, array $query): ListResult
    {
        Authorize::check($actor, 'manageSkills', Organization::class);
        $args = PageArgs::from($query);

        $versions = SkillVersion::query()->where('skill_id', $skill->id)
            ->select(array_map(fn (string $column) => "skill_versions.{$column}", self::COLUMNS))
            ->orderByDesc('version')->orderBy('id');

        [$versions, $signature] = ListQuery::apply($versions, $query, self::spec());

        return ListResult::of($versions, $args, $signature);
    }
}
