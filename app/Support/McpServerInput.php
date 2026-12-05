<?php

namespace App\Support;

use App\Models\McpServer;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The rules of an MCP server of the organization (WEBU-128, spec MCP-Server 4, A835). Saving replaces a server as a
 * whole: `name`, `slug`, `kind`, `active` and the fields of its kind are required (HTTP: `url`, `headers`; local:
 * `command`, `args`, `env`), a field of the other kind is refused. The kind is fixed once created. A header or variable
 * sent without a value (`null` or `''`) keeps the value it had under that name, unless the target changed (scheme, host
 * or port of the address; command or arguments): then every value comes anew. The address may not be one of this
 * instance (the host of APP_URL): the agent would reach werkbuch past its run token there. werkbuch never calls the
 * address itself, so private networks are fine. Every error comes in one 422.
 */
final class McpServerInput
{
    public const SLUG_MAX = 32;

    public const MAX_VALUES = 10;

    public const VALUE_MAX = 4096;

    public const COMMAND_MAX = 255;

    public const MAX_ARGS = 30;

    public const ARG_MAX = 1000;

    /** The column `mcp_servers.url`, like `webhooks.url`. */
    public const URL_MAX = 2048;

    /** A header name is an RFC 9110 token, a variable a POSIX name. */
    private const VALUE_NAMES = ['headers' => '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,100}\z/', 'env' => '/^[A-Za-z_][A-Za-z0-9_]{0,99}\z/'];

    /** What a value may not hold: a header no line break, a variable no NUL (both would break what the CLI gets). */
    private const VALUE_FORBIDDEN = ['headers' => '/[\r\n\0]/', 'env' => '/\0/'];

    private const BOOLEANS = [[true, true], [false, false], [1, true], [0, false], ['1', true], ['0', false]];

    /**
     * @param  array<array-key, mixed>  $input
     * @param  McpServer|null  $current  the server replaced, read under lock
     * @return array{name: string, slug: string, kind: string, active: bool, url: ?string, host: ?string, headers: ?list<array{name: string, value: string}>, command: ?string, args: ?list<string>, env: ?list<array{name: string, value: string}>, value_names: list<string>}
     *
     * @throws ValidationException
     */
    public static function validate(array $input, ?McpServer $current): array
    {
        $errors = [];
        $input = CatalogInput::trim($input, ['name', 'slug', 'url', 'command']);
        $kind = self::kind($input, $current, $errors);
        $own = $kind === McpServer::LOCAL ? ['command', 'args', 'env'] : ['url', 'headers'];

        foreach (['name', 'slug', 'kind', 'active', ...($kind === null ? [] : $own)] as $field) {
            if (! array_key_exists($field, $input)) {
                $errors[$field] = __('field.required');
            }
        }
        foreach ($kind === null ? [] : array_diff(['url', 'headers', 'command', 'args', 'env'], $own) as $field) {
            if (($input[$field] ?? null) !== null) {
                $errors[$field] = __('field.mcp_server.other_kind');
            }
        }

        $name = array_key_exists('name', $input) ? self::name($input['name'], $errors) : null;
        $slug = array_key_exists('slug', $input) ? self::slug($input['slug'], $current, $errors) : null;
        $active = array_key_exists('active', $input) ? self::active($input['active'], $errors) : null;

        $url = $host = $command = $args = $target = null;
        if ($kind === McpServer::HTTP && array_key_exists('url', $input)) {
            [$url, $host, $target] = self::url($input['url'], $errors);
        }
        if ($kind === McpServer::LOCAL) {
            $command = array_key_exists('command', $input) ? self::command($input['command'], $errors) : null;
            $args = array_key_exists('args', $input) ? self::args($input['args'], $errors) : null;
            $target = $command !== null && $args !== null ? [$command, $args] : null;
        }

        $field = $kind === McpServer::LOCAL ? 'env' : 'headers';
        $values = $kind !== null && array_key_exists($field, $input)
            ? self::values($field, $input[$field], $current, $target, $errors)
            : null;

        if ($errors !== [] || $kind === null || $name === null || $slug === null || $active === null || $values === null) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => $name, 'slug' => $slug, 'kind' => $kind, 'active' => $active,
            'url' => $url, 'host' => $host, 'headers' => $kind === McpServer::HTTP ? $values : null,
            'command' => $command, 'args' => $args, 'env' => $kind === McpServer::LOCAL ? $values : null,
            'value_names' => array_column($values, 'name'),
        ];
    }

    /**
     * What a server is aimed at: scheme, host and port of its address, or its command and arguments. A change of it asks
     * for every value anew; `null` when the address cannot be decrypted (then every value comes anew as well).
     *
     * @return list<mixed>|null
     */
    public static function target(McpServer $server): ?array
    {
        try {
            return $server->kind === McpServer::HTTP
                ? self::urlTarget(new Uri((string) $server->url))
                : [$server->command, $server->args];
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @param  array<string, mixed>  $errors
     */
    private static function kind(array $input, ?McpServer $current, array &$errors): ?string
    {
        if (! array_key_exists('kind', $input)) {
            return null;
        }
        if (! in_array($input['kind'], [McpServer::HTTP, McpServer::LOCAL], true)) {
            $errors['kind'] = __('field.mcp_server.kind_invalid');

            return null;
        }
        if ($current !== null && $input['kind'] !== $current->kind) {
            $errors['kind'] = __('field.mcp_server.kind_fixed');

            return null;
        }

        return $input['kind'];
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private static function name(mixed $name, array &$errors): ?string
    {
        $error = match (true) {
            $name === null || $name === '' => 'field.name.required',
            ! is_string($name) => 'field.name.invalid',
            mb_strlen($name) > CatalogInput::NAME_MAX => 'field.name.max',
            default => null,
        };
        if ($error !== null) {
            $errors['name'] = __($error, ['max' => CatalogInput::NAME_MAX]);

            return null;
        }

        /** @var string $name */
        return $name;
    }

    /**
     * A short name of `[a-z0-9-]` no other server holds; `werkbuch` and `werkbuch-…` belong to werkbuch itself.
     *
     * @param  array<string, mixed>  $errors
     */
    private static function slug(mixed $slug, ?McpServer $current, array &$errors): ?string
    {
        $error = match (true) {
            ! is_string($slug) || preg_match('/^[a-z0-9-]{1,'.self::SLUG_MAX.'}\z/', $slug) !== 1 => 'field.mcp_server.slug_invalid',
            $slug === 'werkbuch' || str_starts_with($slug, 'werkbuch-') => 'field.mcp_server.slug_reserved',
            McpServer::query()->where('slug', $slug)->whereKeyNot($current?->id)->exists() => 'field.mcp_server.slug_taken',
            default => null,
        };
        if ($error !== null) {
            $errors['slug'] = __($error, ['max' => self::SLUG_MAX]);

            return null;
        }

        /** @var string $slug */
        return $slug;
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private static function active(mixed $active, array &$errors): ?bool
    {
        foreach (self::BOOLEANS as [$value, $bool]) {
            if ($active === $value) {
                return $bool;
            }
        }
        $errors['active'] = __('field.boolean');

        return null;
    }

    /**
     * The address, its host and its target; `[null, null, null]` with an error for a bad one.
     *
     * @param  array<string, mixed>  $errors
     * @return array{0: ?string, 1: ?string, 2: ?list<mixed>}
     */
    private static function url(mixed $url, array &$errors): array
    {
        $uri = null;
        $error = match (true) {
            $url === null || $url === '' => 'field.url.required',
            ! is_string($url) || strlen($url) > self::URL_MAX || preg_match('/[\s\p{Z}\p{Cc}\p{Cf}\\\\]/u', $url) !== 0 => 'field.url.invalid',
            default => null,
        };
        if ($error === null) {
            try {
                /** @var string $url */
                $uri = new Uri($url);
                $host = $uri->getHost();
                $error = match (true) {
                    ! in_array($uri->getScheme(), ['http', 'https'], true) => 'field.url.scheme',
                    $uri->getUserInfo() !== '' => 'field.url.credentials',
                    WebhookInput::literal($host) === null && ! WebhookInput::isName($host) => 'field.url.invalid',
                    $host === strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)) => 'field.mcp_server.own_instance',
                    default => null,
                };
            } catch (InvalidArgumentException) {
                $error = 'field.url.invalid';
            }
        }
        if ($error !== null) {
            $errors['url'] = __((string) $error);

            return [null, null, null];
        }

        /** @var string $url */
        return [$url, $uri->getHost(), self::urlTarget($uri)];
    }

    /**
     * @return list<mixed>
     */
    private static function urlTarget(Uri $uri): array
    {
        return [$uri->getScheme(), $uri->getHost(), $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80)];
    }

    /**
     * A program the runner finds in its PATH, or a path: no blanks, no shell line.
     *
     * @param  array<string, mixed>  $errors
     */
    private static function command(mixed $command, array &$errors): ?string
    {
        if (! is_string($command) || $command === '' || mb_strlen($command) > self::COMMAND_MAX || preg_match('/[\s\p{Z}\p{Cc}\p{Cf}]/u', $command) !== 0) {
            $errors['command'] = __('field.mcp_server.command_invalid', ['max' => self::COMMAND_MAX]);

            return null;
        }

        return $command;
    }

    /**
     * A list of texts, each passed to the command as it is (no shell splits them).
     *
     * @param  array<string, mixed>  $errors
     * @return list<string>|null
     */
    private static function args(mixed $args, array &$errors): ?array
    {
        $valid = is_array($args) && array_is_list($args) && count($args) <= self::MAX_ARGS
            && array_filter($args, fn (mixed $arg) => ! is_string($arg) || mb_strlen($arg) > self::ARG_MAX || str_contains($arg, "\0")) === [];
        if (! $valid) {
            $errors['args'] = __('field.mcp_server.args_invalid', ['max' => self::MAX_ARGS, 'length' => self::ARG_MAX]);

            return null;
        }

        /** @var list<string> $args */
        return $args;
    }

    /**
     * The headers or variables: a list of at most ten `{name, value}`, the names unique (headers in any case). A value
     * left empty keeps the stored one of that name while the target stays (`$target` null: the target itself is wrong,
     * its error says so); otherwise it is required.
     *
     * @param  'headers'|'env'  $field
     * @param  list<mixed>|null  $target
     * @param  array<string, mixed>  $errors
     * @return list<array{name: string, value: string}>|null
     */
    private static function values(string $field, mixed $list, ?McpServer $current, ?array $target, array &$errors): ?array
    {
        if (! is_array($list) || ! array_is_list($list) || count($list) > self::MAX_VALUES) {
            $errors[$field] = __('field.mcp_server.values_invalid', ['max' => self::MAX_VALUES]);

            return null;
        }

        $key = fn (string $name): string => $field === 'headers' ? strtolower($name) : $name;
        $stored = [];
        $same = $current !== null && $target !== null && self::target($current) === $target;
        foreach ($same ? ($current->storedValues() ?? []) : [] as $entry) {
            $stored[$key($entry['name'])] = $entry['value'];
        }

        $values = [];
        $seen = [];
        foreach ($list as $i => $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : null;
            $value = is_array($entry) ? ($entry['value'] ?? null) : null;
            if (! is_string($name) || preg_match(self::VALUE_NAMES[$field], $name) !== 1) {
                $errors["{$field}.{$i}.name"] = __('field.mcp_server.value_name_invalid');

                continue;
            }
            if (isset($seen[$key($name)])) {
                $errors["{$field}.{$i}.name"] = __('field.mcp_server.value_name_taken');

                continue;
            }
            $seen[$key($name)] = true;

            if ($value === null || $value === '') {
                if ($current !== null && $target === null) {
                    // the target itself is wrong and says so; whether a value can be kept is open
                    $values[] = ['name' => $name, 'value' => ''];

                    continue;
                }
                if (! array_key_exists($key($name), $stored)) {
                    // a target that changed or a name new here: nothing to keep (spec MCP-Server 4)
                    $errors["{$field}.{$i}.value"] = __($current !== null && ! $same ? 'field.mcp_server.value_again' : 'field.mcp_server.value_required');

                    continue;
                }
                $value = $stored[$key($name)];
            } elseif (! is_string($value) || mb_strlen($value) > self::VALUE_MAX || preg_match(self::VALUE_FORBIDDEN[$field], $value) === 1) {
                $errors["{$field}.{$i}.value"] = __('field.mcp_server.value_invalid', ['max' => self::VALUE_MAX]);

                continue;
            }

            $values[] = ['name' => $name, 'value' => $value];
        }

        return count($values) === count($list) ? $values : null;
    }
}
