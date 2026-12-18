<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Access\Visibility;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use App\RichText\RichTextInput;
use App\Support\Actor;
use App\Support\ItemLock;
use App\Support\RichTextRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Asks a person a question at a work item (`POST /api/v1/work-items/{item}/questions`, WEBU-244, spec Zu tun 6.1):
 * whoever may change the item (`item.edit`, a run token too). The addressee is an active person who sees the project;
 * the answer takes 0 to 6 options and/or one input, at least one of them. An archived project or item and a closed item
 * take no question (409). `question.asked` hangs on the item with `meta.question_id` and `meta.addressee_id`; a question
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

    /** The kinds of the input; WEBU-245 adds `secret`. */
    public const INPUT_KINDS = ['text', 'textarea'];

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, WorkItem $item, array $input): Question
    {
        Authorize::check($actor, 'create', Question::class, $item);

        /** @var array{addressee_id: string, summary: string, options?: list<array{id: string, label: string}>|null, input?: array{kind: string, label: string}|null} $valid */
        $valid = Validator::make($input, [
            'addressee_id' => ['required', 'string'],
            'summary' => ['required', 'string', 'max:'.self::SUMMARY_MAX],
            'options' => ['nullable', 'list', 'max:'.self::OPTIONS_MAX],
            'options.*' => ['array:id,label'],
            'options.*.id' => ['required', 'string', 'regex:'.self::OPTION_ID, 'distinct'],
            'options.*.label' => ['required', 'string', 'max:'.self::LABEL_MAX],
            'input' => ['nullable', 'array:kind,label', 'required_array_keys:kind,label'],
            'input.kind' => ['required_with:input', 'string', Rule::in(self::INPUT_KINDS)],
            'input.label' => ['required_with:input', 'string', 'max:'.self::LABEL_MAX],
        ], [
            'options.*.id.regex' => __('field.question.option_id'),
            'input.kind.in' => __('field.question.input_kind', ['allowed' => implode(', ', self::INPUT_KINDS)]),
        ])->validate();

        $options = array_map(fn (array $option) => ['id' => $option['id'], 'label' => trim($option['label'])], $valid['options'] ?? []);
        $form = isset($valid['input']) ? ['kind' => $valid['input']['kind'], 'label' => trim($valid['input']['label'])] : null;
        if ($options === [] && $form === null) {
            throw ValidationException::withMessages(['options' => __('field.question.form_required')]);
        }
        $addressee = User::query()->find($valid['addressee_id']);
        if ($addressee === null || ! $addressee->isPerson() || $addressee->disabled_at !== null || Visibility::roleIn($addressee, $item->project) === null) {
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

            $question = Question::query()->create([
                'work_item_id' => $locked->id,
                'asked_by' => $actor->user->id,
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
}
