<?php

namespace App\Models;

use Database\Factories\McpServerFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * An MCP server of the organization (WEBU-128, spec MCP-Server 4) the agents of the projects that switch it on get: of
 * the kind `http` (an address and headers) or `local` (a command, its arguments and environment variables), fixed once
 * created. Address, headers, arguments and variables are stored encrypted with APP_KEY and never leave the model by
 * toArray() or toJson(); `host` (HTTP) and `command` (local) are what is shown everywhere else, `value_names` the names
 * of the headers or variables.
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $kind
 * @property string|null $url
 * @property string|null $host
 * @property list<array{name: string, value: string}>|null $headers
 * @property string|null $command
 * @property list<string>|null $args
 * @property list<array{name: string, value: string}>|null $env
 * @property list<string> $value_names
 * @property bool $active
 * @property bool|null $enabled only where read with `withExists` (ListProjectMcpServers)
 * @property string $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'slug', 'kind', 'url', 'host', 'headers', 'command', 'args', 'env', 'value_names', 'active', 'created_by'])]
#[Hidden(['url', 'headers', 'args', 'env'])]
final class McpServer extends Model
{
    /** @use HasFactory<McpServerFactory> */
    use HasFactory, HasUlids;

    public const HTTP = 'http';

    public const LOCAL = 'local';

    /**
     * The headers (HTTP) or variables (local) with their values; `null` when they cannot be decrypted (a new APP_KEY).
     *
     * @return list<array{name: string, value: string}>|null
     */
    public function storedValues(): ?array
    {
        try {
            return $this->getAttribute($this->kind === self::HTTP ? 'headers' : 'env') ?? [];
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * The projects that switched it on (WEBU-130).
     *
     * @return BelongsToMany<Project, $this>
     */
    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class, 'project_mcp_servers');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'headers' => 'encrypted:array',
            'args' => 'encrypted:array',
            'env' => 'encrypted:array',
            'value_names' => 'array',
            'active' => 'bool',
        ];
    }
}
