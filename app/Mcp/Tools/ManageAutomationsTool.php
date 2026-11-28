<?php

namespace App\Mcp\Tools;

use App\Actions\Automations\SaveAutomation;
use App\Actions\Projects\GetProject;
use App\Http\Resources\AutomationResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ToolSchema;
use App\Mcp\Support\WriteTool;
use App\OpenApi\CatalogSchemas;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `manage-automations` (spec 6.2), the pair of `automations`: switches one automation of the organisation by its key
 * and sets its settings. A key that is none is 404 like over REST; org admins may switch.
 */
#[IsDestructive]
#[IsReadOnly(false)]
#[IsOpenWorld(false)]
final class ManageAutomationsTool extends WriteTool
{
    protected string $name = 'manage-automations';

    protected string $title = 'Manage automations';

    protected string $description = 'Switches an automation of the organisation, for every project (org admins).';

    protected function actions(): array
    {
        return [new McpAction(
            name: 'update',
            summary: 'Switches an automation on or off and sets its settings.',
            run: function (Actor $actor, McpArguments $args): McpResult {
                GetProject::run($actor, References::project($args->reference('project')));

                return McpResult::resource(new AutomationResource(SaveAutomation::run($actor, $args->reference('key'), $args->input())));
            },
            parameters: [
                'project' => ToolSchema::reference('project'),
                'key' => ToolSchema::reference('key'),
            ],
            input: CatalogSchemas::automation(),
            required: ['project', 'key', 'input'],
            twin: 'PUT projects/{project}/automations/{key}',
        )];
    }
}
