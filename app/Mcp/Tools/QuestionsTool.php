<?php

namespace App\Mcp\Tools;

use App\Actions\Questions\GetQuestion;
use App\Actions\Questions\ListQuestions;
use App\Http\Resources\QuestionResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ReadTool;
use App\Mcp\Support\ToolSchema;
use App\Models\Question;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `questions` (WEBU-244): the questions at a work item, oldest first, a page at a time, and one question. The writes are
 * `manage-questions`.
 */
#[IsReadOnly]
#[IsOpenWorld(false)]
final class QuestionsTool extends ReadTool
{
    protected string $name = 'questions';

    protected string $title = 'Questions';

    protected string $description = 'Reads the questions at a work item (open, answered, withdrawn), oldest first; the background as Markdown.';

    protected function actions(): array
    {
        $list = ToolSchema::list(ListQuestions::spec());

        return [
            new McpAction(
                name: 'list',
                summary: 'A page of the questions of an item.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListQuestions::run($actor, References::item($args->reference('item')), $args->query(array_keys($list))), QuestionResource::class),
                parameters: ['item' => ToolSchema::reference('item'), ...$list],
                required: ['item'],
                twin: 'GET work-items/{item}/questions',
            ),
            new McpAction(
                name: 'get',
                summary: 'One question.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new QuestionResource(GetQuestion::run($actor, References::ulid(Question::class, $args->reference('question'))))),
                parameters: ['question' => ToolSchema::reference('question')],
                required: ['question'],
                twin: 'GET questions/{question}',
            ),
        ];
    }
}
