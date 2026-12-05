<?php

namespace App\Http\Resources;

use App\Models\McpServer;
use App\Models\PersonalAccessToken;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An MCP server of the organization (WEBU-129, spec MCP-Server 4 and 7): never a value of a header or variable, only
 * their names (`value_names`). The whole address and the arguments only in the session of the interface (the form of
 * the org admin); every token, MCP too, gets `null` there and reads the host or the command. A field a new APP_KEY no
 * longer decrypts is `null` as well.
 *
 * @mixin McpServer
 */
final class McpServerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var McpServer $server */
        $server = $this->resource;
        $session = ! $request->user()?->currentAccessToken() instanceof PersonalAccessToken;

        return [
            'id' => $server->id,
            'name' => $server->name,
            'slug' => $server->slug,
            'kind' => $server->kind,
            'active' => $server->active,
            'host' => $server->host,
            'url' => $session ? self::open(fn () => $server->url) : null,
            'command' => $server->command,
            'args' => $session ? self::open(fn () => $server->args) : null,
            'value_names' => $server->value_names,
            'created_by' => $server->created_by,
            'created_at' => $server->created_at?->toJSON(),
            'updated_at' => $server->updated_at?->toJSON(),
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T|null
     */
    private static function open(callable $read): mixed
    {
        try {
            return $read();
        } catch (DecryptException) {
            return null;
        }
    }
}
