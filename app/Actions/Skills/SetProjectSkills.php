<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Skill;
use App\Support\Actor;
use App\Support\Ids;
use App\Support\ProjectLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Sets which skills a project switches on, as a whole (WEBU-167, spec Skills 6): `skill_ids`, every skill switched on
 * (empty: none). Org admins and the admins of the project: unlike an MCP server a skill grants no access, and its text
 * is one an org admin saved. Under the lock of the project, the skills named read in share mode (a deletion waits, or a
 * skill deleted meanwhile is 422). Each skill switched on or off writes its own event on the project, naming the skill,
 * never its text.
 */
final class SetProjectSkills
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $input  `skill_ids`
     * @return Collection<int, Skill> the skills of the project afterwards (ListProjectSkills)
     *
     * @throws Problem 403, 404
     * @throws ValidationException
     */
    public function handle(Actor $actor, Project|string $project, array $input): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'manageAgentSettings', $project);

        /** @var array{skill_ids: list<string>} $valid */
        $valid = Validator::make(Ids::normalize($input), [
            'skill_ids' => ['present', 'array', 'list'],
            'skill_ids.*' => ['string', 'ulid', 'distinct'],
        ], [
            '*.present' => __('field.required'),
            'skill_ids' => __('field.skill_ids.invalid'),
            'skill_ids.*' => __('field.skill_ids.invalid'),
        ])->validate();
        $wanted = $valid['skill_ids'];

        DB::transaction(function () use ($actor, $project, $wanted): void {
            $locked = ProjectLock::lock($project);
            $found = Skill::query()->whereIn('id', $wanted)->sharedLock()->get()->keyBy('id');
            $skills = [];
            foreach ($wanted as $i => $id) {
                $skills[$id] = $found->get($id) ?? throw ValidationException::withMessages(["skill_ids.{$i}" => __('field.skill_ids.unknown')]);
            }

            $before = ProjectSkill::query()->where('project_id', $locked->id)->pluck('skill_id')->all();
            foreach (array_diff($wanted, $before) as $id) {
                ProjectSkill::query()->create(['project_id' => $locked->id, 'skill_id' => $id]);
                self::record(EventType::ProjectSkillEnabled, $actor, $locked, $skills[$id]);
            }

            $off = array_values(array_diff($before, $wanted));
            if ($off !== []) {
                $gone = Skill::query()->whereIn('id', $off)->orderBy('name')->get();
                ProjectSkill::query()->where('project_id', $locked->id)->whereIn('skill_id', $off)->delete();
                $gone->each(fn (Skill $skill) => self::record(EventType::ProjectSkillDisabled, $actor, $locked, $skill));
            }
        }, 3);

        return ListProjectSkills::run($actor, $project);
    }

    /** One event per skill switched on or off, on the project (ApproveSkillProposal too). */
    public static function record(EventType $type, Actor $actor, Project $project, Skill $skill): void
    {
        EventRecorder::record($type, $actor, $project, $project, meta: ['skill_id' => $skill->id, 'name' => $skill->name]);
    }
}
