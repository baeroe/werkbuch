<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use App\Support\CatalogInput;
use App\Support\CatalogLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Creates a skill of the organization or changes the keys sent of one (WEBU-166, spec Skills 4, org admins). The name
 * is `[a-z0-9-]`, unique and fixed once created; another one in a change is 422 at `name`. Saving takes the catalog lock
 * (two skills with one name end as 422), then reads the skill afresh under `lockForUpdate`. Creating is version 1; a
 * change of description or text is the next version by the actor, `active` alone is none. Only a real change is written
 * and recorded; the event names the skill and its version, never description or text.
 */
final class SaveSkill
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $input  `name`, `description`, `body`, `active` (a change: any of them)
     *
     * @throws ValidationException
     * @throws Problem 403, or 404 for a skill deleted meanwhile
     */
    public function handle(Actor $actor, array $input, ?Skill $skill = null): Skill
    {
        Authorize::check($actor, 'manageSkills', Organization::class);

        $saved = DB::transaction(function () use ($actor, $input, $skill): Skill {
            CatalogLock::take();
            $current = $skill === null ? null : (Skill::query()->lockForUpdate()->find($skill->id) ?? throw Problem::notFound());
            $valid = self::validate($input, $current);

            if ($current === null) {
                $created = Skill::query()->create(['active' => true, ...$valid, 'version' => 1, 'created_by' => $actor->user->id]);
                self::keep($created, $actor);
                EventRecorder::record(EventType::SkillCreated, $actor, $created, null, meta: self::names($created));

                return $created;
            }

            $before = $current->only(['active', 'version']);
            $current->fill(array_intersect_key($valid, array_flip(['description', 'body', 'active'])));
            if ($current->isDirty(['description', 'body'])) {
                $current->version++;
            }
            if (! $current->isDirty()) {
                return $current;
            }

            $current->save();
            if ($current->version !== $before['version']) {
                self::keep($current, $actor);
            }
            EventRecorder::record(EventType::SkillUpdated, $actor, $current, null, CatalogInput::changes($before, $current->only(['active', 'version'])), self::names($current));

            return $current;
        }, 3);

        $saved->with_body = true;

        return $saved;
    }

    /**
     * The valid state of a skill as its newest version, by the actor (RestoreSkillVersion too); an approved proposal
     * keeps its agent as author and names the approver (ApproveSkillProposal).
     */
    public static function keep(Skill $skill, Actor $actor, ?string $author = null): void
    {
        SkillVersion::query()->create([
            'skill_id' => $skill->id, 'version' => $skill->version, 'description' => $skill->description, 'body' => $skill->body,
            'author_id' => $author ?? $actor->user->id, 'approved_by' => $author === null ? null : $actor->user->id, 'created_at' => $skill->updated_at,
        ]);
    }

    /**
     * What every event of a skill names: never description or text.
     *
     * @return array{name: string, version: int}
     */
    public static function names(Skill $skill): array
    {
        return ['name' => $skill->name, 'version' => $skill->version];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{name?: string, description?: string, body?: string, active?: bool}
     *
     * @throws ValidationException
     */
    private static function validate(array $input, ?Skill $current): array
    {
        $first = $current === null ? 'required' : 'sometimes';
        $text = fn (int $max) => [$first, 'filled', 'string', 'max:'.$max];

        /** @var array{name?: string, description?: string, body?: string, active?: bool|int|string} $valid */
        $valid = Validator::make(CatalogInput::trim($input, ['name', 'description']), [
            'name' => $current === null
                ? ['required', 'string', 'max:'.Skill::NAME_MAX, 'regex:/^[a-z0-9-]+\z/', Rule::unique('skills', 'name')]
                : ['sometimes', Rule::in([$current->name])],
            'description' => $text(Skill::DESCRIPTION_MAX),
            'body' => $text(Skill::BODY_MAX),
            'active' => ['sometimes', 'boolean'],
        ], [
            '*.required' => __('field.required'),
            'name.unique' => __('field.skill.name_taken'),
            'name.in' => __('field.skill.name_fixed'),
            'name' => __('field.skill.name_invalid', ['max' => Skill::NAME_MAX]),
            'description' => __('field.skill.description_invalid', ['max' => Skill::DESCRIPTION_MAX]),
            'body' => __('field.skill.body_invalid', ['max' => Skill::BODY_MAX]),
            'active' => __('field.boolean'),
        ])->validate();

        if (array_key_exists('active', $valid)) {
            $valid['active'] = filter_var($valid['active'], FILTER_VALIDATE_BOOLEAN);
        }

        /** @var array{name?: string, description?: string, body?: string, active?: bool} $valid */
        return $valid;
    }
}
