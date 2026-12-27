<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Support\Actor;
use App\Support\ListQuery;
use App\Support\ListResult;
use App\Support\ListSpec;
use App\Support\PageArgs;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The skills of the organization (WEBU-166, org admins), by name, without their text. The token of any run lists them
 * too, so an agent sees what exists before it proposes one (WEBU-310); their text it reads only through ReadProjectSkill.
 */
final class ListSkills
{
    use AsAction;

    /** The rules of the list (A386). */
    public static function spec(): ListSpec
    {
        return new ListSpec(sorts: ['name' => 'skills.name', 'created_at' => 'skills.id'], default: ['name']);
    }

    /**
     * @param  array<array-key, mixed>  $input  `sort`, `cursor`, `per_page`
     * @return ListResult<Skill>
     *
     * @throws Problem 403
     * @throws ValidationException
     */
    public function handle(Actor $actor, array $input): ListResult
    {
        if (! RunTokenGuard::isRunToken($actor)) {
            Authorize::check($actor, 'manageSkills', Organization::class);
        }

        [$query, $signature] = ListQuery::apply(Skill::query(), $input, self::spec());

        return ListResult::of($query, PageArgs::from($input), $signature);
    }
}
