<?php

use App\Access\OrgRole;
use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Access\RoleIndex;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\CreateProject;
use App\Events\EventType;
use App\Models\Project;
use App\Models\User;

/** The role of the account in the project, asked of the database; null for none. */
$roleIn = function (User $user, Project $project): ?string {
    app(RoleIndex::class)->forget();

    return (app(RoleIndex::class)->members($project)[$user->id] ?? null)?->value;
};

it('puts a bot in all projects, also in projects created later, but not in archived ones', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    $bot = User::factory()->bot($admin)->create(['name' => 'Lotse']);
    $web = CreateProject::run(actor($admin), ['name' => 'Web', 'identifier' => 'WEB', 'visibility' => 'private']);
    $old = ArchiveProject::run(actor($admin), CreateProject::run(actor($admin), ['name' => 'Alt', 'identifier' => 'OLD']));

    $this->actingAs($admin)->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => true, 'role' => 'viewer'])->assertOk()
        ->assertExactJson(['data' => ['all' => true, 'role' => 'viewer', 'project_ids' => [$web->id]]]);

    expect($roleIn($bot, $web))->toBe('viewer')
        ->and($roleIn($bot, $old))->toBeNull()
        ->and(eventsOf(EventType::ProjectMemberAdded, $web)->last()->changes['member']['new'])->toBe(['user_id' => $bot->id, 'role' => 'viewer'])
        ->and(eventsOf(EventType::UserUpdated, $bot)->sole()->changes)->toBe([
            'all_projects' => ['old' => false, 'new' => true], 'projects_role' => ['old' => 'member', 'new' => 'viewer'],
        ]);

    $ops = CreateProject::run(actor($admin), ['name' => 'Betrieb', 'identifier' => 'OPS']);

    expect($roleIn($bot, $ops))->toBe('viewer')
        ->and(eventsOf(EventType::ProjectMemberAdded, $ops)->sole()->changes['member']['new'])->toBe(['user_id' => $bot->id, 'role' => 'viewer']);

    // restoring brings it back into the archived project
    ArchiveProject::run(actor($admin), $old, false);

    expect($roleIn($bot, $old))->toBe('viewer');
    $this->getJson("/api/v1/bots/{$bot->id}/projects")->assertOk()->assertJsonPath('data.project_ids', collect([$web->id, $old->id, $ops->id])->sort()->values()->all());
});

it('makes a selection exactly the projects of the bot, with the role', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    $bot = User::factory()->bot($admin)->create();
    [$web, $ops, $app] = collect(['WEB', 'OPS', 'APP'])->map(fn (string $id) => CreateProject::run(actor($admin), ['name' => $id, 'identifier' => $id]))->all();
    app(RoleAssignments::class)->setProjectRole($bot, $web, ProjectRole::Viewer);
    app(RoleAssignments::class)->setProjectRole($bot, $ops, ProjectRole::Viewer);

    $this->actingAs($admin)->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => false, 'project_ids' => [strtoupper($ops->id), $app->id]])->assertOk()
        ->assertJsonPath('data.all', false)->assertJsonPath('data.role', 'member')
        ->assertJsonPath('data.project_ids', collect([$ops->id, $app->id])->sort()->values()->all());

    expect($roleIn($bot, $web))->toBeNull()
        ->and($roleIn($bot, $ops))->toBe('member')
        ->and($roleIn($bot, $app))->toBe('member')
        ->and(eventsOf(EventType::ProjectMemberRemoved, $web))->toHaveCount(1)
        ->and(eventsOf(EventType::ProjectMemberRoleChanged, $ops))->toHaveCount(1)
        // nothing about the setting changed
        ->and(eventsOf(EventType::UserUpdated, $bot))->toBeEmpty();

    // an empty selection is no project, and a new project does not get the bot
    $this->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => false, 'project_ids' => []])->assertOk()->assertJsonPath('data.project_ids', []);
    $new = CreateProject::run(actor($admin), ['name' => 'Neu', 'identifier' => 'NEW']);

    expect($roleIn($bot, $ops))->toBeNull()->and($roleIn($bot, $new))->toBeNull();
});

it('takes a bot out of the projects outside the selection when it leaves all projects', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    $bot = User::factory()->bot($admin)->create();
    $web = CreateProject::run(actor($admin), ['name' => 'Web', 'identifier' => 'WEB']);
    $ops = CreateProject::run(actor($admin), ['name' => 'Ops', 'identifier' => 'OPS']);
    $this->actingAs($admin)->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => true])->assertOk();

    // while it is in all projects, a project does not remove it by hand
    $this->deleteJson("/api/v1/projects/WEB/members/{$bot->id}")->assertConflict()->assertJsonPath('reason', 'bot_all_projects');

    $this->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => false, 'project_ids' => [$ops->id]])->assertOk();

    expect($roleIn($bot, $web))->toBeNull()->and($roleIn($bot, $ops))->toBe('member');
    $this->deleteJson("/api/v1/projects/OPS/members/{$bot->id}")->assertNoContent();
});

it('leaves out a deactivated bot and keeps a bot that is a member already', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    $lotse = User::factory()->bot($admin)->create(['all_projects' => true]);
    $off = User::factory()->bot($admin)->disabled()->create(['all_projects' => true]);
    app(RoleAssignments::class)->setOrgRole($lotse, OrgRole::Admin);

    // the bot that creates the project is its admin already and stays that
    $web = CreateProject::run(actor($lotse), ['name' => 'Web', 'identifier' => 'WEB', 'lead_id' => $admin->id]);

    expect($roleIn($lotse, $web))->toBe('admin')
        ->and($roleIn($off, $web))->toBeNull()
        ->and(eventsOf(EventType::ProjectMemberAdded, $web))->toBeEmpty();

    $this->actingAs($admin)->putJson("/api/v1/bots/{$off->id}/projects", ['all' => true])->assertConflict()->assertJsonPath('reason', 'disabled');
});

it('brings a reactivated bot in all projects into the projects made or restored while it was deactivated', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    // archived before the bot came, so it never was a member there
    $old = ArchiveProject::run(actor($admin), CreateProject::run(actor($admin), ['name' => 'Alt', 'identifier' => 'OLD']));
    $lotse = User::factory()->bot($admin)->create(['all_projects' => true, 'projects_role' => 'viewer']);
    $web = CreateProject::run(actor($admin), ['name' => 'Web', 'identifier' => 'WEB']);
    $this->actingAs($admin)->postJson("/api/v1/users/{$lotse->id}/deactivate")->assertOk();

    $new = CreateProject::run(actor($admin), ['name' => 'Neu', 'identifier' => 'NEW']);
    ArchiveProject::run(actor($admin), $old, false);
    $gone = ArchiveProject::run(actor($admin), CreateProject::run(actor($admin), ['name' => 'Weg', 'identifier' => 'GONE']));

    expect($roleIn($lotse, $new))->toBeNull()->and($roleIn($lotse, $old))->toBeNull();

    $this->postJson("/api/v1/users/{$lotse->id}/reactivate")->assertOk();

    // the projects it lacks, with its role; the one it kept stays, an archived one waits for its restore
    expect($roleIn($lotse, $web))->toBe('viewer')
        ->and($roleIn($lotse, $new))->toBe('viewer')
        ->and($roleIn($lotse, $old))->toBe('viewer')
        ->and($roleIn($lotse, $gone))->toBeNull()
        ->and(eventsOf(EventType::ProjectMemberAdded, $new)->sole()->changes['member']['new'])->toBe(['user_id' => $lotse->id, 'role' => 'viewer'])
        ->and(eventsOf(EventType::ProjectMemberAdded, $web))->toHaveCount(1);
});

it('brings a reactivated bot without all projects into no project', function () use ($roleIn) {
    $admin = User::factory()->admin()->create();
    $kira = User::factory()->bot($admin)->disabled()->create();
    $web = CreateProject::run(actor($admin), ['name' => 'Web', 'identifier' => 'WEB']);

    $this->actingAs($admin)->postJson("/api/v1/users/{$kira->id}/reactivate")->assertOk();

    expect($roleIn($kira, $web))->toBeNull();
});

it('lets only org admins keep the projects of a bot, and only of a bot', function () {
    $admin = User::factory()->admin()->create();
    $person = User::factory()->create();
    $bot = User::factory()->bot($person)->create();

    $this->actingAs($person)->getJson("/api/v1/bots/{$bot->id}/projects")->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.bot_projects_admins_only'));
    $this->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => true])->assertForbidden();

    $this->actingAs($admin)->getJson("/api/v1/bots/{$person->id}/projects")->assertNotFound();
    $this->putJson("/api/v1/bots/{$person->id}/projects", ['all' => true])->assertNotFound();
    $this->getJson("/api/v1/bots/{$bot->id}/projects")->assertOk()->assertExactJson(['data' => ['all' => false, 'role' => 'member', 'project_ids' => []]]);

    expect($bot->refresh()->all_projects)->toBeFalse();
});

it('refuses projects that do not exist or are archived, a missing selection and an unknown role', function () {
    $admin = User::factory()->admin()->create();
    $bot = User::factory()->bot($admin)->create();
    $old = ArchiveProject::run(actor($admin), CreateProject::run(actor($admin), ['name' => 'Alt', 'identifier' => 'OLD']));

    $this->actingAs($admin)->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => false, 'project_ids' => [$old->id, 'nope']])->assertUnprocessable()
        ->assertJsonPath('errors', ['project_ids.0' => [__('field.project_ids.unknown')], 'project_ids.1' => [__('field.project_ids.unknown')]]);
    $this->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => false])->assertUnprocessable()
        ->assertJsonPath('errors.project_ids', [__('field.project_ids.required')]);
    $this->putJson("/api/v1/bots/{$bot->id}/projects", ['all' => true, 'role' => 'owner'])->assertUnprocessable()
        ->assertJsonPath('errors.role', [__('field.project_role.unknown')]);
    $this->putJson("/api/v1/bots/{$bot->id}/projects", [])->assertUnprocessable()->assertJsonValidationErrors('all');

    expect($bot->refresh()->all_projects)->toBeFalse();
});
