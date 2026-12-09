<?php

use App\Access\ProjectRole;
use App\Actions\Automations\ListAutomations;
use App\Actions\Automations\SaveAutomation;
use App\Domain\Automations\AutomationKey;
use App\Events\EventType;
use App\Models\Automation;
use App\Models\Project;
use App\Models\User;
use App\Support\Automations;
use Illuminate\Support\Facades\DB;

// Switching the automations of the organisation (spec 4.13, WEBU-73): six, one setting for every project, all but
// link_references off, changed only by org admins, one event per real change.

/** Mara, an org admin, and Tom, the admin of a project but no org admin. */
$world = function (): array {
    $mara = User::factory()->admin()->create(['name' => 'Mara']);
    $tom = User::factory()->create(['name' => 'Tom']);
    Project::factory()->identifier('WEB')->member($tom, ProjectRole::Admin)->create();

    return [$mara, $tom];
};

/** What an automation reads as: key, enabled and settings. */
$shape = fn (Automation $a): array => ['key' => $a->key->value, 'enabled' => $a->enabled, 'settings' => $a->settings, 'stored' => $a->exists];

it('lists six automations, link_references on without a row, for every account', function () use ($world, $shape) {
    [, $tom] = $world();

    expect(array_map($shape, ListAutomations::run(actor($tom))))->toBe([
        ['key' => 'auto_archive', 'enabled' => false, 'settings' => ['days' => 30], 'stored' => false],
        ['key' => 'auto_close', 'enabled' => false, 'settings' => ['days' => 90], 'stored' => false],
        ['key' => 'close_parent', 'enabled' => false, 'settings' => [], 'stored' => false],
        ['key' => 'assign_on_start', 'enabled' => false, 'settings' => [], 'stored' => false],
        ['key' => 'link_references', 'enabled' => true, 'settings' => [], 'stored' => false],
        ['key' => 'children_from_backlog', 'enabled' => false, 'settings' => [], 'stored' => false],
    ])
        ->and(ListAutomations::run(actor(User::factory()->create())))->toHaveCount(6)
        ->and(Automation::query()->count())->toBe(0);
});

it('lists the stored ones with the missing ones in the order of the keys, in one query', function () use ($shape) {
    automation(AutomationKey::AssignOnStart);
    automation(AutomationKey::AutoArchive, true, ['days' => 7]);
    automation(AutomationKey::CloseParent, false);

    DB::enableQueryLog();
    $all = Automations::of();
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBe(1)
        ->and(array_keys($all))->toBe(['auto_archive', 'auto_close', 'close_parent', 'assign_on_start', 'link_references', 'children_from_backlog'])
        ->and(array_map($shape, array_values($all)))->toBe([
            ['key' => 'auto_archive', 'enabled' => true, 'settings' => ['days' => 7], 'stored' => true],
            ['key' => 'auto_close', 'enabled' => false, 'settings' => ['days' => 90], 'stored' => false],
            ['key' => 'close_parent', 'enabled' => false, 'settings' => [], 'stored' => true],
            ['key' => 'assign_on_start', 'enabled' => true, 'settings' => [], 'stored' => true],
            ['key' => 'link_references', 'enabled' => true, 'settings' => [], 'stored' => false],
            ['key' => 'children_from_backlog', 'enabled' => false, 'settings' => [], 'stored' => false],
        ])
        ->and(Automations::enabled(AutomationKey::AutoArchive)?->settings)->toBe(['days' => 7])
        ->and(Automations::enabled(AutomationKey::AutoClose))->toBeNull()
        ->and(Automations::enabled(AutomationKey::CloseParent))->toBeNull();
});

it('reads link_references as enabled without a row and as off with a row that says so', function () {
    $unstored = Automations::enabled(AutomationKey::LinkReferences);
    expect($unstored?->enabled)->toBeTrue()
        ->and($unstored?->exists)->toBeFalse();

    automation(AutomationKey::LinkReferences, false);
    expect(Automations::enabled(AutomationKey::LinkReferences))->toBeNull();

    automation(AutomationKey::LinkReferences);
    expect(Automations::enabled(AutomationKey::LinkReferences)?->exists)->toBeTrue();
});

it('switches Auto-Archive on with 30 days and writes one event without a project', function () use ($world, $shape) {
    [$mara] = $world();

    $saved = SaveAutomation::run(actor($mara), 'auto_archive', ['enabled' => true, 'settings' => ['days' => 30]]);
    $event = eventsOf(EventType::AutomationUpdated)->sole();

    expect($shape($saved))->toBe(['key' => 'auto_archive', 'enabled' => true, 'settings' => ['days' => 30], 'stored' => true])
        ->and(Automation::query()->sole()->only(['id', 'enabled', 'settings']))->toBe(['id' => $saved->id, 'enabled' => true, 'settings' => ['days' => 30]])
        ->and($event->actor_id)->toBe($mara->id)
        ->and($event->subject_type)->toBe('automation')
        ->and($event->subject_id)->toBe($saved->id)
        ->and($event->project_id)->toBeNull()
        ->and($event->changes)->toBe(['enabled' => ['old' => false, 'new' => true]]);

    // the days of a stored one: one event with only the days, the switch untouched
    SaveAutomation::run(actor($mara), 'auto_archive', ['enabled' => '1', 'settings' => ['days' => 7]]);

    expect(eventsOf(EventType::AutomationUpdated)->last()?->changes)->toBe(['days' => ['old' => 30, 'new' => 7]])
        ->and(Automation::query()->sole()->settings)->toBe(['days' => 7])
        ->and(Automation::query()->sole()->id)->toBe($saved->id);
});

it('keeps the settings it is not sent and takes only the settings of its key', function () use ($world, $shape) {
    [$mara] = $world();

    SaveAutomation::run(actor($mara), 'auto_close', ['enabled' => true, 'settings' => ['days' => 60, 'state_id' => 'x', 'other' => 1]]);
    $kept = SaveAutomation::run(actor($mara), 'auto_close', ['enabled' => false]);
    $parent = SaveAutomation::run(actor($mara), 'close_parent', ['enabled' => true, 'settings' => ['days' => 5]]);

    expect($shape($kept))->toBe(['key' => 'auto_close', 'enabled' => false, 'settings' => ['days' => 60], 'stored' => true])
        ->and(eventsOf(EventType::AutomationUpdated)->first()?->changes)->toBe(['enabled' => ['old' => false, 'new' => true], 'days' => ['old' => 90, 'new' => 60]])
        ->and($parent->settings)->toBe([])
        ->and(eventsOf(EventType::AutomationUpdated)->last()?->changes)->toBe(['enabled' => ['old' => false, 'new' => true]]);
});

it('refuses days out of range and an input of the wrong form', function () use ($world) {
    [$mara] = $world();
    $save = fn (string $key, array $input) => invalidOf(fn () => SaveAutomation::run(actor($mara), $key, $input));
    $days = __('field.settings.days', ['min' => 1, 'max' => 3650]);

    expect($save('auto_archive', ['enabled' => true, 'settings' => ['days' => 0]]))->toBe(['settings.days' => [$days]])
        ->and($save('auto_archive', ['enabled' => true, 'settings' => ['days' => 3651]]))->toBe(['settings.days' => [$days]])
        ->and($save('auto_archive', ['enabled' => true, 'settings' => ['days' => 1.5]]))->toBe(['settings.days' => [$days]])
        ->and($save('auto_archive', ['enabled' => true, 'settings' => ['days' => '30']]))->toBe(['settings.days' => [$days]])
        ->and($save('auto_close', ['enabled' => true, 'settings' => ['days' => null]]))->toBe(['settings.days' => [$days]])
        ->and($save('auto_archive', ['enabled' => 'yes']))->toBe(['enabled' => [__('field.boolean')]])
        ->and($save('auto_archive', []))->toBe(['enabled' => [__('field.required')]])
        ->and($save('auto_archive', ['enabled' => null]))->toBe(['enabled' => [__('field.required')]])
        ->and($save('auto_archive', ['enabled' => true, 'settings' => 'days']))->toBe(['settings' => [__('field.settings.object')]])
        ->and($save('auto_archive', ['enabled' => true, 'settings' => [30]]))->toBe(['settings' => [__('field.settings.object')]])
        ->and(Automation::query()->count())->toBe(0)
        ->and(eventsOf(EventType::AutomationUpdated))->toHaveCount(0);
});

it('lets every account read and only org admins change (403 automations_admins_only)', function () use ($world) {
    [, $tom] = $world();

    $refusal = problemOf(fn () => SaveAutomation::run(actor($tom), 'auto_archive', ['enabled' => true]));

    expect(ListAutomations::run(actor($tom)))->toHaveCount(6)
        ->and($refusal->status)->toBe(403)
        ->and($refusal->detail)->toBe(__('problem.detail.automations_admins_only'))
        ->and(SaveAutomation::run(actor(User::factory()->admin()->create()), 'assign_on_start', ['enabled' => true])->enabled)->toBeTrue()
        ->and(SaveAutomation::run(actor(User::defaultBot()), 'assign_on_start', ['enabled' => false])->enabled)->toBeFalse();
});

it('answers an unknown key with a 404 before anything else', function () use ($world) {
    [$mara, $tom] = $world();

    expect(problemOf(fn () => SaveAutomation::run(actor($mara), 'auto_nothing', ['enabled' => true]))->status)->toBe(404)
        ->and(problemOf(fn () => SaveAutomation::run(actor($tom), 'AUTO_ARCHIVE', []))->status)->toBe(404);
});

it('writes no event when nothing changes', function () use ($world, $shape) {
    [$mara] = $world();

    // the defaults of a key without a row: nothing to store
    $unstored = SaveAutomation::run(actor($mara), 'auto_archive', ['enabled' => false, 'settings' => ['days' => 30]]);

    expect($shape($unstored))->toBe(['key' => 'auto_archive', 'enabled' => false, 'settings' => ['days' => 30], 'stored' => false])
        ->and(Automation::query()->count())->toBe(0);

    $saved = SaveAutomation::run(actor($mara), 'auto_archive', ['enabled' => true, 'settings' => ['days' => 30]]);
    $this->travel(5)->minutes();
    $again = SaveAutomation::run(actor($mara), 'auto_archive', ['enabled' => true, 'settings' => ['days' => 30]]);

    expect(eventsOf(EventType::AutomationUpdated))->toHaveCount(1)
        ->and($again->id)->toBe($saved->id)
        ->and($again->updated_at?->toJSON())->toBe($saved->updated_at?->toJSON());
});

it('writes nothing when link_references is switched on without a row', function () use ($world) {
    [$mara] = $world();

    $saved = SaveAutomation::run(actor($mara), 'link_references', ['enabled' => true]);

    expect($saved->enabled)->toBeTrue()
        ->and($saved->exists)->toBeFalse()
        ->and(Automation::query()->count())->toBe(0)
        ->and(eventsOf(EventType::AutomationUpdated))->toHaveCount(0);
});

it('stores a row and an event when link_references is switched off', function () use ($world) {
    [$mara] = $world();

    $saved = SaveAutomation::run(actor($mara), 'link_references', ['enabled' => false]);
    $event = eventsOf(EventType::AutomationUpdated)->sole();

    expect($saved->enabled)->toBeFalse()
        ->and($saved->exists)->toBeTrue()
        ->and(Automation::query()->sole()->enabled)->toBeFalse()
        ->and($event->changes)->toBe(['enabled' => ['old' => true, 'new' => false]])
        ->and($event->project_id)->toBeNull();
});
