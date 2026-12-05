<?php

use App\Actions\McpServers\SaveMcpServer;
use App\Events\EventType;
use App\Models\Event;
use App\Models\McpServer;
use App\Models\User;
use App\Support\McpServerInput;
use Illuminate\Support\Facades\DB;

// The catalog of MCP servers of the organization (WEBU-128, spec MCP-Server 4 and 7): every rule of the table, the
// values encrypted and never in toArray() or an event.

/** A whole HTTP server as the form sends it. */
$http = fn (array $overrides = []): array => [
    'name' => 'Analytics',
    'slug' => 'analytics',
    'kind' => 'http',
    'active' => true,
    'url' => 'https://mcp.analytics.example.com/mcp?token=url-secret-123456',
    'headers' => [['name' => 'Authorization', 'value' => 'Bearer header-secret-123456']],
    ...$overrides,
];

/** A whole local server as the form sends it. */
$local = fn (array $overrides = []): array => [
    'name' => 'Shop admin',
    'slug' => 'shop-admin',
    'kind' => 'local',
    'active' => true,
    'command' => 'npx',
    'args' => ['-y', '@example/shop-mcp@1.2.3', '--token=arg-secret-123456'],
    'env' => [['name' => 'SHOP_API_KEY', 'value' => 'env-secret-123456']],
    ...$overrides,
];

$admin = fn (): User => User::factory()->admin()->create();

/** The field messages of saving the input as an org admin. */
$errorsOf = fn (array $input, ?McpServer $server = null): array => invalidOf(
    fn () => SaveMcpServer::run(actor(User::factory()->admin()->create()), $input, $server),
);

/** Every event of MCP servers as JSON, to look for values in. */
$eventsJson = fn (): string => (string) json_encode(Event::query()->where('type', 'like', 'mcp_server.%')->get()->toArray());

it('creates an HTTP server with its values encrypted and hidden, the event naming only host and header names', function () use ($http, $admin, $eventsJson) {
    $actor = $admin();
    $server = SaveMcpServer::run(actor($actor), $http());

    expect($server->only(['name', 'slug', 'kind', 'active', 'host', 'command', 'value_names', 'created_by']))->toBe([
        'name' => 'Analytics', 'slug' => 'analytics', 'kind' => 'http', 'active' => true, 'host' => 'mcp.analytics.example.com',
        'command' => null, 'value_names' => ['Authorization'], 'created_by' => $actor->id,
    ])
        ->and($server->fresh()?->url)->toBe('https://mcp.analytics.example.com/mcp?token=url-secret-123456')
        ->and($server->fresh()?->headers)->toBe([['name' => 'Authorization', 'value' => 'Bearer header-secret-123456']]);

    $raw = (string) json_encode(DB::table('mcp_servers')->first());
    $shown = (string) json_encode($server->fresh()?->toArray());
    foreach (['url-secret-123456', 'header-secret-123456', '/mcp'] as $secret) {
        expect($raw)->not->toContain($secret)
            ->and($shown)->not->toContain($secret)
            ->and($eventsJson())->not->toContain($secret);
    }

    $event = eventsOf(EventType::McpServerCreated, $server)->sole();
    expect($event->project_id)->toBeNull()
        ->and($event->changes)->toBe([
            'name' => ['old' => null, 'new' => 'Analytics'], 'slug' => ['old' => null, 'new' => 'analytics'],
            'kind' => ['old' => null, 'new' => 'http'], 'active' => ['old' => null, 'new' => true],
            'host' => ['old' => null, 'new' => 'mcp.analytics.example.com'], 'value_names' => ['old' => null, 'new' => ['Authorization']],
        ]);
});

it('creates a local server with arguments and variables encrypted and hidden, the event naming only the command', function () use ($local, $admin, $eventsJson) {
    $server = SaveMcpServer::run(actor($admin()), $local());

    expect($server->fresh()?->args)->toBe(['-y', '@example/shop-mcp@1.2.3', '--token=arg-secret-123456'])
        ->and($server->fresh()?->env)->toBe([['name' => 'SHOP_API_KEY', 'value' => 'env-secret-123456']])
        ->and($server->fresh()?->storedValues())->toBe([['name' => 'SHOP_API_KEY', 'value' => 'env-secret-123456']])
        ->and($server->url)->toBeNull()
        ->and($server->headers)->toBeNull();

    $raw = (string) json_encode(DB::table('mcp_servers')->first());
    $shown = (string) json_encode($server->fresh()?->toArray());
    foreach (['arg-secret-123456', 'env-secret-123456', '@example/shop-mcp'] as $secret) {
        expect($raw)->not->toContain($secret)
            ->and($shown)->not->toContain($secret)
            ->and($eventsJson())->not->toContain($secret);
    }
    expect(eventsOf(EventType::McpServerCreated, $server)->sole()->changes)->toMatchArray([
        'command' => ['old' => null, 'new' => 'npx'], 'value_names' => ['old' => null, 'new' => ['SHOP_API_KEY']],
    ]);
});

it('lets only accounts with org.manage save servers', function () use ($http) {
    expect(problemOf(fn () => SaveMcpServer::run(actor(User::factory()->create()), $http())))
        ->status->toBe(403)
        ->detail->toBe(__('problem.detail.mcp_servers_admins_only'))
        ->and(McpServer::query()->count())->toBe(0);
});

it('names every missing field, by kind', function () use ($errorsOf) {
    $missing = [__('field.required')];

    expect($errorsOf([]))->toBe(['name' => $missing, 'slug' => $missing, 'kind' => $missing, 'active' => $missing])
        ->and($errorsOf(['name' => 'A', 'slug' => 'a', 'kind' => 'http', 'active' => true]))->toBe(['url' => $missing, 'headers' => $missing])
        ->and($errorsOf(['name' => 'A', 'slug' => 'a', 'kind' => 'local', 'active' => true]))->toBe(['command' => $missing, 'args' => $missing, 'env' => $missing]);
});

it('refuses the fields of the other kind', function () use ($http, $local, $errorsOf) {
    $other = [__('field.mcp_server.other_kind')];

    expect($errorsOf($http(['command' => 'npx', 'args' => [], 'env' => null])))->toBe(['command' => $other, 'args' => $other])
        ->and($errorsOf($local(['url' => 'https://mcp.example.com', 'headers' => []])))->toBe(['url' => $other, 'headers' => $other]);
});

it('checks name, kind and the switch', function () use ($http, $errorsOf) {
    expect($errorsOf($http(['name' => '  '])))->toBe(['name' => [__('field.name.required')]])
        ->and($errorsOf($http(['name' => 7])))->toBe(['name' => [__('field.name.invalid')]])
        ->and($errorsOf($http(['name' => str_repeat('a', 61)])))->toBe(['name' => [__('field.name.max', ['max' => 60])]])
        ->and($errorsOf($http(['kind' => 'stdio'])))->toBe(['kind' => [__('field.mcp_server.kind_invalid')]])
        ->and($errorsOf($http(['active' => 'yes'])))->toBe(['active' => [__('field.boolean')]]);
});

it('takes a short name of [a-z0-9-], unique, never werkbuch or werkbuch-…', function () use ($http, $errorsOf, $admin) {
    $invalid = [__('field.mcp_server.slug_invalid', ['max' => McpServerInput::SLUG_MAX])];
    $reserved = [__('field.mcp_server.slug_reserved')];

    foreach (['PostHog', 'post_hog', 'post hog', '', 5, str_repeat('a', 33)] as $slug) {
        expect($errorsOf($http(['slug' => $slug])))->toBe(['slug' => $invalid]);
    }
    expect($errorsOf($http(['slug' => 'werkbuch'])))->toBe(['slug' => $reserved])
        ->and($errorsOf($http(['slug' => 'werkbuch-run'])))->toBe(['slug' => $reserved]);

    $server = SaveMcpServer::run(actor($admin()), $http(['slug' => 'werkbuchx-'.str_repeat('a', 22)]));
    expect($errorsOf($http(['slug' => $server->slug])))->toBe(['slug' => [__('field.mcp_server.slug_taken')]])
        // its own short name stays its own
        ->and(SaveMcpServer::run(actor($admin()), $http(['slug' => $server->slug, 'name' => 'Other']), $server)->name)->toBe('Other');
});

it('takes an http or https address without user, never this instance, private networks allowed', function () use ($http, $errorsOf, $admin) {
    config(['app.url' => 'https://werkbuch.example.com']);

    expect($errorsOf($http(['url' => 'ftp://mcp.example.com'])))->toBe(['url' => [__('field.url.scheme')]])
        ->and($errorsOf($http(['url' => 'https://user:pass@mcp.example.com'])))->toBe(['url' => [__('field.url.credentials')]])
        ->and($errorsOf($http(['url' => ''])))->toBe(['url' => [__('field.url.required')]])
        ->and($errorsOf($http(['url' => 'https://mcp example.com'])))->toBe(['url' => [__('field.url.invalid')]])
        ->and($errorsOf($http(['url' => 'https://exa_mple..com'])))->toBe(['url' => [__('field.url.invalid')]])
        ->and($errorsOf($http(['url' => 'https://[::1'])))->toBe(['url' => [__('field.url.invalid')]])
        ->and($errorsOf($http(['url' => 'https://WERKBUCH.example.com/mcp'])))->toBe(['url' => [__('field.mcp_server.own_instance')]])
        ->and($errorsOf($http(['url' => 'http://werkbuch.example.com:8080/mcp'])))->toBe(['url' => [__('field.mcp_server.own_instance')]]);

    $server = SaveMcpServer::run(actor($admin()), $http(['url' => ' http://10.0.0.5:8080/mcp ']));
    expect($server->fresh()?->url)->toBe('http://10.0.0.5:8080/mcp')
        ->and($server->host)->toBe('10.0.0.5');
});

it('takes at most ten headers with valid, unique names and values without line breaks', function () use ($http, $errorsOf) {
    $values = [__('field.mcp_server.values_invalid', ['max' => 10])];
    $header = fn (int $n) => ['name' => "X-Key-{$n}", 'value' => 'value-123456'];

    expect($errorsOf($http(['headers' => array_map($header, range(1, 11))])))->toBe(['headers' => $values])
        ->and($errorsOf($http(['headers' => ['a' => $header(1)]])))->toBe(['headers' => $values])
        ->and($errorsOf($http(['headers' => 'Authorization: x'])))->toBe(['headers' => $values])
        ->and($errorsOf($http(['headers' => [['name' => 'X Key', 'value' => 'v'], 'plain']])))->toBe([
            'headers.0.name' => [__('field.mcp_server.value_name_invalid')],
            'headers.1.name' => [__('field.mcp_server.value_name_invalid')],
        ])
        ->and($errorsOf($http(['headers' => [['name' => 'X-Key', 'value' => 'a'], ['name' => 'x-key', 'value' => 'b']]])))->toBe([
            'headers.1.name' => [__('field.mcp_server.value_name_taken')],
        ])
        ->and($errorsOf($http(['headers' => [
            ['name' => 'X-A', 'value' => "a\r\nX-Evil: 1"], ['name' => 'X-B', 'value' => str_repeat('b', 4097)], ['name' => 'X-C', 'value' => 5],
        ]])))->toBe(array_fill_keys(['headers.0.value', 'headers.1.value', 'headers.2.value'], [__('field.mcp_server.value_invalid', ['max' => 4096])]))
        ->and($errorsOf($http(['headers' => [['name' => 'X-Key']]])))->toBe(['headers.0.value' => [__('field.mcp_server.value_required')]]);
});

it('takes a command without blanks, a list of arguments and variables with POSIX names', function () use ($local, $errorsOf, $admin) {
    $command = [__('field.mcp_server.command_invalid', ['max' => 255])];
    $args = [__('field.mcp_server.args_invalid', ['max' => 30, 'length' => 1000])];

    expect($errorsOf($local(['command' => 'npx -y foo'])))->toBe(['command' => $command])
        ->and($errorsOf($local(['command' => ''])))->toBe(['command' => $command])
        ->and($errorsOf($local(['command' => ['npx']])))->toBe(['command' => $command])
        ->and($errorsOf($local(['args' => '-y foo'])))->toBe(['args' => $args])
        ->and($errorsOf($local(['args' => [1]])))->toBe(['args' => $args])
        ->and($errorsOf($local(['args' => array_fill(0, 31, 'a')])))->toBe(['args' => $args])
        ->and($errorsOf($local(['args' => [str_repeat('a', 1001)]])))->toBe(['args' => $args])
        ->and($errorsOf($local(['env' => [['name' => '1KEY', 'value' => 'v'], ['name' => 'MY-KEY', 'value' => 'v']]])))->toBe([
            'env.0.name' => [__('field.mcp_server.value_name_invalid')],
            'env.1.name' => [__('field.mcp_server.value_name_invalid')],
        ])
        // variables are case-sensitive, and a value may have line breaks (a key in PEM), but no NUL
        ->and($errorsOf($local(['env' => [['name' => 'KEY', 'value' => "a\0b"]]])))->toBe(['env.0.value' => [__('field.mcp_server.value_invalid', ['max' => 4096])]]);

    $server = SaveMcpServer::run(actor($admin()), $local([
        'command' => '/opt/example/bin/shop-mcp', 'args' => [],
        'env' => [['name' => 'KEY', 'value' => "line one\nline two"], ['name' => 'key', 'value' => 'other']],
    ]));
    expect($server->fresh()?->env)->toHaveCount(2)
        ->and($server->value_names)->toBe(['KEY', 'key']);
});

it('keeps a value left empty while the address keeps scheme, host and port', function () use ($http, $admin) {
    $server = SaveMcpServer::run(actor($admin()), $http(['headers' => [
        ['name' => 'Authorization', 'value' => 'Bearer header-secret-123456'], ['name' => 'X-Team', 'value' => 'team-secret-123456'],
    ]]));

    $saved = SaveMcpServer::run(actor($admin()), $http([
        'url' => 'https://mcp.analytics.example.com:443/v2/mcp',
        'headers' => [['name' => 'x-team', 'value' => ''], ['name' => 'Authorization', 'value' => null], ['name' => 'X-New', 'value' => 'new-secret-123456']],
    ]), $server);

    expect($saved->fresh()?->headers)->toBe([
        ['name' => 'x-team', 'value' => 'team-secret-123456'],
        ['name' => 'Authorization', 'value' => 'Bearer header-secret-123456'],
        ['name' => 'X-New', 'value' => 'new-secret-123456'],
    ]);
});

it('asks for every value again when scheme, host or port of the address change', function () use ($http, $admin, $errorsOf) {
    $server = SaveMcpServer::run(actor($admin()), $http());
    $again = ['headers.0.value' => [__('field.mcp_server.value_again')]];
    $kept = [['name' => 'Authorization', 'value' => null]];

    foreach (['http://mcp.analytics.example.com/mcp', 'https://other.example.com/mcp', 'https://mcp.analytics.example.com:8443/mcp'] as $url) {
        expect($errorsOf($http(['url' => $url, 'headers' => $kept]), $server))->toBe($again);
    }
    // a bad address names only itself
    expect($errorsOf($http(['url' => 'ftp://x', 'headers' => $kept]), $server))->toBe(['url' => [__('field.url.scheme')]]);

    $saved = SaveMcpServer::run(actor($admin()), $http(['url' => 'https://other.example.com/mcp', 'headers' => [['name' => 'Authorization', 'value' => 'Bearer fresh-secret-123456']]]), $server);
    expect($saved->fresh()?->headers)->toBe([['name' => 'Authorization', 'value' => 'Bearer fresh-secret-123456']]);
});

it('keeps variables while command and arguments stay, and asks for all again when they change', function () use ($local, $admin, $errorsOf) {
    $server = SaveMcpServer::run(actor($admin()), $local());
    $kept = [['name' => 'SHOP_API_KEY', 'value' => '']];
    $again = ['env.0.value' => [__('field.mcp_server.value_again')]];

    expect($errorsOf($local(['command' => 'pnpx', 'env' => $kept]), $server))->toBe($again)
        ->and($errorsOf($local(['args' => ['-y', '@example/shop-mcp@1.2.4'], 'env' => $kept]), $server))->toBe($again)
        ->and($errorsOf($local(['args' => 'x', 'env' => $kept]), $server))->toBe(['args' => [__('field.mcp_server.args_invalid', ['max' => 30, 'length' => 1000])]]);

    $saved = SaveMcpServer::run(actor($admin()), $local(['name' => 'Shop', 'env' => $kept]), $server);
    expect($saved->fresh()?->env)->toBe([['name' => 'SHOP_API_KEY', 'value' => 'env-secret-123456']]);
});

it('keeps the kind of a server', function () use ($http, $local, $admin, $errorsOf) {
    $server = SaveMcpServer::run(actor($admin()), $http());

    expect($errorsOf($local(), $server))->toBe(['kind' => [__('field.mcp_server.kind_fixed')]]);
});

it('records only real changes, and of values only which fields changed', function () use ($http, $admin, $eventsJson) {
    $server = SaveMcpServer::run(actor($admin()), $http());
    $kept = [['name' => 'Authorization', 'value' => null]];

    SaveMcpServer::run(actor($admin()), $http(['headers' => $kept]), $server);
    expect(eventsOf(EventType::McpServerUpdated, $server))->toHaveCount(0);

    SaveMcpServer::run(actor($admin()), $http(['url' => 'https://mcp.analytics.example.com/v2?token=new-secret-123456', 'headers' => $kept]), $server);
    $event = eventsOf(EventType::McpServerUpdated, $server)->sole();
    expect($event->changes)->toBe([])
        ->and($event->meta['values_changed'])->toBe(['url']);

    SaveMcpServer::run(actor($admin()), $http([
        'url' => 'https://mcp.analytics.example.com/v2?token=new-secret-123456', 'active' => false,
        'headers' => [['name' => 'Authorization', 'value' => 'Bearer rotated-secret-123456'], ['name' => 'X-Team', 'value' => 'team-secret-123456']],
    ]), $server);
    $event = eventsOf(EventType::McpServerUpdated, $server)->last();
    expect($event?->changes)->toBe([
        'active' => ['old' => true, 'new' => false], 'value_names' => ['old' => ['Authorization'], 'new' => ['Authorization', 'X-Team']],
    ])
        ->and($event?->meta['values_changed'])->toBe(['headers'])
        ->and($eventsJson())->not->toContain('secret-123456')->not->toContain('token=');
});

it('answers 404 for a server deleted meanwhile', function () use ($http, $admin) {
    $server = McpServer::factory()->create();
    $server->delete();

    expect(problemOf(fn () => SaveMcpServer::run(actor($admin()), $http(), $server))->status)->toBe(404);
});

it('asks for every value again when the stored ones cannot be decrypted (a new APP_KEY)', function () use ($http, $local, $admin, $errorsOf) {
    $server = SaveMcpServer::run(actor($admin()), $http());
    DB::table('mcp_servers')->update(['headers' => 'not-encrypted']);
    $kept = [['name' => 'Authorization', 'value' => null]];

    expect($server->fresh()?->storedValues())->toBeNull()
        ->and($errorsOf($http(['headers' => $kept]), $server))->toBe(['headers.0.value' => [__('field.mcp_server.value_required')]]);

    DB::table('mcp_servers')->update(['url' => 'not-encrypted']);
    expect($errorsOf($http(['headers' => $kept]), $server))->toBe(['headers.0.value' => [__('field.mcp_server.value_again')]]);

    SaveMcpServer::run(actor($admin()), $http(), $server);
    expect(eventsOf(EventType::McpServerUpdated, $server)->sole()->meta['values_changed'])->toBe(['url', 'headers']);

    $other = SaveMcpServer::run(actor($admin()), $local());
    DB::table('mcp_servers')->where('id', $other->id)->update(['args' => 'not-encrypted']);
    expect($errorsOf($local(['env' => [['name' => 'SHOP_API_KEY', 'value' => null]]]), $other))->toBe(['env.0.value' => [__('field.mcp_server.value_again')]]);
});
