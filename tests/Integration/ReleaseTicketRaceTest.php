<?php

use App\Actions\GitHub\LinkRepository;
use App\Actions\Releases\SyncReleaseTickets;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\ReleaseTicket;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\FakeGitHub;
use Tests\Support\RaceConnections;

/*
 * WEBU-102 (A816, acceptance 6): two syncs of the release tickets of a project at once (two pushes, the same delivery
 * twice) make one ticket: the second waits at the row of the project and finds the ticket the first made.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

it('makes one release ticket when two syncs run at once', function () {
    $github = FakeGitHub::connected();
    $project = Project::factory()->identifier('WEB')->create();
    FakeGitHub::link($project);
    LinkRepository::run(Actor::system(User::factory()->admin()->create(), 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'release' => ['mode' => 'tags']]);
    $item = WorkItem::factory()->for($project)->create();
    $github->commit("feat: {$item->key}");
    $sync = fn () => SyncReleaseTickets::run(Actor::automation(SyncReleaseTickets::REASON)->quietly(), $project->id);

    RaceConnections::hold($sync);
    RaceConnections::expectLockWait(RaceConnections::second($sync), 'projects');
    RaceConnections::release();

    expect(RaceConnections::second($sync))->toBe('synced')
        ->and(ReleaseTicket::query()->count())->toBe(1)
        ->and(ProjectRepository::query()->sole()->release_open_item_id)->toBe(ReleaseTicket::query()->sole()->work_item_id);
});
