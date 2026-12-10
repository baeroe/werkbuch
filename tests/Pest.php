<?php

use App\Access\Authorize;
use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Domain\Automations\AutomationKey;
use App\Enums\Locale;
use App\Events\EventConsumer;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Jobs\LinkReferencesJob;
use App\Models\Automation;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\Actor;
use App\Webhooks\Resolver;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Scout\EngineManager;
use Symfony\Component\Finder\Finder;
use Tests\Load\LoadTestCase;
use Tests\Support\ArraySearchEngine;
use Tests\Support\FakeResolver;
use Tests\Support\FreshMigrations;
use Tests\Support\RecordingBroadcaster;
use Tests\TestCase;

// Feature tests send no real HTTP (K11): an answer comes from Http::fake(), anything else throws. Unit tests boot no app,
// tests/Integration talk to Mailpit and Meilisearch for real.
// Feature tests never send HTTP and never ask DNS (K11): every request needs Http::fake, every name resolver([...])
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->beforeEach(function () {
    Http::preventStrayRequests();
    resolver([]);
    // the clock stands until a test moves it: a second passing in the setup changed what travel() later measured (WEBU-204)
    $this->freezeSecond();
})->in('Feature');
pest()->extend(TestCase::class)->use(FreshMigrations::class)->in('Integration');
// the load suite (phpunit.load.xml) against the database `load`, which keeps its data between runs (LoadWorld)
pest()->extend(LoadTestCase::class)->in('Load');

/**
 * Absolute path inside the repository. Unit tests run without the app, so they resolve files
 * through this helper and never through base_path().
 */
function repo_path(string $p = ''): string
{
    return dirname(__DIR__).($p === '' ? '' : '/'.ltrim($p, '/'));
}

/**
 * PHP files below a repository directory, recursively, as paths relative to the repository root.
 *
 * @return list<string>
 */
function appFiles(string $dir): array
{
    $root = repo_path($dir);

    if (! is_dir($root)) {
        return [];
    }

    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
            $files[] = ltrim(substr($file->getPathname(), strlen(repo_path())), '/');
        }
    }

    sort($files);

    return $files;
}

/**
 * Locations (file:line) of raw database writes: DB::table(...) chains that write, and DB::insert() and friends, also
 * through DB::connection(...). A chain may span lines and carry closures with statements of their own; arguments are
 * matched as balanced parentheses, so a write inside a closure argument does not count, a write at the end of the chain does.
 *
 * @return list<string>
 */
function rawWrites(string $code, string $file = 'code'): array
{
    $args = '(?(DEFINE)(?<args>\((?:[^()]++|(?&args))*\)))';
    $db = 'DB::(?:connection\s*(?&args)\s*->\s*)?';
    $writes = 'insert|insertOrIgnore|insertGetId|update|updateOrInsert|upsert|delete|truncate|increment|decrement';

    return codeMatches($code, $file, [
        '/'.$db.'table\s*(?&args)(?:\s*->\s*\w+\s*(?&args))*?\s*->\s*(?:'.$writes.')\s*\('.$args.'/',
        '/'.$db.'(?:insert|update|delete|statement|unprepared)\s*\('.$args.'/',
    ]);
}

/**
 * Locations (file:line) of Eloquent model writes.
 *
 * @return list<string>
 */
function modelWrites(string $code, string $file = 'code'): array
{
    return codeMatches($code, $file, [
        '/->(?:save|update|delete|forceFill|fill|forceDelete|restore|increment|decrement)\(/',
        // spatie's WebhookCall::create() builds a job, it writes no row; `<X>Schemas::create()` is the OpenAPI body of a
        // create (App\OpenApi, which writes nothing either), as an MCP tool names it
        '/(?<!WebhookCall)(?<!Schemas)::(?:create|insert|destroy|updateOrCreate|firstOrCreate)\(/',
    ]);
}

/**
 * Locations (file:line) of inserts through any builder (`->insert(`, `->insertOrIgnore(`, `->upsert(` …), which
 * modelWrites() leaves to rawWrites() for DB::table chains.
 *
 * @return list<string>
 */
function inserts(string $code, string $file = 'code'): array
{
    return codeMatches($code, $file, ['/->(?:insert\w*|upsert)\(/']);
}

/**
 * @param  list<string>  $patterns
 * @return list<string>
 */
function codeMatches(string $code, string $file, array $patterns): array
{
    $lines = [];

    foreach ($patterns as $pattern) {
        preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[0] as [, $offset]) {
            $lines[] = substr_count($code, "\n", 0, $offset) + 1;
        }
    }

    $lines = array_values(array_unique($lines));
    sort($lines);

    return array_map(fn (int $line) => $file.':'.$line, $lines);
}

/**
 * A plain Inertia page behind the web middleware, for tests of what every page shares. Returns its path; tests call it
 * instead of a real page, so later auth rules do not change them.
 */
function inertiaProbe(): string
{
    Route::middleware('web')->get('_t/page', fn () => Inertia::render('Errors/NotFound'));

    return '_t/page';
}

/**
 * The messages of lang/<locale>.json.
 *
 * @return array<string, string>
 */
function lang(string $locale): array
{
    return json_decode((string) file_get_contents(repo_path("lang/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The keys of lang/<locale>.json in file order.
 *
 * @return list<string>
 */
function langKeys(string $locale): array
{
    return array_keys(lang($locale));
}

/**
 * The :placeholders of a message, sorted and without repeats.
 *
 * @return list<string>
 */
function placeholders(string $text): array
{
    preg_match_all('/:[a-z_]+/', $text, $matches);
    $list = array_values(array_unique($matches[0]));
    sort($list);

    return $list;
}

/**
 * The translation keys that code names as a literal: t('a.b'), tn('a.b', n), __('a.b'), trans('a.b') and @lang('a.b').
 * A tn() call counts as its two plural keys. Keys built at run time are not found; they have to be kept complete by hand.
 *
 * @return list<string>
 */
function translationKeysIn(string $code): array
{
    preg_match_all('/(?<![\w>:$])(tn|t|__|trans|@lang)\(\s*([\'"])([^\'"`\\\\\n$]+)\2\s*[,)]/', $code, $matches, PREG_SET_ORDER);

    $keys = [];

    foreach ($matches as [, $function, , $key]) {
        array_push($keys, ...($function === 'tn' ? ["{$key}.one", "{$key}.other"] : [$key]));
    }

    return $keys;
}

/**
 * Every translation key the application code names as a literal (PHP, Blade, and the TypeScript of the app without its tests).
 *
 * @return Collection<int, string>
 */
function usedTranslationKeys(): Collection
{
    $keys = [];

    foreach (['app', 'routes', 'resources/views', 'resources/js'] as $dir) {
        if (! is_dir(repo_path($dir))) {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(repo_path($dir), FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if (! preg_match('/\.(php|ts|tsx)$/', $path) || preg_match('/\.test\.tsx?$/', $path) || str_contains($path, '/resources/js/test/')) {
                continue;
            }

            array_push($keys, ...translationKeysIn((string) file_get_contents($path)));
        }
    }

    return collect($keys)->unique()->sort()->values();
}

/**
 * Whether the handle() of a class takes a non-nullable App\Support\Actor as its first parameter.
 *
 * @param  class-string  $class
 */
function takesActorFirst(string $class): bool
{
    $first = (new ReflectionMethod($class, 'handle'))->getParameters()[0] ?? null;
    $type = $first?->getType();

    return $type instanceof ReflectionNamedType && ! $type->allowsNull() && $type->getName() === Actor::class;
}

/**
 * Whether code names the EventRecorder without opening a transaction (the recorder refuses to run outside one).
 */
function recordsOutsideTransaction(string $code): bool
{
    return str_contains($code, 'EventRecorder') && ! str_contains($code, 'DB::transaction(');
}

/**
 * A plain actor for tests: the account acting in the interface (or through another channel).
 */
function actor(User $user, string $via = Actor::VIA_UI): Actor
{
    return new Actor($user, $via);
}

/**
 * Sets the classes that receive every event (`werkbuch.event_consumers`).
 *
 * @param  class-string<EventConsumer>  ...$classes
 */
function consumers(string ...$classes): void
{
    config(['werkbuch.event_consumers' => $classes]);
}

/**
 * Switches Scout to a new search engine in memory (P10) and returns it: what the tests index and search runs there.
 */
function searchEngine(): ArraySearchEngine
{
    $engine = new ArraySearchEngine;
    app(EngineManager::class)->extend('array', fn () => $engine);
    config(['scout.driver' => 'array']);
    app(EngineManager::class)->forgetDrivers();

    return $engine;
}

/**
 * DNS through a FakeResolver (plan "Global Constraints"): the names of the map resolve to their addresses, every other
 * name to nothing. A plain binding (not an instance), so a queue worker that forgets the scoped instances between jobs
 * (`queue:work --once` in a test) still gets this one.
 *
 * @param  array<string, list<string>>  $map  host → addresses
 */
function resolver(array $map): FakeResolver
{
    $resolver = new FakeResolver($map);
    app()->bind(Resolver::class, fn () => $resolver);

    return $resolver;
}

/**
 * Broadcasting through Reverb with fixed keys and the channels of routes/channels.php on that broadcaster (K3): the
 * channels register on the broadcaster that was the default while the app booted (`null` in tests), so they are
 * registered again here. Signing an answer of /broadcasting/auth calls nothing outside.
 */
function liveChannels(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb' => [
            'driver' => 'reverb',
            'key' => 'live-key',
            'secret' => 'live-secret',
            'app_id' => 'live',
            'options' => ['host' => '127.0.0.1', 'port' => 6001, 'scheme' => 'http', 'useTLS' => false],
            'client_options' => ['connect_timeout' => 2, 'timeout' => 3],
        ],
    ]);
    app(BroadcastManager::class)->forgetDrivers();

    require repo_path('routes/channels.php');
}

/**
 * Switches broadcasting to a new RecordingBroadcaster and returns it (K3, K4): what the app sends to Reverb and whom it
 * disconnects is kept there; the channels of routes/channels.php register on it as well.
 */
function broadcasts(): RecordingBroadcaster
{
    $recorder = new RecordingBroadcaster;
    app(BroadcastManager::class)->extend('recording', fn () => $recorder);
    config(['broadcasting.default' => 'recording', 'broadcasting.connections.recording' => ['driver' => 'recording']]);
    app(BroadcastManager::class)->forgetDrivers();

    require repo_path('routes/channels.php');

    return $recorder;
}

/**
 * A new account (org member) with a role in the project.
 *
 * @param  array<string, mixed>  $attributes
 */
function memberOf(Project $project, ProjectRole $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    app(RoleAssignments::class)->setProjectRole($user, $project, $role);

    return $user;
}

/**
 * The plain text of a new API token of the account with these abilities (`read`, `write`, `mcp`).
 *
 * @param  list<string>  $abilities
 */
function apiToken(User $user, array $abilities): string
{
    return $user->createToken('test', $abilities)->plainTextToken;
}

/**
 * Sanctum's guard keeps the account of the first request; call this before a request with another (or a revoked) token.
 */
function forgetApiAuth(): void
{
    app('auth')->forgetGuards();
}

/**
 * A small real image as a data URL (PNG unless another type is asked for).
 */
function imageDataUrl(string $type = 'png', int $width = 2, int $height = 2): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    match ($type) {
        'jpeg' => imagejpeg($image),
        'gif' => imagegif($image),
        'webp' => imagewebp($image),
        default => imagepng($image),
    };

    return "data:image/{$type};base64,".base64_encode((string) ob_get_clean());
}

/**
 * The events of a type (of one subject, when given) in the order they happened: `occurred_at`, then `id`.
 *
 * @return Collection<int, Event>
 */
function eventsOf(EventType $type, ?Model $subject = null): Collection
{
    return Event::query()->where('type', $type)
        ->when($subject, fn ($query) => $query->where('subject_type', $subject->getMorphClass())->where('subject_id', $subject->getKey()))
        ->orderBy('occurred_at')->orderBy('id')->get();
}

/**
 * Holds the job of the automation `link_references` (on by default, A452): for a test that does not deal with it and
 * counts relations, events, `updated_at` or queries after a text that names another item. Say why where you call it.
 */
function withoutReferenceLinks(): void
{
    Queue::fake([LinkReferencesJob::class]);
}

/**
 * Sets the automation of the organisation of this key (WEBU-73: one row per key), on or off, with these settings over
 * the defaults of its key; a second call for the same key changes the row.
 *
 * @param  array<string, mixed>  $settings
 */
function automation(AutomationKey $key, bool $on = true, array $settings = []): Automation
{
    return Automation::query()->updateOrCreate(['key' => $key], ['enabled' => $on, 'settings' => [...$key->defaults(), ...$settings]]);
}

/**
 * The problem Authorize::check throws for an ability (the arguments go to the policy).
 */
function refusal(User $user, string $ability, mixed ...$arguments): Problem
{
    try {
        Authorize::check(actor($user), $ability, ...$arguments);
    } catch (Problem $problem) {
        return $problem;
    }

    throw new RuntimeException("[{$ability}] was allowed.");
}

/**
 * The messages of a response at one field (paths with dots such as `states.1.name` are keys of `errors`).
 *
 * @return list<string>|null
 */
function errorsAt(TestResponse $response, string $field): ?array
{
    return $response->json('errors')[$field] ?? null;
}

/**
 * The Problem a call ends with (an action run directly, without REST).
 */
function problemOf(Closure $call): Problem
{
    try {
        $call();
    } catch (Problem $problem) {
        return $problem;
    }

    throw new RuntimeException('The call went through.');
}

/**
 * The field messages a call ends with (an action run directly, without REST and its TrimStrings, P29).
 *
 * @return array<string, list<string>>
 */
function invalidOf(Closure $call): array
{
    try {
        $call();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    throw new RuntimeException('The call went through.');
}

/**
 * Every page of a language below docs/<language>/, as the path without extension (`development`, `concepts/permissions`).
 *
 * @return list<string>
 */
function docsPages(string $language): array
{
    $pages = [];

    foreach (Finder::create()->files()->in(repo_path("docs/{$language}"))->name('*.md') as $file) {
        $pages[] = preg_replace('/\.md$/', '', str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname()));
    }

    return $pages;
}

/**
 * The organization speaks German, and so does the test: the API answers in the language of the account, else of the
 * organization (SetLocale:api, A151), so `app()->setLocale()` alone no longer reaches its texts.
 */
function speakGerman(): void
{
    Organization::current()->update(['locale' => Locale::De]);
    app()->setLocale('de');
}
