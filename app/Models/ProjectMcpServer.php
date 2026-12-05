<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An MCP server switched on in a project (WEBU-130, spec MCP-Server 5): every run of the project gets it while it is
 * active. Only org admins switch it on (SetProjectMcpServers); deleting the server or the project removes the row.
 *
 * @property string $id
 * @property string $project_id
 * @property string $mcp_server_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['project_id', 'mcp_server_id'])]
final class ProjectMcpServer extends Model
{
    use HasUlids;
}
