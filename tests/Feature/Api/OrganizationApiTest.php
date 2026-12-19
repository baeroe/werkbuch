<?php

use App\Actions\Organization\UpdateOrganization;
use App\Actions\Projects\UpdateProject;
use App\Actions\Users\UpdateUser;
use App\Events\EventType;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Support\ImageInput;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileUnacceptableForCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

beforeEach(function () {
    Storage::fake('local');
});

it('lets an org admin change the organization and records what changed', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->patchJson('/api/v1/organization', ['name' => ' Feldwerk ', 'timezone' => 'Europe/Berlin', 'week_start' => 0])
        ->assertOk()->assertJsonPath('data.name', 'Feldwerk')->assertJsonPath('data.week_start', 0);
    $event = eventsOf(EventType::OrganizationUpdated)->sole();
    expect($event->type)->toBe(EventType::OrganizationUpdated)
        ->and($event->changes)->toMatchArray(['name' => ['old' => config('app.name'), 'new' => 'Feldwerk'], 'timezone' => ['old' => 'UTC', 'new' => 'Europe/Berlin']]);
});

it('names the field of every invalid value', function (array $input, string $field) {
    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', $input)
        ->assertUnprocessable()->assertJsonPath('reason', 'validation_failed')->assertJsonValidationErrors([$field]);
})->with([[['name' => ' '], 'name'], [['locale' => 'fr'], 'locale'], [['timezone' => 'Mars/Olympus'], 'timezone'], [['week_start' => 3], 'week_start'], [['logo_url' => 'data:image/svg+xml;base64,PHN2Zy8+'], 'logo_url']]);

it('explains every invalid value with the sentence of the field', function () {
    speakGerman();

    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', [
        'name' => str_repeat('x', 121), 'locale' => 'fr', 'timezone' => 'Mars/Olympus', 'week_start' => 3,
        'logo_url' => 'data:image/png;base64,'.base64_encode('no picture'),
    ])->assertUnprocessable()
        ->assertJsonPath('errors.name.0', 'Der Name darf höchstens 120 Zeichen haben.')
        ->assertJsonPath('errors.locale.0', 'Diese Sprache gibt es nicht.')
        ->assertJsonPath('errors.timezone.0', 'Diese Zeitzone gibt es nicht.')
        ->assertJsonPath('errors.week_start.0', 'Die Woche beginnt am Montag oder Sonntag.')
        ->assertJsonPath('errors.logo_url.0', __('field.image.invalid'));

    $this->patchJson('/api/v1/organization', ['name' => null])->assertJsonPath('errors.name.0', 'Der Name darf nicht leer sein.');
    expect(eventsOf(EventType::OrganizationUpdated)->count())->toBe(0);
});

it('refuses members with the sentence of the clickdummy', function () {
    speakGerman();

    $this->actingAs(User::factory()->create())->patchJson('/api/v1/organization', ['name' => 'Mine'])
        ->assertForbidden()->assertJsonPath('reason', 'forbidden')
        ->assertJsonPath('detail', 'Die Organisation ändern nur Org-Admins.');
    expect(Organization::current()->name)->toBe(config('app.name'));
});

it('shows the organization to every account', function (Closure $account) {
    $org = Organization::current();

    $this->actingAs($account())->getJson('/api/v1/organization')->assertOk()->assertExactJson(['data' => [
        'id' => $org->id, 'name' => $org->name, 'locale' => 'en', 'timezone' => 'UTC', 'week_start' => 1, 'logo_url' => null,
        'manager_interval' => 15, 'werkbuch_project_id' => null,
    ]]);
})->with([
    'member' => [fn () => User::factory()->create()],
    'admin' => [fn () => User::factory()->admin()->create()],
    'bot' => [fn () => User::factory()->bot()->create()],
]);

it('records nothing and writes nothing when nothing changes', function () {
    $org = Organization::current();
    $updatedAt = $org->updated_at;

    $this->travel(5)->minutes();
    $this->actingAs(User::factory()->admin()->create())
        ->patchJson('/api/v1/organization', ['name' => $org->name, 'locale' => 'en', 'timezone' => 'UTC', 'week_start' => 1, 'logo_url' => null])
        ->assertOk()->assertJsonPath('data.name', $org->name);

    expect(eventsOf(EventType::OrganizationUpdated)->count())->toBe(0)->and($org->fresh()?->updated_at?->equalTo($updatedAt))->toBeTrue();
});

it('sets the logo from a data URL, keeps it when the URL comes back and removes it with null', function () {
    $this->actingAs(User::factory()->admin()->create());

    $url = $this->patchJson('/api/v1/organization', ['logo_url' => imageDataUrl()])->assertOk()->json('data.logo_url');
    $media = Media::query()->sole();
    expect($url)->toBe(url("/media/{$media->uuid}"))
        ->and($media->collection_name)->toBe('logo')->and($media->mime_type)->toBe('image/png')
        ->and(eventsOf(EventType::OrganizationUpdated)->sole()->changes)->toBe(['logo_url' => ['old' => null, 'new' => $url]]);

    // the form sends the current URL back unchanged: nothing happens
    $this->patchJson('/api/v1/organization', ['logo_url' => $url])->assertOk()->assertJsonPath('data.logo_url', $url);
    expect(eventsOf(EventType::OrganizationUpdated)->count())->toBe(1);

    // a new picture replaces the old one
    $next = $this->patchJson('/api/v1/organization', ['logo_url' => imageDataUrl('webp')])->assertOk()->json('data.logo_url');
    expect($next)->not->toBe($url)->and(Media::query()->sole()->mime_type)->toBe('image/webp');

    $this->patchJson('/api/v1/organization', ['logo_url' => null])->assertOk()->assertJsonPath('data.logo_url', null);
    expect(Media::query()->count())->toBe(0)
        ->and(eventsOf(EventType::OrganizationUpdated)->last()?->changes)->toBe(['logo_url' => ['old' => $next, 'new' => null]]);
});

it('takes PNG, JPEG, WebP and GIF', function (string $type) {
    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', ['logo_url' => imageDataUrl($type)])->assertOk();

    expect(Media::query()->sole()->mime_type)->toBe("image/{$type}");
})->with(['png', 'jpeg', 'webp', 'gif']);

it('refuses pictures that are not what they claim, broken or too large', function (Closure $value, string $key) {
    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', ['logo_url' => $value()])
        ->assertUnprocessable()->assertJsonPath('errors.logo_url.0', __($key, ['max' => 2]));
    expect(Media::query()->count())->toBe(0);
})->with([
    'not a data URL' => [fn () => 'https://example.com/logo.png', 'field.image.invalid'],
    'a PNG that is a JPEG' => [fn () => str_replace('data:image/jpeg', 'data:image/png', imageDataUrl('jpeg')), 'field.image.invalid'],
    'broken base64' => [fn () => 'data:image/png;base64,***', 'field.image.invalid'],
    'empty' => [fn () => 'data:image/png;base64,', 'field.image.invalid'],
    'too large' => [fn () => 'data:image/png;base64,'.base64_encode(str_repeat('x', 2 * 1024 * 1024 + 1)), 'field.image.too_large'],
]);

it('replaces the current organization of the request after a change', function () {
    $admin = User::factory()->admin()->create();
    $before = Organization::current();

    $after = UpdateOrganization::run(actor($admin), ['name' => 'Feldwerk', 'locale' => 'de']);

    expect(Organization::current())->toBe($after)->not->toBe($before)
        ->and(Organization::current()->name)->toBe('Feldwerk')
        ->and(eventsOf(EventType::OrganizationUpdated)->sole()->changes)->toBe(['name' => ['old' => config('app.name'), 'new' => 'Feldwerk'], 'locale' => ['old' => 'en', 'new' => 'de']]);
});

it('says what is wrong with values of the wrong type', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->patchJson('/api/v1/organization', ['name' => 123, 'timezone' => 5, 'logo_url' => ['data:image/png;base64,']])
        ->assertUnprocessable()
        ->assertJsonPath('errors.name', [__('field.name.invalid')])
        ->assertJsonPath('errors.timezone', [__('field.timezone.unknown')])
        ->assertJsonPath('errors.logo_url', [__('field.image.invalid')]);
});

it('refuses a data URL with a trailing line break', function () {
    // straight into the action: over HTTP the middleware would trim it away
    $admin = User::factory()->admin()->create();

    expect(fn () => UpdateOrganization::run(actor($admin), ['logo_url' => imageDataUrl()."\n"]))->toThrow(ValidationException::class);
    expect(Media::query()->count())->toBe(0);
});

it('refuses pictures larger than 4096 pixels on a side', function (int $width, int $height) {
    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', ['logo_url' => imageDataUrl('png', $width, $height)])
        ->assertUnprocessable()->assertJsonPath('errors.logo_url.0', __('field.image.too_wide', ['max' => 4096]));
})->with([[4097, 1], [1, 4097]]);

it('takes a picture of exactly 4096 pixels on a side', function () {
    $this->actingAs(User::factory()->admin()->create())->patchJson('/api/v1/organization', ['logo_url' => imageDataUrl('png', 4096, 1)])->assertOk();
});

it('lets the logo collection take only pictures', function () {
    expect(fn () => Organization::current()->addMediaFromString('<svg/>')->usingFileName('logo.svg')->toMediaCollection('logo'))
        ->toThrow(FileUnacceptableForCollection::class);
});

it('removes the file of the old logo once the change is committed', function () {
    $admin = User::factory()->admin()->create();
    UpdateOrganization::run(actor($admin), ['logo_url' => imageDataUrl()]);
    $old = Media::query()->sole()->getPathRelativeToRoot();

    UpdateOrganization::run(actor($admin), ['logo_url' => imageDataUrl('gif')]);

    expect(Storage::disk('local')->exists($old))->toBeFalse()
        ->and(Storage::disk('local')->exists(Media::query()->sole()->getPathRelativeToRoot()))->toBeTrue();
});

it('keeps the old logo whole when the change fails after the picture was applied', function (?string $next) {
    $admin = User::factory()->admin()->create();
    UpdateOrganization::run(actor($admin), ['logo_url' => imageDataUrl()]);
    $old = Media::query()->sole();
    $url = ImageInput::url(Organization::query()->sole(), 'logo');

    // the event is written after the picture: failing there rolls back the transaction of the change
    Event::creating(fn () => throw new RuntimeException('event store down'));

    expect(fn () => UpdateOrganization::run(actor($admin), ['logo_url' => $next === null ? null : imageDataUrl($next)]))
        ->toThrow(RuntimeException::class, 'event store down');

    expect(Media::query()->pluck('uuid')->all())->toBe([$old->uuid])
        ->and(Storage::disk('local')->exists($old->getPathRelativeToRoot()))->toBeTrue()
        // the new picture was written before the failure: a rollback takes its file away, no folder is left behind
        ->and(Storage::disk('local')->allFiles())->toBe([$old->getPathRelativeToRoot()])
        ->and(Storage::disk('local')->allDirectories())->toBe([dirname($old->getPathRelativeToRoot())])
        ->and(ImageInput::url(Organization::query()->sole(), 'logo'))->toBe($url);
    $this->actingAs($admin)->get("/media/{$old->uuid}")->assertOk();
})->with(['replaced' => 'webp', 'removed' => null]);

it('leaves no file of the new picture behind when the change of an avatar or a project image rolls back', function (string $kind) {
    $admin = User::factory()->admin()->create();
    $project = Project::factory()->create();
    $run = fn (string $url) => $kind === 'avatar'
        ? UpdateUser::run(actor($admin), $admin, ['avatar_url' => $url])
        : UpdateProject::run(actor($admin), $project, ['image_url' => $url]);
    $owner = fn () => $kind === 'avatar' ? $admin->fresh() : $project->fresh();
    $run(imageDataUrl());
    $media = Media::query()->sole();
    $old = $media->getPathRelativeToRoot();
    $url = ImageInput::url($owner(), $kind);

    Event::creating(fn () => throw new RuntimeException('event store down'));
    expect(fn () => $run(imageDataUrl('gif')))->toThrow(RuntimeException::class, 'event store down');

    // the old picture stays whole: its row, its address and its file
    expect(Media::query()->pluck('uuid')->all())->toBe([$media->uuid])
        ->and(ImageInput::url($owner(), $kind))->toBe($url)->not->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([$old])
        ->and(Storage::disk('local')->allDirectories())->toBe([dirname($old)]);
})->with(['avatar', 'project image' => 'image']);
