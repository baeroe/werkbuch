<?php

namespace App\Http\Controllers\Api;

use App\Actions\Questions\AnswerQuestion;
use App\Actions\Questions\AskQuestion;
use App\Actions\Questions\GetQuestion;
use App\Actions\Questions\ListQuestions;
use App\Actions\Questions\WithdrawQuestion;
use App\Http\Api\ApiList;
use App\Http\Api\Body;
use App\Http\Api\ListOf;
use App\Http\Controllers\Controller;
use App\Http\Resources\QuestionResource;
use App\Models\Question;
use App\Models\WorkItem;
use App\OpenApi\ContentSchemas;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The questions at work items (WEBU-244). `{item}` is bound by ULID or key, `{question}` by ULID (routes/api.php);
 * whether the account sees them and may answer or withdraw them, the actions decide.
 */
final class QuestionsController extends Controller
{
    /**
     * List the questions of a work item.
     *
     * Open, answered and withdrawn ones, oldest first (`cursor`, `per_page`); whoever sees the item.
     */
    #[ListOf(ListQuestions::class)]
    public function index(Request $request, WorkItem $item): JsonResponse
    {
        return ApiList::respond(ListQuestions::run(Actor::fromRequest($request), $item, $request->query()), QuestionResource::class);
    }

    /**
     * Ask a person a question at a work item.
     *
     * Whoever may change the item (`item.edit`), the token of a run too. 201 `{data: Question}`. An archived project or
     * item and a closed item are 409.
     */
    #[Body(ContentSchemas::class, 'question')]
    public function store(Request $request, WorkItem $item): JsonResponse
    {
        return (new QuestionResource(AskQuestion::run(Actor::fromRequest($request), $item, $request->all())))->response()->setStatusCode(201);
    }

    /**
     * Read a question.
     *
     * Whoever sees its item.
     */
    public function show(Request $request, Question $question): QuestionResource
    {
        return new QuestionResource(GetQuestion::run(Actor::fromRequest($request), $question));
    }

    /**
     * Answer a question.
     *
     * Its addressee or an org admin, never the token of a run (else 403 `question_addressee_only`). The answer to a secret
     * becomes the project variable `input.variable` and is never stored in the question; it needs the right to set the
     * variables of the project (else 403 `question_secret_forbidden`). A question that is not open is 409 `question_not_open`, one in an
     * archived project 409.
     */
    #[Body(ContentSchemas::class, 'answer')]
    public function answer(Request $request, Question $question): QuestionResource
    {
        return new QuestionResource(AnswerQuestion::run(Actor::fromRequest($request), $question, $request->all()));
    }

    /**
     * Withdraw a question.
     *
     * Its asker only. A question that is not open is 409 `question_not_open`, one in an archived project 409.
     */
    public function withdraw(Request $request, Question $question): QuestionResource
    {
        return new QuestionResource(WithdrawQuestion::run(Actor::fromRequest($request), $question));
    }
}
