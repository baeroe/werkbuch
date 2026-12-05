<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Project;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The MCP servers of a project (WEBU-130, spec MCP-Server 5), for its admins: every active server and every one switched
 * on in the project, by name, each with `enabled` (switched on here). Read as the models: who shows them names host or
 * command, never an address, an argument or a value.
 */
final class ListProjectMcpServers
{
    use AsAction;

    /**
     * @return Collection<int, McpServer>
     *
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Project|string $project): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'viewMcpServers', $project);

        $here = fn (Builder $query) => $query->where('projects.id', $project->id);

        return McpServer::query()
            ->withExists(['projects as enabled' => $here])
            ->where(fn (Builder $query) => $query->where('active', true)->orWhereHas('projects', $here))
            ->orderBy('name')->orderBy('id')
            ->get();
    }
}
