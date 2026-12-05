<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Project;
use App\Models\ProjectMcpServer;
use App\Support\Actor;
use App\Support\Ids;
use App\Support\ProjectLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Sets which MCP servers a project switches on, as a whole (WEBU-130, spec MCP-Server 5): `mcp_server_ids`, the list of
 * every server switched on (empty: none). Org admins only, also in a project they did not create; the route takes only
 * the session. Under the lock of the project, the servers named read in share mode (a deletion waits, or a server
 * deleted meanwhile is 422). Each server switched on or off writes its own event on the project, naming the server by
 * name, short name and host or command, never a value (spec MCP-Server 7).
 */
final class SetProjectMcpServers
{
    use AsAction;

    /** What an event names of a server. */
    private const SHOWN = ['name', 'slug', 'kind', 'host', 'command'];

    /**
     * @param  array<array-key, mixed>  $input  `mcp_server_ids`
     * @return Collection<int, McpServer> the servers of the project afterwards (ListProjectMcpServers)
     *
     * @throws Problem 403, 404
     * @throws ValidationException
     */
    public function handle(Actor $actor, Project|string $project, array $input): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'manageMcpServers', $project);

        /** @var array{mcp_server_ids: list<string>} $valid */
        $valid = Validator::make(Ids::normalize($input), [
            'mcp_server_ids' => ['present', 'array', 'list'],
            'mcp_server_ids.*' => ['string', 'ulid', 'distinct'],
        ], [
            '*.present' => __('field.required'),
            'mcp_server_ids' => __('field.mcp_server_ids.invalid'),
            'mcp_server_ids.*' => __('field.mcp_server_ids.invalid'),
        ])->validate();
        $wanted = $valid['mcp_server_ids'];

        DB::transaction(function () use ($actor, $project, $wanted): void {
            $locked = ProjectLock::lock($project);
            $found = McpServer::query()->whereIn('id', $wanted)->sharedLock()->get()->keyBy('id');
            $servers = [];
            foreach ($wanted as $i => $id) {
                $servers[$id] = $found->get($id) ?? throw ValidationException::withMessages(["mcp_server_ids.{$i}" => __('field.mcp_server_ids.unknown')]);
            }

            $before = ProjectMcpServer::query()->where('project_id', $locked->id)->pluck('mcp_server_id')->all();
            foreach (array_diff($wanted, $before) as $id) {
                ProjectMcpServer::query()->create(['project_id' => $locked->id, 'mcp_server_id' => $id]);
                self::record(EventType::ProjectMcpServerEnabled, $actor, $locked, $servers[$id]);
            }

            $off = array_values(array_diff($before, $wanted));
            if ($off !== []) {
                $gone = McpServer::query()->whereIn('id', $off)->orderBy('name')->get();
                ProjectMcpServer::query()->where('project_id', $locked->id)->whereIn('mcp_server_id', $off)->delete();
                $gone->each(fn (McpServer $server) => self::record(EventType::ProjectMcpServerDisabled, $actor, $locked, $server));
            }
        }, 3);

        return ListProjectMcpServers::run($actor, $project);
    }

    private static function record(EventType $type, Actor $actor, Project $project, McpServer $server): void
    {
        EventRecorder::record($type, $actor, $project, $project, meta: ['mcp_server_id' => $server->id, ...$server->only(self::SHOWN)]);
    }
}
