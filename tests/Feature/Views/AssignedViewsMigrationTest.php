<?php

use App\Actions\Setup\CreateAssignedViews;
use App\Enums\Locale;
use App\Events\EventType;
use App\Models\Favorite;
use App\Models\User;
use App\Models\View;
use App\Models\WorkItem;

$migration = fn () => require database_path('migrations/2026_12_19_000200_create_assigned_views.php');

it('gives every active person the view „Mir zugewiesen“ with a star, once (WEBU-250)', function () use ($migration) {
    $mara = User::factory()->locale(Locale::De)->create();
    $theo = User::factory()->locale(Locale::En)->create();
    $bot = User::factory()->bot($mara)->create();
    $gone = User::factory()->disabled()->create();

    $migration()->up();
    $migration()->up();

    $views = View::query()->get()->keyBy('created_by');
    expect($views->keys()->sort()->values()->all())->toBe(collect([$mara->id, $theo->id])->sort()->values()->all())
        ->and($views[$mara->id]->name)->toBe('Mir zugewiesen')
        ->and($views[$theo->id]->name)->toBe('Assigned to me')
        ->and($views[$mara->id]->filter)->toBe(CreateAssignedViews::FILTER)
        ->and($views[$mara->id]->display)->toMatchArray(['group_by' => 'category', 'sort' => ['field' => 'priority', 'direction' => 'asc']])
        ->and(Favorite::query()->where('user_id', $mara->id)->where('favoritable_id', $views[$mara->id]->id)->exists())->toBeTrue()
        ->and(eventsOf(EventType::ViewCreated, $views[$mara->id]))->toHaveCount(1)
        ->and(eventsOf(EventType::FavoriteAdded, $views[$mara->id]))->toHaveCount(1);
});

it('passes over a person who already has an own view with this filter', function () {
    $mara = User::factory()->create();
    CreateAssignedViews::run();
    $own = View::query()->where('created_by', $mara->id)->sole();
    $own->update(['name' => 'Meins']);

    expect(CreateAssignedViews::run())->toBe(0)
        ->and(View::query()->where('created_by', $mara->id)->pluck('name')->all())->toBe(['Meins']);
});

it('shows the open items assigned to the reader', function () {
    $mara = User::factory()->create();
    CreateAssignedViews::run();
    $view = View::query()->where('created_by', $mara->id)->sole();
    $open = WorkItem::factory()->create(['assignee_id' => $mara->id]);
    WorkItem::factory()->create();

    $this->actingAs($mara)->getJson("/api/v1/work-items?view={$view->id}")
        ->assertOk()
        ->assertJsonPath('data.*.id', [$open->id]);
});
