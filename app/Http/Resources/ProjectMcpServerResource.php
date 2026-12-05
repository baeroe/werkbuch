<?php

namespace App\Http\Resources;

use App\Models\McpServer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An MCP server as the admins of a project see it (WEBU-130, spec MCP-Server 5): name, short name, kind, host or
 * command, whether it is active and whether the project switched it on; never the address, an argument or a value.
 *
 * @mixin McpServer
 */
final class ProjectMcpServerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var McpServer $server */
        $server = $this->resource;

        return [
            'id' => $server->id,
            'name' => $server->name,
            'slug' => $server->slug,
            'kind' => $server->kind,
            'host' => $server->host,
            'command' => $server->command,
            'active' => $server->active,
            'enabled' => (bool) $server->enabled,
        ];
    }
}
