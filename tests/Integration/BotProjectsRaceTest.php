<?php

use App\Access\RoleIndex;
use App\Actions\Projects\ArchiveProject;
use App\Actions\Projects\CreateProject;
use App\Actions\Users\DeactivateUser;
use App\Actions\Users\ReactivateUser;
use App\Models\Project;
use App\Models\User;
use Tests\Support\RaceConnections;

/*
 * A bot in all projects joins a restored project (ArchiveProject) and, once reactivated, every project it lacks
 * (ReactivateUser, WEBU-273). Each reads what the other one changes: the restore reads the active bots, the reactivation
 * the projects that are not archived. The restore holds the organisation shared, the reactivation exclusively, so one
 * waits for the other and then sees its change; with two shared locks both read the old state and the bot was missing.
 * Two connections as in ProjectMemberRaceTest.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

$world = function (): array {
    $admin = User::factory()->admin()->create();
    $old = ArchiveProject::run(actor($admin), CreateProject::run(actor($admin), ['name' => 'Alt', 'identifier' => 'OLD']));
    $lotse = User::factory()->bot($admin)->create(['all_projects' => true]);
    DeactivateUser::run(actor($admin), $lotse);

    // on the default connection, whichever: the actions write through these models (as ProjectMemberRaceTest)
    return [$admin, $old->setConnection(null), $lotse->setConnection(null)];
};

$memberOfOld = function (User $bot, Project $old): bool {
    app(RoleIndex::class)->forget();

    return array_key_exists($bot->id, app(RoleIndex::class)->members($old));
};

it('makes the reactivation wait for a restore and then brings the bot into the restored project', function () use ($world, $memberOfOld) {
    [$admin, $old, $lotse] = $world();

    // connection 1: the project comes back while the bot is still deactivated, the transaction stays open
    RaceConnections::hold(fn () => ArchiveProject::run(actor($admin), $old, false));

    // connection 2: the reactivation waits instead of reading the project as archived
    RaceConnections::expectLockWait(RaceConnections::second(fn () => ReactivateUser::run(actor($admin), $lotse)), 'organization');

    RaceConnections::release();
    RaceConnections::second(fn () => ReactivateUser::run(actor($admin), $lotse));

    expect($memberOfOld($lotse, $old))->toBeTrue();
});

it('makes a restore wait for the reactivation and then brings the bot into the restored project', function () use ($world, $memberOfOld) {
    [$admin, $old, $lotse] = $world();

    // connection 1: the bot comes back while the project is still archived, the transaction stays open
    RaceConnections::hold(fn () => ReactivateUser::run(actor($admin), $lotse));

    // connection 2: the restore waits instead of reading the bot as deactivated
    RaceConnections::expectLockWait(RaceConnections::second(fn () => ArchiveProject::run(actor($admin), $old, false)), 'organization', sqlEnd: 'lock in share mode');

    RaceConnections::release();
    RaceConnections::second(fn () => ArchiveProject::run(actor($admin), $old, false));

    expect($memberOfOld($lotse, $old))->toBeTrue();
});
