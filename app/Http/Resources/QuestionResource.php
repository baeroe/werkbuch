<?php

namespace App\Http\Resources;

use App\Models\Question;
use App\RichText\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A question at a work item (WEBU-244): the background as Markdown for its reader (Question::$rich_names) and as stored
 * Tiptap JSON, the form of the answer, the answer itself and whether its reader may answer (`answer_refusal`). It asks the database nothing: only after
 * GetQuestion::loaded() (K5).
 *
 * @mixin Question
 */
final class QuestionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Question $question */
        $question = $this->resource;

        return [
            'id' => $question->id,
            'work_item_id' => $question->work_item_id,
            'asked_by' => $question->asked_by,
            'addressee_id' => $question->addressee_id,
            'run_id' => $question->run_id,
            'summary' => $question->summary,
            'background' => $question->background === null ? null : Document::fromJson($question->background)->toMarkdown($question->rich_names),
            'background_json' => $question->background,
            // an option with an action says whether its reader may pick it (WEBU-258)
            'options' => array_map(fn (array $option) => isset($option['action']) ? [...self::skill($question, $option), 'refusal' => $question->action_refusal] : $option, $question->options ?? []),
            // an input that releases (WEBU-264) says it the same way
            'input' => isset($question->input['action']) ? [...$question->input, 'refusal' => $question->action_refusal] : $question->input,
            'state' => $question->state,
            'option_id' => $question->option_id,
            'value' => $question->value,
            'note' => $question->note,
            'answered_by' => $question->answered_by,
            'answer_refusal' => $question->answer_refusal,
            'answered_at' => $question->answered_at?->toJSON(),
            'withdrawn_at' => $question->withdrawn_at?->toJSON(),
            'created_at' => $question->created_at?->toJSON(),
        ];
    }

    /**
     * An `approve_skill` option names its projects by identifier, so the card shows what is switched on (WEBU-311); its
     * version (`description`, `body`) goes only to a person: a text no one approved reaches no other run.
     *
     * @param  array{id: string, label: string, action?: string, tag?: string, proposal_id?: string, project_ids?: list<string>, description?: string, body?: string, reason?: string}  $option
     * @return array<string, mixed>
     */
    private static function skill(Question $question, array $option): array
    {
        if (isset($option['project_ids'])) {
            $option['projects'] = array_map(fn (string $id) => $question->skill_projects[$id] ?? $id, $option['project_ids']);
        }

        return $question->skill_texts ? $option : array_diff_key($option, ['description' => true, 'body' => true]);
    }
}
