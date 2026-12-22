<?php

namespace App\Mcp\Tools;

use App\Actions\Questions\AnswerQuestion;
use App\Actions\Questions\AskQuestion;
use App\Actions\Questions\WithdrawQuestion;
use App\Http\Resources\QuestionResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ToolSchema;
use App\Mcp\Support\WriteTool;
use App\Models\Question;
use App\OpenApi\ContentSchemas;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `manage-questions` (WEBU-244), the pair of `questions`: ask a person at a work item, answer a question, withdraw the
 * own one. The token of a run asks and withdraws, it never answers.
 */
#[IsDestructive]
#[IsReadOnly(false)]
#[IsOpenWorld(false)]
final class ManageQuestionsTool extends WriteTool
{
    protected string $name = 'manage-questions';

    protected string $title = 'Manage questions';

    protected string $description = 'Asks a person a question at a work item (options and/or an input), answers one (its addressee or an org admin) '
        .'or withdraws the own one. An option may carry an action (`close` closes the item, `retry` starts its held strand again, `approve_skill`/`reject_skill` decide a skill proposal): '
        .'werkbuch does it with the rights of whoever picks it, so ask for what your own token may not do.';

    protected function actions(): array
    {
        $question = ['question' => ToolSchema::reference('question')];

        return [
            new McpAction(
                name: 'ask',
                summary: 'Asks a person a question at an item.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new QuestionResource(AskQuestion::run($actor, References::item($args->reference('item')), $args->input()))),
                parameters: ['item' => ToolSchema::reference('item')],
                input: ContentSchemas::question(),
                required: ['item', 'input'],
                twin: 'POST work-items/{item}/questions',
            ),
            new McpAction(
                name: 'answer',
                summary: 'Answers an open question.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new QuestionResource(AnswerQuestion::run($actor, self::question($args), $args->input()))),
                parameters: $question,
                input: ContentSchemas::answer(),
                required: ['question', 'input'],
                twin: 'POST questions/{question}/answer',
            ),
            new McpAction(
                name: 'withdraw',
                summary: 'Withdraws the own open question.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new QuestionResource(WithdrawQuestion::run($actor, self::question($args)))),
                parameters: $question,
                required: ['question'],
                twin: 'POST questions/{question}/withdraw',
            ),
        ];
    }

    private static function question(McpArguments $args): Question
    {
        return References::ulid(Question::class, $args->reference('question'));
    }
}
