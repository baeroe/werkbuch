<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Actions\Agents\AwaitAnswer;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Question;
use App\Support\Actor;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Answers an open question (`POST /api/v1/questions/{question}/answer`, WEBU-244, spec Zu tun 6.1): its addressee or an
 * org admin, never through the token of a run (RunTokenGuard). The answer is one of the options (`option_id`) and/or
 * the input (`value`), as the question offers them, at least one, and an optional `note`. A question that is no longer
 * open is 409 `question_not_open`, one in an archived project 409 `project_archived`. `question.answered` hangs on the item with `meta.question_id` and `meta.option_id`,
 * never the value. The strand of the agent that asked stops waiting (AwaitAnswer); the answer wakes it after the commit
 * (FollowEvent, cause `answer`).
 */
final class AnswerQuestion
{
    use AsAction;

    /** The keys of the body (the OpenAPI document names them, K15); others are passed over. */
    public const FIELDS = ['option_id', 'value', 'note'];

    /** The longest value by the kind of the input. */
    public const VALUE_MAX = ['text' => 500, 'textarea' => 10000];

    public const NOTE_MAX = 1000;

    /**
     * @param  array<array-key, mixed>  $input
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, Question $question, array $input): Question
    {
        Authorize::check($actor, 'answer', $question);

        $options = array_column($question->options ?? [], 'id');
        $kind = $question->input['kind'] ?? null;
        /** @var array{option_id?: string|null, value?: string|null, note?: string|null} $valid */
        $valid = Validator::make($input, [
            'option_id' => $options === [] ? ['prohibited'] : ['nullable', 'string', Rule::in($options)],
            'value' => $kind === null ? ['prohibited'] : ['nullable', 'string', 'max:'.self::VALUE_MAX[$kind]],
            'note' => ['nullable', 'string', 'max:'.self::NOTE_MAX],
        ], [
            'option_id.prohibited' => __('field.question.no_options'),
            'option_id.in' => __('field.question.option_unknown', ['allowed' => implode(', ', $options)]),
            'value.prohibited' => __('field.question.no_input'),
        ])->validate();

        $optionId = $valid['option_id'] ?? null;
        $value = isset($valid['value']) && trim($valid['value']) !== '' ? $valid['value'] : null;
        if ($optionId === null && $value === null) {
            throw ValidationException::withMessages([$options === [] ? 'value' : 'option_id' => __('field.question.answer_required')]);
        }
        $note = isset($valid['note']) && trim($valid['note']) !== '' ? trim($valid['note']) : null;

        return DB::transaction(function () use ($actor, $question, $optionId, $value, $note): Question {
            $locked = ItemLock::take($question->workItem);
            ItemLock::refuseArchived($locked);
            $fresh = self::open($question);

            $fresh->forceFill([
                'state' => Question::ANSWERED, 'option_id' => $optionId, 'value' => $value, 'note' => $note,
                'answered_by' => $actor->user->id, 'answered_at' => $fresh->freshTimestamp(),
            ])->save();
            AwaitAnswer::release($fresh);
            EventRecorder::record(EventType::QuestionAnswered, $actor, $locked, $locked->project, null, ['question_id' => $fresh->id, 'option_id' => $optionId]);

            return GetQuestion::loaded($fresh, $actor->user);
        }, 3);
    }

    /**
     * The question as it is now under the lock of its item, while it is open.
     *
     * @throws Problem 409 `question_not_open`
     */
    public static function open(Question $question): Question
    {
        $fresh = Question::query()->lockForUpdate()->findOrFail($question->id);
        if ($fresh->state !== Question::OPEN) {
            throw Problem::conflict('question_not_open', [], __('problem.detail.question_not_open'));
        }

        return $fresh;
    }
}
