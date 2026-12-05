<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Organization;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * One MCP server of the organization (WEBU-128, org admins). Its values stay hidden in `toArray()`; who shows the
 * address and the arguments to an org admin reads them from the model.
 */
final class GetMcpServer
{
    use AsAction;

    /**
     * @throws Problem 403
     */
    public function handle(Actor $actor, McpServer $server): McpServer
    {
        Authorize::check($actor, 'manageMcpServers', Organization::class);

        return $server;
    }
}
