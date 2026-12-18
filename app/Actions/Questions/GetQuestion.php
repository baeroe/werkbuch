<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Question;
use App\Models\User;
use App\Support\Actor;
use App\Support\ReaderNames;
use Illuminate\Database\Eloquent\Collection;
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
     * (ReaderNames), with a fixed number of queries.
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
        $all->each(fn (Question $question) => $question->rich_names = $names);

        return $questions;
    }
}
