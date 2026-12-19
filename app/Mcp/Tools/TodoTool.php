<?php

namespace App\Mcp\Tools;

use App\Actions\Todo\ListTodo;
use App\Http\Resources\TodoEntryResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ReadTool;
use App\Support\Actor;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `todo` (WEBU-248): „Zu tun“ of the account of the token, as `GET /api/v1/todo` answers it. Questions are answered
 * through `manage-questions`.
 */
#[IsReadOnly]
#[IsOpenWorld(false)]
final class TodoTool extends ReadTool
{
    protected string $name = 'todo';

    protected string $title = 'To do';

    protected string $description = 'What waits for the account of the token: open questions to it, then open items an agent of it gave back, each oldest first. Answer a question with `manage-questions`.';

    protected function actions(): array
    {
        return [new McpAction(
            name: 'list',
            summary: 'What waits for the own account.',
            run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(TodoEntryResource::collection(ListTodo::run($actor))),
            twin: 'GET todo',
        )];
    }
}
