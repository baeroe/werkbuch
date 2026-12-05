<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Organization;
use App\Support\Actor;
use App\Support\ListQuery;
use App\Support\ListResult;
use App\Support\ListSpec;
use App\Support\PageArgs;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The MCP servers of the organization (WEBU-128, org admins), by name.
 */
final class ListMcpServers
{
    use AsAction;

    /** The rules of the list (A386). */
    public static function spec(): ListSpec
    {
        return new ListSpec(sorts: ['name' => 'mcp_servers.name', 'slug' => 'mcp_servers.slug', 'created_at' => 'mcp_servers.id'], default: ['name']);
    }

    /**
     * @param  array<array-key, mixed>  $input  `sort`, `cursor`, `per_page`
     * @return ListResult<McpServer>
     *
     * @throws Problem 403
     * @throws ValidationException
     */
    public function handle(Actor $actor, array $input): ListResult
    {
        Authorize::check($actor, 'manageMcpServers', Organization::class);

        [$query, $signature] = ListQuery::apply(McpServer::query(), $input, self::spec());

        return ListResult::of($query, PageArgs::from($input), $signature);
    }
}
