<?php

use App\Access\ProjectRole;
use App\Access\Visibility;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\DeleteProject;
use App\Actions\Projects\PurgeProject as PurgeProjectAction;
use App\Actions\Projects\UpdateProject;
use App\Actions\WorkItems\CreateWorkItem;
use App\Domain\Automations\AutomationKey;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Jobs\PurgeProject;
use App\Models\Attachment;
use App\Models\Automation;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\Label;
use App\Models\Page;
use App\Models\PageVersion;
use App\Models\Project;
use App\Models\ProjectIdentifier;
use App\Models\ProjectMember;
use App\Models\ProjectType;
use App\Models\Template;
use App\Models\TemplateRun;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemRelation;
use App\Models\WorkItemSubscriber;
use App\Models\WorkItemType;
use App\Models\WorkItemValue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

beforeEach(function () {
    Storage::fake('local');
});

/**
 * A project WEB with a former identifier, a picture, a member and a favorite.
 *
 * @return array{Project, User, User}
 */
function projectToDelete(): array
{
    $admin = User::factory()->create();
    $web = CreateProject::run(actor($admin), ['name' => 'Website', 'identifier' => 'SITE', 'image_url' => imageDataUrl()]);
    UpdateProject::run(actor($admin), $web, ['identifier' => 'WEB']);
    $member = memberOf($web, ProjectRole::Member);
    Favorite::factory()->create(['user_id' => $member->id, 'favoritable_type' => $web->getMorphClass(), 'favoritable_id' => $web->id]);

    return [$web->fresh() ?? throw new RuntimeException('gone'), $admin, $member];
}

it('accepts the deletion and hides the project from everybody at once', function () {
    Queue::fake();
    [$web, $admin, $member] = projectToDelete();
    $orgAdmin = User::factory()->admin()->create();
    // the visible projects are kept for the request, and in a test across calls (P33)
    $this->actingAs($member)->getJson('/api/v1/projects')->assertJsonPath('meta.total', 1);
    $this->actingAs($orgAdmin)->getJson('/api/v1/projects')->assertJsonPath('meta.total', 1);

    $this->actingAs($admin)->deleteJson('/api/v1/projects/WEB')->assertStatus(202)->assertNoContent(202);

    foreach ([$admin, $member, $orgAdmin, User::defaultBot()] as $account) {
        $this->actingAs($account)->getJson('/api/v1/projects/WEB')->assertNotFound();
        $this->getJson('/api/v1/projects?include_archived=1')->assertJsonPath('meta.total', 0);
    }

    expect($web->fresh()?->deleting_at)->not->toBeNull()
        ->and(Visibility::projectIds($orgAdmin)->all())->toBe([]);
    Queue::assertPushedOn('bulk', PurgeProject::class, fn (PurgeProject $job) => $job->projectId === $web->id && $job->actorId === $admin->id);
});

it('purges the project and everything that hangs on it, keeping its events', function () {
    [$web, $admin] = projectToDelete();
    $image = Media::query()->sole();
    $other = CreateProject::run(actor($admin), ['name' => 'Andere', 'identifier' => 'APP']);

    // the queue runs synchronously: the purge follows the commit
    $this->actingAs($admin)->deleteJson('/api/v1/projects/WEB')->assertStatus(202);

    expect(Project::query()->find($web->id))->toBeNull()
        ->and(ProjectMember::query()->where('project_id', $web->id)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('team_id', $web->id)->count())->toBe(0)
        ->and(Favorite::query()->where('favoritable_id', $web->id)->count())->toBe(0)
        ->and(ProjectIdentifier::query()->where('project_id', $web->id)->count())->toBe(0)
        ->and(ProjectType::query()->where('project_id', $web->id)->count())->toBe(0)
        ->and(ProjectType::query()->where('project_id', $other->id)->count())->toBe(3)
        ->and(Media::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($image->getPathRelativeToRoot()))->toBeFalse()
        // the other project keeps its own
        ->and(Visibility::roleIn($admin, $other))->toBe(ProjectRole::Admin);

    $deleted = Event::query()->where('type', EventType::ProjectDeleted)->sole();
    expect($deleted->project_id)->toBe($web->id)
        ->and($deleted->actor_id)->toBe($admin->id)
        ->and($deleted->meta)->toMatchArray(['identifier' => 'WEB', 'name' => 'Website'])
        ->and(Event::query()->where('project_id', $web->id)->count())->toBeGreaterThan(1);
});

it('purges the files of the project, also unowned uploads', function () {
    [$web, $admin] = projectToDelete();
    $other = CreateProject::run(actor($admin), ['name' => 'Andere', 'identifier' => 'APP']);
    $item = WorkItem::factory()->for($web)->create();
    $comment = Comment::factory()->create(['work_item_id' => $item->id, 'author_id' => $admin->id]);
    $stored = fn (string $name) => Attachment::factory()->stored('Inhalt', 'text/plain', $name)->state(['uploaded_by' => $admin->id]);
    $gone = [
        $stored('bild.png')->forItem($item)->create(),
        $stored('angebot.txt')->forItem($item, 'file')->create(),
        $stored('skizze.png')->create(['project_id' => $web->id, 'attachable_type' => $comment->getMorphClass(), 'attachable_id' => $comment->id]),
        $stored('entwurf.png')->create(['project_id' => $web->id]),
    ];
    $kept = $stored('andere.png')->create(['project_id' => $other->id]);
    $path = fn (Attachment $attachment) => (string) $attachment->getFirstMedia('file')?->getPathRelativeToRoot();
    $paths = array_map($path, $gone);

    $this->actingAs($admin)->deleteJson('/api/v1/projects/WEB')->assertStatus(202);

    expect(array_map(fn (string $file) => Storage::disk('local')->exists($file), $paths))->toBe([false, false, false, false])
        ->and(Attachment::query()->sole()->id)->toBe($kept->id)
        ->and(Media::query()->sole()->model_id)->toBe($kept->id)
        ->and(Storage::disk('local')->exists($path($kept)))->toBeTrue()
        ->and(Comment::query()->count())->toBe(0);
});

it('removes the items of the project with their values, labels, relations to other projects and subscriptions, and keeps the events', function () {
    [$web, $admin] = projectToDelete();
    $other = CreateProject::run(actor($admin), ['name' => 'Andere', 'identifier' => 'APP']);
    $bug = WorkItemType::query()->where('name', 'Bug')->firstOrFail();
    $label = Label::factory()->create();
    $create = fn (Project $project, string $title) => CreateWorkItem::run(actor($admin), [
        'project_id' => $project->id, 'type_id' => $bug->id, 'title' => $title, 'label_ids' => [$label->id], 'values' => ['effort' => 2],
    ]);
    $epic = WorkItem::factory()->for($web)->epic()->create();
    $child = WorkItem::factory()->childOf($epic)->create();
    $item = $create($web, 'Geht mit');
    $kept = $create($other, 'Bleibt');
    $outward = WorkItemRelation::factory()->create(['source_id' => $item->id, 'target_id' => $kept->id]);
    $inward = WorkItemRelation::factory()->blocks()->create(['source_id' => $kept->id, 'target_id' => $child->id]);
    $events = Event::query()->where('project_id', $web->id)->count();

    $this->actingAs($admin)->deleteJson('/api/v1/projects/WEB')->assertStatus(202);

    $ids = [$epic->id, $child->id, $item->id];
    expect(WorkItem::query()->whereKey($ids)->count())->toBe(0)
        ->and(WorkItemValue::query()->whereIn('work_item_id', $ids)->count())->toBe(0)
        ->and(DB::table('work_item_labels')->whereIn('work_item_id', $ids)->count())->toBe(0)
        ->and(WorkItemSubscriber::query()->whereIn('work_item_id', $ids)->count())->toBe(0)
        ->and(WorkItemRelation::query()->whereKey([$outward->id, $inward->id])->count())->toBe(0)
        // the other project keeps its item as it was, without an event for the relations that went (A26)
        ->and(WorkItem::query()->find($kept->id)?->title)->toBe('Bleibt')
        ->and(WorkItemValue::query()->where('work_item_id', $kept->id)->count())->toBe(1)
        ->and(DB::table('work_item_labels')->where('work_item_id', $kept->id)->count())->toBe(1)
        ->and(eventsOf(EventType::WorkItemRelationRemoved))->toHaveCount(0)
        ->and(eventsOf(EventType::WorkItemCreated, $item))->toHaveCount(1)
        ->and(Event::query()->where('project_id', $web->id)->count())->toBe($events + 1);
});

it('lets only admins of the project delete it', function () {
    Queue::fake();
    [$web, , $member] = projectToDelete();

    $this->actingAs($member)->deleteJson('/api/v1/projects/WEB')
        ->assertForbidden()->assertJsonPath('detail', __('problem.detail.project_delete_admins'));

    expect($web->fresh()?->deleting_at)->toBeNull();
    Queue::assertNotPushed(PurgeProject::class);
});

it('answers a second deletion with 404', function () {
    Queue::fake();
    [, $admin] = projectToDelete();

    $this->actingAs($admin)->deleteJson('/api/v1/projects/WEB')->assertStatus(202);
    $this->deleteJson('/api/v1/projects/WEB')->assertNotFound();

    Queue::assertPushed(PurgeProject::class, 1);
});

it('records a deletion only once, also when a second one comes with the project read before', function () {
    Queue::fake();
    [$web, $admin] = projectToDelete();
    // read before the first deletion, as by a request that runs at the same time
    $stale = Project::query()->findOrFail($web->id);

    DeleteProject::run(actor($admin), $web);

    expect(fn () => DeleteProject::run(actor($admin), $stale))->toThrow(fn (Problem $problem) => expect($problem->status)->toBe(404))
        ->and(Event::query()->where('type', EventType::ProjectDeleted)->count())->toBe(1);
    Queue::assertPushed(PurgeProject::class, 1);
});

it('answers 404 for a project purged after it was read, with no event and no job', function () {
    Queue::fake();
    [$web, $admin] = projectToDelete();
    $stale = Project::query()->findOrFail($web->id);
    // the rights were read before the purge, as by a request that runs at the same time
    expect(Visibility::projectIds($admin)->all())->toContain($web->id);
    DB::table('projects')->where('id', $web->id)->delete();

    // ModelNotFoundException: the API answers it with 404
    expect(fn () => DeleteProject::run(actor($admin), $stale))->toThrow(ModelNotFoundException::class)
        ->and(Event::query()->where('type', EventType::ProjectDeleted)->count())->toBe(0);
    Queue::assertNotPushed(PurgeProject::class);
});

it('leaves nothing to do for a job whose project is gone already', function () {
    [$web, $admin] = projectToDelete();
    $job = new PurgeProject($web->id, $admin->id);
    $web->update(['deleting_at' => now()]);

    $job->handle();
    $job->handle();

    expect(Project::query()->find($web->id))->toBeNull();
});

it('purges only a project that is being deleted', function () {
    [$web] = projectToDelete();

    expect(fn () => PurgeProjectAction::run(actor(User::defaultBot()), $web))->toThrow(LogicException::class, 'not being deleted')
        ->and($web->fresh())->not->toBeNull();
});

it('purges a project whose pages form a chain of 20, with their item references', function () {
    [$web, $admin] = projectToDelete();
    $other = Page::factory()->create();
    // deeper than the 15 levels InnoDB cascades; the purge loosens the tree itself before the project goes (K1, T2-M1)
    $page = Page::factory()->create(['project_id' => $web->id]);
    $picture = Attachment::factory()->forPage($page)->stored('Inhalt', 'image/png', 'bild.png')->create(['uploaded_by' => $admin->id]);
    $file = (string) $picture->getFirstMedia('file')?->getPathRelativeToRoot();
    foreach (range(1, 19) as $level) {
        $page = Page::factory()->childOf($page)->create();
        PageVersion::factory()->create(['page_id' => $page->id]);
    }
    // rows of the pages of WEB and of its items go with them, the row of the other page to an item elsewhere stays (A456)
    $item = WorkItem::factory()->for($web)->create();
    $elsewhere = WorkItem::factory()->for(Project::query()->findOrFail($other->project_id))->create();
    foreach ([[$page, $elsewhere], [$other, $item], [$other, $elsewhere]] as [$named, $by]) {
        DB::table('page_item_references')->insert(['id' => strtolower((string) Str::ulid()), 'page_id' => $named->id, 'work_item_id' => $by->id]);
    }
    $web->update(['deleting_at' => now()]);

    PurgeProjectAction::run(actor(User::defaultBot()), $web);

    expect(Project::query()->find($web->id))->toBeNull()
        ->and(Page::query()->pluck('id')->all())->toBe([$other->id])
        ->and(DB::table('page_item_references')->get(['page_id', 'work_item_id'])->map(fn (object $row) => [$row->page_id, $row->work_item_id])->all())
        ->toBe([[$other->id, $elsewhere->id]])
        ->and(PageVersion::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($file))->toBeFalse();
});

it('purges a project with templates, runs, automations and items made from them', function () {
    [$web, $admin] = projectToDelete();
    $other = Template::factory()->create();
    // one cascade crosses itself: project → items → `set null` on the runs, project → templates → runs → `set null` on
    // the items (K14)
    $template = Template::factory()->create(['project_id' => $web->id, 'created_by' => $admin->id]);
    $item = WorkItem::factory()->create(['project_id' => $web->id, 'template_id' => $template->id]);
    TemplateRun::factory()->create(['template_id' => $template->id, 'work_item_id' => $item->id, 'scheduled_for' => '2026-11-02 08:00:00']);
    TemplateRun::factory()->failed('Typ ist archiviert.')->create(['template_id' => $template->id]);
    $picture = Attachment::factory()->stored('Inhalt', 'image/png', 'bild.png')->create([
        'project_id' => $web->id, 'attachable_type' => $template->getMorphClass(), 'attachable_id' => $template->id, 'uploaded_by' => $admin->id,
    ]);
    $file = (string) $picture->getFirstMedia('file')?->getPathRelativeToRoot();
    automation(AutomationKey::AutoArchive);
    $web->update(['deleting_at' => now()]);

    PurgeProjectAction::run(actor(User::defaultBot()), $web);

    expect(Project::query()->find($web->id))->toBeNull()
        ->and(Template::query()->pluck('id')->all())->toBe([$other->id])
        ->and(TemplateRun::query()->count())->toBe(0)
        // the automations hold for the organisation (WEBU-73): they stay
        ->and(Automation::query()->count())->toBe(1)
        ->and(WorkItem::query()->where('project_id', $web->id)->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists($file))->toBeFalse();
});
