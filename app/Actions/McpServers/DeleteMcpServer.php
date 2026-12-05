<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Organization;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Deletes an MCP server of the organization (WEBU-128, org admins); the next run no longer gets it. Read afresh under
 * `lockForUpdate`: a second deletion finds it gone (404, no second event). The event names it in `meta` (name, short
 * name, host or command), never a value.
 */
final class DeleteMcpServer
{
    use AsAction;

    /**
     * @throws Problem 403, or 404 for a server deleted meanwhile
     */
    public function handle(Actor $actor, McpServer $server): void
    {
        Authorize::check($actor, 'manageMcpServers', Organization::class);

        DB::transaction(function () use ($actor, $server): void {
            $current = McpServer::query()->lockForUpdate()->find($server->id) ?? throw Problem::notFound();

            EventRecorder::record(EventType::McpServerDeleted, $actor, $current, null, meta: $current->only(['name', 'slug', 'kind', 'host', 'command']));
            $current->delete();
        });
    }
}
