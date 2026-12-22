<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Access\Visibility;
use App\Actions\Agents\SetProjectVariables;
use App\Actions\Releases\PublishRelease;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemRelation;
use App\RichText\RichTextInput;
use App\Support\Actor;
use App\Support\ItemLock;
use App\Support\RichTextRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Asks a person a question at a work item (`POST /api/v1/work-items/{item}/questions`, WEBU-244, spec Zu tun 6.1):
 * whoever may change the item (`item.edit`, a run token too). The addressee is an active person who sees the project;
 * the answer takes 0 to 6 options and/or one input, at least one of them. An option may carry an action (`close`,
 * `retry`, WEBU-258; `release` with its `tag`, WEBU-264, and a `text` input may carry `release` too, not where a release PR carries the version, WEBU-289; `approve_skill` and `reject_skill` with an open `proposal_id`, WEBU-311) that AnswerQuestion does with the rights of whoever picks it. An input of the kind `secret` names the project
 * variable its answer is set to (`input.variable`, a name SetProjectVariables takes) and stands without options, so an
 * answered secret is always a variable set. An archived project or item and a closed item
 * take no question (409). A release question at an item whose last answered release question chose „Später“ (`later`)
 * less than a day ago is 409 `question_release_later`, unless a ticket was related to it since (WEBU-266). `question.asked` hangs on the item with `meta.question_id` and `meta.addressee_id`; a question
 * through the token of a run names it (`run_id`, never from the input).
 */
final class AskQuestion
{
    use AsAction;

    /** The keys of the body (the OpenAPI document names them, K15); others are passed over. */
    public const FIELDS = ['addressee_id', 'summary', 'background', 'background_json', 'options', 'input'];

    public const SUMMARY_MAX = 500;

    public const OPTIONS_MAX = 6;

    public const OPTION_ID = '/^[a-z0-9][a-z0-9_-]{0,31}$/';

    public const LABEL_MAX = 120;

    /** The input whose answer becomes the project variable `input.variable` and is never stored (WEBU-245). */
    public const SECRET = 'secret';

    /** The actions an option may carry: close the item, start its held strand again, tag a release, decide a skill proposal (AnswerQuestion). */
    public const ACTIONS = ['close', 'retry', self::RELEASE, self::APPROVE_SKILL, self::REJECT_SKILL];

    /** Approves the open proposal `proposal_id` (WEBU-311): in the manager's version (`description`, `body`) if given, switched on in `project_ids` if given. */
    public const APPROVE_SKILL = 'approve_skill';

    /** Rejects the open proposal `proposal_id` (WEBU-311) with the note of the answer, else the option's `reason`. */
    public const REJECT_SKILL = 'reject_skill';

    /** The keys an option keeps besides `id` and `label`. */
    private const OPTION_KEYS = ['action', 'tag', 'proposal_id', 'project_ids', 'description', 'body', 'reason'];

    /** The action that tags a release (WEBU-264): an option names its tag, a `text` input takes another one. */
    public const RELEASE = 'release';

    /** The option of a release question that puts it off (spec Zu tun 9): asking again waits `LATER_HOURS`, unless tickets come. */
    public const LATER = 'later';

    public const LATER_HOURS = 24;

    /** The kinds of the input. */
    public const INPUT_KINDS = ['text', 'textarea', self::SECRET];

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, WorkItem $item, array $input): Question
    {
        Authorize::check($actor, 'create', Question::class, $item);

        /** @var array{addressee_id: string, summary: string, options?: list<array{id: string, label: string, action?: string|null, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}>|null, input?: array{kind: string, label: string, variable?: string, action?: string|null}|null} $valid */
        $valid = Validator::make($input, [
            'addressee_id' => ['required', 'string'],
            'summary' => ['required', 'string', 'max:'.self::SUMMARY_MAX],
            'options' => ['nullable', 'list', 'max:'.self::OPTIONS_MAX, 'prohibited_if:input.kind,'.self::SECRET],
            'options.*' => ['array:id,label,'.implode(',', self::OPTION_KEYS)],
            'options.*.id' => ['required', 'string', 'regex:'.self::OPTION_ID, 'distinct'],
            'options.*.label' => ['required', 'string', 'max:'.self::LABEL_MAX],
            'options.*.action' => ['nullable', 'string', Rule::in(self::ACTIONS)],
            'options.*.tag' => ['required_if:options.*.action,'.self::RELEASE, 'prohibited_unless:options.*.action,'.self::RELEASE, 'string', 'max:255'],
            'options.*.proposal_id' => ['required_if:options.*.action,'.self::APPROVE_SKILL.','.self::REJECT_SKILL, 'prohibited_unless:options.*.action,'.self::APPROVE_SKILL.','.self::REJECT_SKILL, 'string', 'ulid'],
            'options.*.project_ids' => ['prohibited_unless:options.*.action,'.self::APPROVE_SKILL, 'list', 'min:1', 'max:100'],
            'options.*.project_ids.*' => ['string'],
            'options.*.description' => ['prohibited_unless:options.*.action,'.self::APPROVE_SKILL, 'string', 'filled', 'max:'.Skill::DESCRIPTION_MAX],
            'options.*.body' => ['prohibited_unless:options.*.action,'.self::APPROVE_SKILL, 'string', 'filled', 'max:'.Skill::BODY_MAX],
            'options.*.reason' => ['prohibited_unless:options.*.action,'.self::REJECT_SKILL, 'string', 'filled', 'max:'.SkillProposal::REASON_MAX],
            'input' => ['nullable', 'array:kind,label,variable,action', 'required_array_keys:kind,label'],
            'input.action' => ['nullable', 'string', Rule::in([self::RELEASE]), 'prohibited_unless:input.kind,text'],
            'input.kind' => ['required_with:input', 'string', Rule::in(self::INPUT_KINDS)],
            'input.label' => ['required_with:input', 'string', 'max:'.self::LABEL_MAX],
            'input.variable' => ['required_if:input.kind,'.self::SECRET, 'prohibited_unless:input.kind,'.self::SECRET, 'string', 'regex:'.SetProjectVariables::NAME, 'not_regex:'.SetProjectVariables::RESERVED],
        ], [
            'options.*.id.regex' => __('field.question.option_id'),
            'options.*.action.in' => __('field.question.action', ['allowed' => implode(', ', self::ACTIONS)]),
            'input.kind.in' => __('field.question.input_kind', ['allowed' => implode(', ', self::INPUT_KINDS)]),
            'options.prohibited_if' => __('field.question.secret_alone'),
            'input.variable.required_if' => __('field.question.variable_required'),
            'input.variable.prohibited_unless' => __('field.question.variable_secret_only'),
            'input.variable.regex' => __('field.variable.name_invalid', ['max' => SetProjectVariables::NAME_MAX]),
            'input.variable.not_regex' => __('field.variable.name_reserved'),
            'options.*.tag.required_if' => __('field.question.tag_required'),
            'options.*.tag.prohibited_unless' => __('field.question.tag_release_only'),
            'options.*.proposal_id' => __('field.question.proposal_unknown'),
            'options.*.proposal_id.prohibited_unless' => __('field.question.skill_only'),
            'options.*.project_ids.prohibited_unless' => __('field.question.skill_only'),
            'options.*.description.prohibited_unless' => __('field.question.skill_only'),
            'options.*.body.prohibited_unless' => __('field.question.skill_only'),
            'options.*.reason.prohibited_unless' => __('field.question.skill_only'),
            'input.action.in' => __('field.question.input_action'),
            'input.action.prohibited_unless' => __('field.question.input_action'),
        ])->validate();

        $options = array_map(fn (array $option) => array_filter(['id' => $option['id'], 'label' => trim($option['label']), 'action' => $option['action'] ?? null, 'tag' => $option['tag'] ?? null,
            'proposal_id' => $option['proposal_id'] ?? null, 'project_ids' => $option['project_ids'] ?? null, 'description' => $option['description'] ?? null,
            'body' => $option['body'] ?? null, 'reason' => $option['reason'] ?? null], fn ($value) => $value !== null), $valid['options'] ?? []);
        $form = isset($valid['input']) ? ['kind' => $valid['input']['kind'], 'label' => trim($valid['input']['label']),
            ...(isset($valid['input']['variable']) ? ['variable' => $valid['input']['variable']] : []),
            ...(isset($valid['input']['action']) ? ['action' => $valid['input']['action']] : [])] : null;
        if ($options === [] && $form === null) {
            throw ValidationException::withMessages(['options' => __('field.question.form_required')]);
        }
        self::checkTags($item, $options, $form);
        $options = self::checkSkills($actor, $options);
        $addressee = User::query()->find($valid['addressee_id']);
        if ($addressee === null || ! self::addressable($addressee, $item)) {
            throw ValidationException::withMessages(['addressee_id' => __('field.question.addressee')]);
        }
        // reading Markdown is the expensive step: never under a lock
        /** @var array<string, mixed> $input */
        $background = RichTextInput::from($input, 'background', RichTextRules::context($item->project, $actor->user, null));

        $question = DB::transaction(function () use ($actor, $item, $valid, $options, $form, $addressee, $background): Question {
            $locked = ItemLock::take($item);
            ItemLock::refuseArchived($locked);
            if ($locked->closed_at !== null) {
                throw Problem::conflict('item_closed', [], __('problem.detail.question_item_closed', ['key' => $locked->key]));
            }
            $until = self::releases($options, $form) ? self::laterUntil($locked) : null;
            if ($until !== null) {
                throw Problem::conflict('question_release_later', [], __('problem.detail.question_release_later', ['key' => $locked->key, 'until' => $until->toJSON()]));
            }

            $question = Question::query()->create([
                'work_item_id' => $locked->id,
                // werkbuch itself (an automation, a failed release) asks without an asker
                'asked_by' => $actor->via === Actor::VIA_AUTOMATION ? null : $actor->user->id,
                'addressee_id' => $addressee->id,
                'run_id' => $actor->token?->agent_run_id,
                'summary' => trim($valid['summary']),
                'background' => $background?->toJson(),
                'options' => $options,
                'input' => $form,
                'state' => Question::OPEN,
            ]);
            EventRecorder::record(EventType::QuestionAsked, $actor, $locked, $locked->project, null, ['question_id' => $question->id, 'addressee_id' => $addressee->id]);

            return $question;
        }, 3);

        return GetQuestion::loaded($question, $actor->user);
    }

    /** Whether a person may be asked at the item: active and seeing its project. */
    public static function addressable(User $user, WorkItem $item): bool
    {
        return $user->isPerson() && $user->disabled_at === null && Visibility::roleIn($user, $item->project) !== null;
    }

    /**
     * Until when a release question at the item waits (WEBU-266): a day after its last answered release question chose
     * `later`; null when that is not so, the day is over, or a ticket was related to the item since, its second included, as relations keep whole seconds (the sync of release
     * tickets relates every new one). An approval that did nothing or failed is the last answer then and holds nothing.
     */
    public static function laterUntil(WorkItem $item): ?CarbonImmutable
    {
        $last = Question::query()->where('work_item_id', $item->id)->where('state', Question::ANSWERED)->orderByDesc('answered_at')->orderByDesc('id')->get()
            ->first(fn (Question $question) => self::releases($question->options ?? [], $question->input));
        if ($last?->option_id !== self::LATER || $last->answered_at === null) {
            return null;
        }
        $until = CarbonImmutable::parse($last->answered_at)->addHours(self::LATER_HOURS);
        $grown = WorkItemRelation::query()->where('type_id', RelationType::query()->where('built_in', 'relates')->value('id'))
            ->where(fn ($query) => $query->where('source_id', $item->id)->orWhere('target_id', $item->id))->where('created_at', '>=', $last->answered_at)->exists();

        return $until->isFuture() && ! $grown ? $until : null;
    }

    /**
     * Whether a question releases: an option or the input carries `release`.
     *
     * @param  array<array-key, mixed>  $options
     * @param  array<array-key, mixed>|null  $form
     */
    private static function releases(array $options, ?array $form): bool
    {
        return in_array(self::RELEASE, [...array_column($options, 'action'), $form['action'] ?? null], true);
    }

    /**
     * A skill action (WEBU-311) is asked only by a person or the round of the manager: a work or a review could otherwise put a text
     * nobody read before an org admin who picks it (403 `agent_forbidden`). It names an open proposal, and the projects of an
     * approval exist and are live; they are kept by ULID.
     *
     * @param  list<array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}>  $options
     * @return list<array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}>
     *
     * @throws ValidationException
     * @throws Problem
     */
    private static function checkSkills(Actor $actor, array $options): array
    {
        $skills = array_intersect([self::APPROVE_SKILL, self::REJECT_SKILL], array_column($options, 'action')) !== [];
        if ($skills && ! $actor->user->isPerson() && ! RunTokenGuard::isRound($actor)) {
            throw Problem::forbidden(__('problem.detail.question_skill_asker'), 'agent_forbidden');
        }
        $errors = [];
        foreach ($options as $index => $option) {
            if (isset($option['proposal_id']) && SkillProposal::query()->whereKey(strtolower($option['proposal_id']))->where('status', SkillProposal::OPEN)->doesntExist()) {
                $errors["options.{$index}.proposal_id"] = __('field.question.proposal_unknown');
            }
            if (isset($option['proposal_id'])) {
                $options[$index]['proposal_id'] = strtolower($option['proposal_id']);
            }
            foreach ($option['project_ids'] ?? [] as $i => $ref) {
                $project = Project::findByReference($ref);
                if ($project === null || $project->archived_at !== null || $project->deleting_at !== null) {
                    $errors["options.{$index}.project_ids.{$i}"] = __('field.question.project_unknown');
                } else {
                    $options[$index]['project_ids'][$i] = $project->id;
                }
            }
            if (isset($option['project_ids'])) {
                // `distinct` would compare across all options; a project named twice in one option counts once
                $options[$index]['project_ids'] = array_values(array_unique($options[$index]['project_ids'] ?? []));
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $options;
    }

    /**
     * A release (WEBU-264) is asked only in a project that releases by tag, and every tag of an option matches its patterns.
     *
     * @param  list<array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}>  $options
     * @param  array{kind: string, label: string, variable?: string, action?: string}|null  $form
     *
     * @throws ValidationException
     */
    private static function checkTags(WorkItem $item, array $options, ?array $form): void
    {
        $errors = [];
        foreach ($options as $index => $option) {
            $error = isset($option['tag']) ? PublishRelease::tagError($item->project, $option['tag']) : null;
            if ($error !== null) {
                $errors["options.{$index}.tag"] = $error;
            }
        }
        if (isset($form['action']) && ($error = PublishRelease::tagError($item->project, null, true)) !== null) {
            $errors['input.action'] = $error;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
