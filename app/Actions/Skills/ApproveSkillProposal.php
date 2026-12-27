<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Actions\Questions\WithdrawQuestion;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\Project;
use App\Models\ProjectSkill;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\Actor;
use App\Support\CatalogInput;
use App\Support\CatalogLock;
use App\Support\ProjectLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * An org admin approves an open proposal (WEBU-168, spec Skills 5): it becomes the next version of its skill, or
 * version 1 of a new skill that is active and switched on in the project of its run. Unchanged, the agent stays the
 * author and the version names the approver; with a description or text of the admin (take over with changes) the
 * admin is the author. An approval from a question of the manager (WEBU-311) switches it on in the projects chosen
 * there instead, a new version too; every open question about the proposal is withdrawn. Locks: catalog, the skill
 * (as DeleteSkill, whose cascade reaches the proposal), the proposal, the projects by ID, the items of the questions. A proposal no longer open is 409 `skill_proposal_closed`; a new name another skill took meanwhile 422.
 */
final class ApproveSkillProposal
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $input  optional `description`, `body` of the admin
     * @param  list<string>|null  $projects  the projects to switch it on in (a question of the manager, WEBU-311); null: a new skill in the project of its run
     *
     * @throws Problem 403, 404, 409
     * @throws ValidationException
     */
    public function handle(Actor $actor, SkillProposal $proposal, array $input = [], ?array $projects = null): Skill
    {
        Authorize::check($actor, 'manageSkills', Organization::class);

        /** @var array{description?: string, body?: string} $valid */
        $valid = Validator::make(CatalogInput::trim($input, ['description']), [
            'description' => ['sometimes', 'filled', 'string', 'max:'.Skill::DESCRIPTION_MAX],
            'body' => ['sometimes', 'filled', 'string', 'max:'.Skill::BODY_MAX],
        ], [
            'description' => __('field.skill.description_invalid', ['max' => Skill::DESCRIPTION_MAX]),
            'body' => __('field.skill.body_invalid', ['max' => Skill::BODY_MAX]),
        ])->validate();

        $skill = DB::transaction(function () use ($actor, $proposal, $valid, $projects): Skill {
            CatalogLock::take();
            $skill = $proposal->skill_id === null ? null : (Skill::query()->lockForUpdate()->find($proposal->skill_id) ?? throw Problem::notFound());
            $current = self::open($proposal);

            $description = $valid['description'] ?? $current->description;
            $body = $valid['body'] ?? $current->body;
            $author = $description === $current->description && $body === $current->body ? $current->proposed_by : null;
            $meta = ['proposal_id' => $current->id];

            if ($skill === null) {
                if (Skill::query()->where('name', $current->name)->exists()) {
                    throw ValidationException::withMessages(['name' => __('field.skill.name_taken')]);
                }
                $skill = Skill::query()->create([
                    'name' => $current->name, 'description' => $description, 'body' => $body, 'active' => true, 'version' => 1, 'created_by' => $current->proposed_by,
                ]);
                SaveSkill::keep($skill, $actor, $author);
                EventRecorder::record(EventType::SkillCreated, $actor, $skill, null, meta: [...SaveSkill::names($skill), ...$meta]);

                $projects ??= $current->project_id === null ? [] : [$current->project_id];
            } else {
                $before = $skill->version;
                $skill->update(['description' => $description, 'body' => $body, 'version' => $before + 1]);
                SaveSkill::keep($skill, $actor, $author);
                EventRecorder::record(EventType::SkillUpdated, $actor, $skill, null, ['version' => ['old' => $before, 'new' => $skill->version]], [...SaveSkill::names($skill), ...$meta]);
            }

            foreach (Project::query()->whereIn('id', $projects ?? [])->orderBy('id')->get() as $project) {
                $locked = ProjectLock::lock($project);
                if (ProjectSkill::query()->where('project_id', $locked->id)->where('skill_id', $skill->id)->doesntExist()) {
                    ProjectSkill::query()->create(['project_id' => $locked->id, 'skill_id' => $skill->id]);
                    SetProjectSkills::record(EventType::ProjectSkillEnabled, $actor, $locked, $skill);
                }
            }

            $current->update(['skill_id' => $skill->id, 'status' => SkillProposal::APPROVED, 'decided_by' => $actor->user->id, 'decided_at' => now()]);
            WithdrawQuestion::ofProposals($actor, [$current->id]);

            return $skill;
        }, 3);

        $skill->with_body = true;

        return $skill;
    }

    /**
     * The proposal read afresh under `lockForUpdate`, still open.
     *
     * @throws Problem 404, 409 `skill_proposal_closed`
     */
    public static function open(SkillProposal $proposal): SkillProposal
    {
        $current = SkillProposal::query()->lockForUpdate()->find($proposal->id) ?? throw Problem::notFound();
        if ($current->status !== SkillProposal::OPEN) {
            throw Problem::conflict('skill_proposal_closed', [], __('problem.detail.skill_proposal_closed', ['status' => $current->status]));
        }

        return $current;
    }
}
