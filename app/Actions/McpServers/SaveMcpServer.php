<?php

namespace App\Actions\McpServers;

use App\Access\Authorize;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\McpServer;
use App\Models\Organization;
use App\Support\Actor;
use App\Support\CatalogInput;
use App\Support\CatalogLock;
use App\Support\McpServerInput;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Creates an MCP server of the organization or replaces one as a whole (WEBU-128, spec MCP-Server 4, org admins; the
 * rules in McpServerInput). Saving takes the catalog lock (two servers with one short name end as 422), then reads the
 * server afresh under `lockForUpdate`. Only a real change is written and recorded. Events never hold a value (spec
 * MCP-Server 7): the changes name the host or command and the names of the headers or variables; that the address,
 * the arguments or a value changed says `meta.values_changed` with the names of those fields only.
 */
final class SaveMcpServer
{
    use AsAction;

    /** The fields an event compares: none of them holds a value. */
    private const SHOWN = ['name', 'slug', 'kind', 'active', 'host', 'command', 'value_names'];

    /** The fields with values, named in `meta.values_changed`. */
    private const SECRET = ['url', 'headers', 'args', 'env'];

    /**
     * @param  array<array-key, mixed>  $input  `name`, `slug`, `kind`, `active`; `url`, `headers` or `command`, `args`, `env`
     *
     * @throws ValidationException
     * @throws Problem 403, or 404 for a server deleted meanwhile
     */
    public function handle(Actor $actor, array $input, ?McpServer $server = null): McpServer
    {
        Authorize::check($actor, 'manageMcpServers', Organization::class);

        return DB::transaction(function () use ($actor, $input, $server): McpServer {
            CatalogLock::take();
            $current = $server === null ? null : (McpServer::query()->lockForUpdate()->find($server->id) ?? throw Problem::notFound());
            $valid = McpServerInput::validate($input, $current);

            if ($current === null) {
                $created = McpServer::query()->create([...$valid, 'created_by' => $actor->user->id]);
                EventRecorder::record(EventType::McpServerCreated, $actor, $created, null, CatalogInput::changes(
                    array_fill_keys(self::SHOWN, null),
                    self::shown($created),
                ));

                return $created;
            }

            $before = self::shown($current);
            $secrets = self::secrets($current);
            $current->fill($valid);
            $changes = CatalogInput::changes($before, self::shown($current));
            $changed = array_keys(array_diff_assoc(array_map(serialize(...), self::secrets($current)), array_map(serialize(...), $secrets)));

            if ($changes === [] && $changed === []) {
                return $current;
            }

            $current->save();
            EventRecorder::record(EventType::McpServerUpdated, $actor, $current, null, $changes, $changed === [] ? [] : ['values_changed' => $changed]);

            return $current;
        }, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shown(McpServer $server): array
    {
        return $server->only(self::SHOWN);
    }

    /**
     * The values of a server; a field it cannot decrypt (a new APP_KEY) counts as `null`, so the new one is a change, and
     * is set to `null` in the model as well: saving compares the original with the new value and would fail decrypting it.
     *
     * @return array<string, mixed>
     */
    private static function secrets(McpServer $server): array
    {
        $secrets = [];
        foreach (self::SECRET as $field) {
            try {
                $secrets[$field] = $server->{$field};
            } catch (DecryptException) {
                $secrets[$field] = null;
                $server->setRawAttributes([...$server->getAttributes(), $field => null], true);
            }
        }

        return $secrets;
    }
}
