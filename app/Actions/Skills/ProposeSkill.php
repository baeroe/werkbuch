<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Actions\Questions\WithdrawQuestion;
use App\Domain\Agents\RunType;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\Organization;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\Actor;
use App\Support\CatalogInput;
use App\Support\CatalogLock;
use App\Support\Ids;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * An agent proposes a skill through the token of a run of the kind work (WEBU-168, spec Skills 5): a new one (`name`)
 * or a new description and text of one switched on in the project of its run (`skill_id`), always with the reason. A
 * review may not (403 `agent_forbidden`); org admins may (any skill, without run), people else not. The proposal
 * remembers run, item and project and changes nothing a run gets. Under the catalog lock an open proposal of the same
 * name becomes `replaced` and the open questions about it are withdrawn (WEBU-311); the event names the skill, never description or text.
 */
final class ProposeSkill
{
    use AsAction;

    /**
     * @param  array<array-key, mixed>  $input  `skill_id` or `name`, `description`, `body`, `reason`
     *
     * @throws Problem 403
     * @throws ValidationException
     */
    public function handle(Actor $actor, array $input): SkillProposal
    {
        $run = null;
        if (RunTokenGuard::isRunToken($actor)) {
            $run = AgentRun::query()->findOrFail($actor->token?->agent_run_id);
            if ($run->type !== RunType::Work) {
                RunTokenGuard::refuse($actor);
            }
        } else {
            Authorize::check($actor, 'manageSkills', Organization::class);
        }
        $valid = self::validate($input);

        $proposal = DB::transaction(function () use ($actor, $run, $valid): SkillProposal {
            CatalogLock::take();
            if (isset($valid['skill_id'])) {
                $skill = ($run?->project_id === null ? Skill::query() : Skill::ofRunsIn($run->project_id))->whereKey($valid['skill_id'])->sharedLock()->first()
                    ?? throw ValidationException::withMessages(['skill_id' => __('field.skill_proposal.skill_unknown')]);
                $name = $skill->name;
            } else {
                $skill = null;
                $name = $valid['name'] ?? '';
                if (Skill::query()->where('name', $name)->exists()) {
                    throw ValidationException::withMessages(['name' => __('field.skill_proposal.name_taken')]);
                }
            }

            $replaced = array_values(SkillProposal::query()->where('status', SkillProposal::OPEN)->where('name', $name)->lockForUpdate()->get()->map(fn (SkillProposal $open) => $open->id)->all());
            SkillProposal::query()->whereKey($replaced)->update(['status' => SkillProposal::REPLACED]);
            WithdrawQuestion::ofProposals($actor, $replaced);

            $proposal = SkillProposal::query()->create([
                'skill_id' => $skill?->id, 'name' => $name, 'description' => $valid['description'], 'body' => $valid['body'],
                'reason' => $valid['reason'], 'status' => SkillProposal::OPEN, 'agent_run_id' => $run?->id, 'work_item_id' => $run?->work_item_id,
                'project_id' => $run?->project_id, 'proposed_by' => $actor->user->id,
            ]);
            EventRecorder::record(EventType::SkillProposed, $actor, $proposal, null, meta: [...self::names($proposal), 'replaced' => $replaced]);

            return $proposal;
        }, 3);

        $proposal->with_body = true;

        return $proposal;
    }

    /**
     * What every event of a proposal names: never description, text or reason.
     *
     * @return array{name: string, skill_id: string|null}
     */
    public static function names(SkillProposal $proposal): array
    {
        return ['name' => $proposal->name, 'skill_id' => $proposal->skill_id];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array{skill_id?: string, name?: string, description: string, body: string, reason: string}
     *
     * @throws ValidationException
     */
    private static function validate(array $input): array
    {
        $input = CatalogInput::trim($input, ['name', 'description', 'reason']);
        if (array_key_exists('skill_id', $input)) {
            $input['skill_id'] = Ids::normalize($input['skill_id']);
        }
        $text = fn (int $max) => ['required', 'filled', 'string', 'max:'.$max];

        /** @var array{skill_id?: string, name?: string, description: string, body: string, reason: string} */
        return Validator::make($input, [
            'skill_id' => ['sometimes', 'string', 'ulid'],
            'name' => ['required_without:skill_id', 'prohibits:skill_id', 'string', 'max:'.Skill::NAME_MAX, 'regex:/^[a-z0-9-]+\z/'],
            'description' => $text(Skill::DESCRIPTION_MAX),
            'body' => $text(Skill::BODY_MAX),
            'reason' => $text(SkillProposal::REASON_MAX),
        ], [
            '*.required' => __('field.required'),
            'name.required_without' => __('field.skill_proposal.name_or_skill'),
            'name.prohibits' => __('field.skill_proposal.name_or_skill'),
            'skill_id' => __('field.skill_proposal.skill_unknown'),
            'name' => __('field.skill.name_invalid', ['max' => Skill::NAME_MAX]),
            'description' => __('field.skill.description_invalid', ['max' => Skill::DESCRIPTION_MAX]),
            'body' => __('field.skill.body_invalid', ['max' => Skill::BODY_MAX]),
            'reason' => __('field.skill_proposal.reason_invalid', ['max' => SkillProposal::REASON_MAX]),
        ])->validate();
    }
}
