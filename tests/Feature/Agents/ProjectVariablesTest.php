<?php

use App\Access\ProjectRole;
use App\Actions\Projects\PurgeProject;
use App\Events\EventType;
use App\Models\Project;
use App\Models\ProjectVariable;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The variables of a project (WEBU-176, spec Projekt-Variablen 4 and 6): set as a whole by its admins, also with a
 * personal token and over MCP, read by name by whoever sees the project; a value left empty keeps the stored one; the
 * event names what was added, replaced and removed; never a value in an answer or an event, never a run token.
 */

it('sets the variables as a whole, keeps a value left empty and names only names', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $this->actingAs(User::factory()->admin()->create());

    $this->getJson('/api/v1/projects/WEB/variables')->assertOk()->assertExactJson(['data' => []]);

    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [
        ['name' => 'STRIPE_SECRET', 'value' => 'sk_test_demo_secret'],
        ['name' => 'stripe_public', 'value' => "pk_test_demo\nline two"],
        ['name' => 'STRIPE_PUBLIC', 'value' => 'pk_test_upper'],
    ]])->assertOk()->assertExactJson(['data' => [['name' => 'STRIPE_PUBLIC'], ['name' => 'STRIPE_SECRET'], ['name' => 'stripe_public']]]);
    $added = eventsOf(EventType::ProjectVariablesUpdated, $project)->sole();
    expect($added->meta)->toMatchArray(['added' => ['STRIPE_PUBLIC', 'STRIPE_SECRET', 'stripe_public'], 'replaced' => [], 'removed' => []]);

    // the same set with the values left empty changes nothing
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [
        ['name' => 'STRIPE_SECRET'], ['name' => 'stripe_public', 'value' => ''], ['name' => 'STRIPE_PUBLIC', 'value' => 'pk_test_upper'],
    ]])->assertOk()->assertJsonCount(3, 'data');
    expect(eventsOf(EventType::ProjectVariablesUpdated, $project))->toHaveCount(1);

    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [
        ['name' => 'STRIPE_SECRET', 'value' => null], ['name' => 'STRIPE_PUBLIC', 'value' => 'pk_test_new'], ['name' => 'SHOP_URL', 'value' => 'https://shop.example.com'],
    ]])->assertOk()->assertExactJson(['data' => [['name' => 'SHOP_URL'], ['name' => 'STRIPE_PUBLIC'], ['name' => 'STRIPE_SECRET']]]);
    expect(eventsOf(EventType::ProjectVariablesUpdated, $project)->last()->meta)
        ->toMatchArray(['added' => ['SHOP_URL'], 'replaced' => ['STRIPE_PUBLIC'], 'removed' => ['stripe_public']])
        ->and(ProjectVariable::query()->where('project_id', $project->id)->orderBy('name')->get()->pluck('value', 'name')->all())
        ->toBe(['SHOP_URL' => 'https://shop.example.com', 'STRIPE_PUBLIC' => 'pk_test_new', 'STRIPE_SECRET' => 'sk_test_demo_secret'])
        // stored encrypted, never in an event or in toArray()
        ->and(DB::table('project_variables')->pluck('value')->implode(' '))->not->toContain('sk_test_demo_secret')
        ->and(json_encode([eventsOf(EventType::ProjectVariablesUpdated)->all(), ProjectVariable::query()->get()->toArray()]))->not->toContain('sk_test');

    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => []])->assertOk()->assertExactJson(['data' => []]);
    expect(eventsOf(EventType::ProjectVariablesUpdated, $project)->last()->meta['removed'])->toBe(['SHOP_URL', 'STRIPE_PUBLIC', 'STRIPE_SECRET']);
});

it('refuses wrong names and values, all in one 422', function () {
    Project::factory()->create(['identifier' => 'WEB']);
    $this->actingAs(User::factory()->admin()->create());
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [['name' => 'KEPT', 'value' => 'stored-value']]])->assertOk();

    $this->putJson('/api/v1/projects/WEB/variables', [])->assertUnprocessable()->assertJsonPath('errors.variables.0', __('field.required'));
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => 'STRIPE=1'])->assertUnprocessable()
        ->assertJsonPath('errors.variables.0', __('field.variables.invalid', ['max' => 30]));
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => array_map(fn (int $i) => ['name' => "VAR_{$i}", 'value' => 'v'], range(1, 31))])
        ->assertUnprocessable()->assertJsonPath('errors.variables.0', __('field.variables.invalid', ['max' => 30]));

    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [
        ['name' => 'NEW_ONE'],
        ['name' => 'WERKBUCH_TOKEN', 'value' => 'x'],
        ['name' => 'git_dir', 'value' => 'x'],
        ['name' => '1ST', 'value' => 'x'],
        ['name' => 'WITH-DASH', 'value' => 'x'],
        ['name' => str_repeat('A', 65), 'value' => 'x'],
        'KEPT',
        ['name' => 'KEPT'],
        ['name' => 'KEPT', 'value' => 'again'],
        ['name' => 'LONG', 'value' => str_repeat('x', 8001)],
        ['name' => 'NUL', 'value' => "a\0b"],
        ['name' => 'NUMBER', 'value' => 42],
    ]])->assertUnprocessable()->assertJsonPath('errors', [
        'variables.0.value' => [__('field.variable.value_required')],
        'variables.1.name' => [__('field.variable.name_reserved')],
        'variables.2.name' => [__('field.variable.name_reserved')],
        'variables.3.name' => [__('field.variable.name_invalid', ['max' => 64])],
        'variables.4.name' => [__('field.variable.name_invalid', ['max' => 64])],
        'variables.5.name' => [__('field.variable.name_invalid', ['max' => 64])],
        'variables.6.name' => [__('field.variable.name_invalid', ['max' => 64])],
        'variables.8.name' => [__('field.variable.name_taken')],
        'variables.9.value' => [__('field.variable.value_invalid', ['max' => 8000])],
        'variables.10.value' => [__('field.variable.value_invalid', ['max' => 8000])],
        'variables.11.value' => [__('field.variable.value_invalid', ['max' => 8000])],
    ]);

    // exactly 30, 64 characters and 8000 characters are fine
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [
        ['name' => str_repeat('A', 64), 'value' => str_repeat('x', 8000)],
        ...array_map(fn (int $i) => ['name' => "VAR_{$i}", 'value' => 'v'], range(1, 29)),
    ]])->assertOk()->assertJsonCount(30, 'data');
});

it('asks for a value anew when the stored one cannot be decrypted', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $this->actingAs(User::factory()->admin()->create());
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [['name' => 'STRIPE_SECRET', 'value' => 'sk_test_old']]])->assertOk();
    // a new APP_KEY
    DB::table('project_variables')->update(['value' => 'not-decryptable']);

    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [['name' => 'STRIPE_SECRET']]])->assertUnprocessable()
        ->assertJsonPath('errors', ['variables.0.value' => [__('field.variable.value_required')]]);
    $this->putJson('/api/v1/projects/WEB/variables', ['variables' => [['name' => 'STRIPE_SECRET', 'value' => 'sk_test_new']]])->assertOk();

    expect(ProjectVariable::query()->sole()->value)->toBe('sk_test_new')
        ->and(eventsOf(EventType::ProjectVariablesUpdated, $project)->last()->meta)->toMatchArray(['added' => [], 'replaced' => ['STRIPE_SECRET'], 'removed' => []]);
});

it('lets whoever sees the project read the names and only its admins set them', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    ProjectVariable::query()->create(['project_id' => $project->id, 'name' => 'STRIPE_SECRET', 'value' => 'sk_test_demo']);

    $this->actingAs(memberOf($project, ProjectRole::Viewer))->getJson('/api/v1/projects/WEB/variables')->assertOk()
        ->assertExactJson(['data' => [['name' => 'STRIPE_SECRET']]]);
    $this->actingAs(memberOf($project, ProjectRole::Member))
        ->putJson('/api/v1/projects/WEB/variables', ['variables' => []])->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.project_agents_admins_only'));
    $this->actingAs(User::factory()->create())->getJson('/api/v1/projects/'.Project::factory()->private()->create()->identifier.'/variables')->assertNotFound();

    expect(ProjectVariable::query()->count())->toBe(1);
});

it('sets with a personal token too, and keeps run tokens away from reading and writing', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $admin = memberOf($project, ProjectRole::Admin);

    $this->withToken(apiToken($admin, ['read', 'write']))
        ->putJson('/api/v1/projects/WEB/variables', ['variables' => [['name' => 'STRIPE_SECRET', 'value' => 'sk_test_token']]])
        ->assertOk()->assertExactJson(['data' => [['name' => 'STRIPE_SECRET']]]);
    $this->getJson('/api/v1/projects/WEB/variables')->assertOk()->assertJsonPath('data.0.name', 'STRIPE_SECRET');
    forgetApiAuth();

    $token = AgentWorld::token(AgentWorld::run(AgentWorld::agent([$project]), WorkItem::factory()->create(['project_id' => $project->id])));
    $this->withToken($token)->getJson('/api/v1/projects/WEB/variables')->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->putJson('/api/v1/projects/WEB/variables', ['variables' => []])->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');

    expect(ProjectVariable::query()->count())->toBe(1);
});

it('reads and sets over MCP without a value', function () {
    $project = Project::factory()->create(['identifier' => 'WEB']);
    $client = McpClient::for($this, apiToken(memberOf($project, ProjectRole::Admin), ['mcp', 'read', 'write']));
    $call = fn (string $tool, array $arguments): array => $client->call($tool, $arguments)['structuredContent'];

    expect($call('manage-agents', ['action' => 'set-project-variables', 'project' => 'WEB', 'input' => ['variables' => [['name' => 'STRIPE_SECRET', 'value' => 'sk_test_mcp']]]]))
        ->toBe(['data' => [['name' => 'STRIPE_SECRET']]])
        ->and($call('agents', ['action' => 'list-project-variables', 'project' => 'WEB']))->toBe(['data' => [['name' => 'STRIPE_SECRET']]])
        ->and(ProjectVariable::query()->sole()->value)->toBe('sk_test_mcp')
        ->and(eventsOf(EventType::ProjectVariablesUpdated, $project))->toHaveCount(1);
});

it('goes with its project', function () {
    $web = Project::factory()->create(['identifier' => 'WEB']);
    $ops = Project::factory()->create(['identifier' => 'OPS']);
    ProjectVariable::query()->create(['project_id' => $web->id, 'name' => 'A', 'value' => 'a']);
    ProjectVariable::query()->create(['project_id' => $ops->id, 'name' => 'A', 'value' => 'b']);

    $web->update(['deleting_at' => now()]);
    PurgeProject::run(Actor::system(User::defaultBot(), 'test'), $web);

    expect(ProjectVariable::query()->pluck('project_id')->all())->toBe([$ops->id]);
});
