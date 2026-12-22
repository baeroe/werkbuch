<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Support\Actor;
use App\Support\ReaderNames;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * One question (`GET /api/v1/questions/{question}`) for whoever sees its item; everybody else gets the 404 of an
 * unknown one.
 */
final class GetQuestion
{
    use AsAction;

    /**
     * @throws Problem
     */
    public function handle(Actor $actor, Question $question): Question
    {
        Authorize::check($actor, 'view', $question);

        return self::loaded($question, $actor->user);
    }

    /**
     * Loads what QuestionResource reads for its reader, for one question or a page: the names of the backgrounds
     * (ReaderNames), whether the reader may answer (QuestionPolicy::answer) and pick an option with an action (`act`), the projects of the
     * skill options (WEBU-311), with a fixed number of queries.
     *
     * @template T of Collection<int, Question>|Question
     *
     * @param  T  $questions
     * @return T
     */
    public static function loaded(Collection|Question $questions, User $reader): Collection|Question
    {
        $all = $questions instanceof Question ? $questions->newCollection([$questions]) : $questions;
        $names = ReaderNames::of($all->map(fn (Question $question) => $question->background)->filter()->all(), $reader);
        $all->loadMissing('workItem.project');
        $projects = Project::query()->whereIn('id', $all->flatMap(fn (Question $question) => array_merge(...array_column($question->options ?? [], 'project_ids')))->unique()->values()->all())->pluck('identifier', 'id')->all();
        $all->each(function (Question $question) use ($names, $reader, $projects): void {
            $question->skill_projects = $projects;
            $question->skill_texts = $reader->isPerson();
            $question->rich_names = $names;
            $refusal = Gate::forUser($reader)->inspect('answer', $question);
            $question->answer_refusal = $refusal->allowed() ? null : (is_string($refusal->code()) ? $refusal->code() : 'forbidden');
            $act = Gate::forUser($reader)->inspect('act', $question);
            $question->action_refusal = $act->allowed() ? null : (is_string($act->code()) ? $act->code() : 'question_action_forbidden');
        });

        return $questions;
    }
}
