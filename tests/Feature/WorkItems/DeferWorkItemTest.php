<?php

use App\Access\ProjectRole;
use App\Actions\Automations\RunDailyAutomations;
use App\Actions\Notifications\EndDeferrals;
use App\Actions\Notifications\NotifyRecipients;
use App\Actions\Notifications\SaveNotificationPreferences;
use App\Actions\Notifications\SendDueReminders;
use App\Actions\WorkItems\ArchiveWorkItem;
use App\Actions\WorkItems\CountWorkItems;
use App\Actions\WorkItems\GroupWorkItems;
use App\Actions\WorkItems\ListWorkItems;
use App\Actions\WorkItems\QueryWorkItems;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\Automations\AutomationKey;
use App\Domain\Notifications\NotificationKind;
use App\Events\EventType;
use App\Jobs\SendDueRemindersJob;
use App\Jobs\SendNotificationMailJob;
use App\Models\Comment;
use App\Models\Notification;
use App\Models\NotificationMail;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use App\Models\View;
use App\Models\WorkItem;
use App\Support\Actor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * Deferring an item until a day (WEBU-141): it keeps its state, is out of the lists that hide deferred items until that
 * day (by the calendar of the organisation), and on that day at 08:00 in the zone of its recipient the hourly run ends
 * the deferral and tells the assignee (else whoever made it) once. Closing and archiving end it without a word. The
 * organisation is in Berlin; it is Tuesday 2026-11-03, 11:00 there.
 */

beforeEach(function () {
    Organization::current()->update(['timezone' => 'Europe/Berlin', 'locale' => 'de']);
    $this->travelTo(CarbonImmutable::parse('2026-11-03 10:00', 'UTC'));
});

/** WEB (public) with Tom as lead and admin, Mara as member, Vera as viewer, and Nina (New York) as member. */
$world = function (): array {
    $tom = User::factory()->create(['name' => 'Tom']);
    $web = Project::factory()->identifier('WEB')->public()->member($tom, ProjectRole::Admin)->create(['lead_id' => $tom->id]);
    $mara = memberOf($web, ProjectRole::Member, ['name' => 'Mara']);
    $vera = memberOf($web, ProjectRole::Viewer, ['name' => 'Vera']);
    $nina = memberOf($web, ProjectRole::Member, ['name' => 'Nina', 'timezone' => 'America/New_York']);

    return compact('tom', 'web', 'mara', 'vera', 'nina');
};

/** Runs the hourly job's end of deferrals for the hour it is now. */
$end = fn (): int => EndDeferrals::run(Actor::system(User::defaultBot(), 'deferrals'), now()->utc()->startOfHour()->toImmutable());

/** The keys of the items of a page. */
$keys = fn ($result): array => collect($result->page->items())->map(fn (WorkItem $item) => $item->key)->all();

it('defers an item until a day after today, changes the day and lifts it, each one change of the item', function () use ($world) {
    withoutReferenceLinks(); // no text here, but the events of the item are counted
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create();

    $this->actingAs($w['mara'])->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-01'])
        ->assertOk()->assertJsonPath('data.deferred_until', '2026-12-01')->assertJsonPath('data.state_id', $item->state_id);
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2027-04-01'])->assertOk()->assertJsonPath('data.deferred_until', '2027-04-01');
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => null])->assertOk()->assertJsonPath('data.deferred_until', null);

    expect(eventsOf(EventType::WorkItemUpdated, $item)->map(fn ($event) => $event->changes)->all())->toBe([
        ['deferred_until' => ['old' => null, 'new' => '2026-12-01']],
        ['deferred_until' => ['old' => '2026-12-01', 'new' => '2027-04-01']],
        ['deferred_until' => ['old' => '2027-04-01', 'new' => null]],
    ])->and($this->getJson("/api/v1/work-items/{$item->key}/history")->assertOk()->json('data.0.changes'))
        ->toBe(['deferred_until' => ['old' => null, 'new' => '2026-12-01']]);
});

it('refuses today, a day before it and no day, but keeps a day the item already has', function () use ($world) {
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create();
    $late = WorkItem::factory()->for($w['web'])->create(['deferred_until' => '2026-11-02']);
    $this->actingAs($w['mara']);

    foreach (['2026-11-03', '2026-10-01'] as $day) {
        $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => $day])
            ->assertUnprocessable()->assertJsonPath('errors', ['deferred_until' => [__('field.deferred_until.past')]]);
    }
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => 'nächsten Monat'])
        ->assertUnprocessable()->assertJsonPath('errors', ['deferred_until' => [__('field.date.invalid')]]);
    // the day of an item whose run has not come yet is no new pick: another change of the item goes through
    $this->patchJson("/api/v1/work-items/{$late->key}", ['title' => 'Neu', 'deferred_until' => '2026-11-02'])->assertOk();

    expect($item->fresh()->deferred_until)->toBeNull();
});

it('lets only who may change the item defer it', function () use ($world) {
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create();

    $this->actingAs($w['vera'])->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-01'])->assertForbidden();

    expect($item->fresh()->deferred_until)->toBeNull();
});

it('defers with a reason as a comment in the same change, or not at all when the comment fails (WEBU-153)', function () use ($world) {
    withoutReferenceLinks(); // no references here, but the events of the item are counted
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create();
    $this->actingAs($w['mara']);

    // a comment the rules refuse: nothing changes, the error stands at the comment
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-01', 'comment_json' => 'Budget'])
        ->assertUnprocessable()->assertJsonPath('errors', ['comment_json' => [__('field.rich_text.invalid')]]);
    // a comment that fails while it is written takes the deferral back with it
    Event::listen('eloquent.creating: '.Comment::class, fn () => throw new RuntimeException('comments down'));
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-01', 'comment' => 'Budget'])->assertServerError();
    expect($item->fresh()->deferred_until)->toBeNull()->and(Comment::query()->count())->toBe(0)->and(eventsOf(EventType::WorkItemUpdated, $item))->toHaveCount(0);
    Event::forget('eloquent.creating: '.Comment::class);

    // an empty comment is none
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-01', 'comment' => '  '])->assertOk();
    $this->patchJson("/api/v1/work-items/{$item->key}", ['deferred_until' => '2026-12-02', 'comment' => 'Kunde hat erst im Dezember **Budget**'])
        ->assertOk()->assertJsonPath('data.deferred_until', '2026-12-02');

    $comment = Comment::query()->sole();
    expect($comment->author_id)->toBe($w['mara']->id)->and($comment->body_text)->toBe('Kunde hat erst im Dezember Budget')
        ->and(eventsOf(EventType::CommentCreated, $item)->sole()->meta['comment_id'])->toBe($comment->id)
        ->and($this->getJson("/api/v1/work-items/{$item->key}/comments")->assertOk()->json('data.0.body'))->toBe('Kunde hat erst im Dezember **Budget**');
});

it('keeps a deferred item out of the lists that hide them until its day, and counts it nowhere there', function () use ($world, $keys) {
    $w = $world();
    $open = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id]);
    $later = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    // its day is today: back, even before the run has ended it
    $today = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-03']);
    $mara = actor($w['mara']);
    $hidden = View::factory()->create(['display' => ['group_by' => 'none', 'sort' => ['field' => 'rank', 'direction' => 'asc'], 'fields' => [], 'show_sub_items' => true]]);
    $shown = View::factory()->create(['display' => ['group_by' => 'none', 'sort' => ['field' => 'rank', 'direction' => 'asc'], 'fields' => [], 'show_sub_items' => true, 'show_deferred' => true]]);
    $all = [$open->key, $later->key, $today->key];
    $back = [$open->key, $today->key];

    expect($keys(QueryWorkItems::run($mara, ['show_deferred' => false])))->toBe($back)
        ->and(QueryWorkItems::run($mara, ['show_deferred' => false])->total)->toBe(2)
        ->and($keys(QueryWorkItems::run($mara, ['show_deferred' => true])))->toBe($all)
        // a list without a view shows them, one with a view as the view says, the request over the view
        ->and($keys(QueryWorkItems::run($mara, [])))->toBe($all)
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $hidden->id])))->toBe($back)
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $shown->id])))->toBe($all)
        ->and($keys(QueryWorkItems::run($mara, ['view_id' => $hidden->id, 'show_deferred' => true])))->toBe($all)
        ->and($keys(ListWorkItems::run($mara, [])))->toBe($all)
        ->and($keys(ListWorkItems::run($mara, ['view' => $hidden->id])))->toBe($back)
        ->and($keys(ListWorkItems::run($mara, ['view' => $shown->id])))->toBe($all);

    $groups = GroupWorkItems::run($mara, ['group_by' => 'assignee', 'show_deferred' => false]);
    expect($groups->total)->toBe(2)
        ->and(collect($groups->groups)->map(fn ($group) => [$group->key, $group->count])->all())->toBe([[$w['mara']->id, 2], ['none', 0]])
        ->and(GroupWorkItems::run($mara, ['group_by' => 'assignee', 'show_deferred' => true])->total)->toBe(3)
        // what the list says it hides: the deferred items past today, found by the filter
        ->and(CountWorkItems::run($mara, ['filters' => [
            'hidden' => ['version' => 1, 'conditions' => [['field' => 'deferred_until', 'op' => 'after', 'value' => 'today']]],
            'deferred' => ['version' => 1, 'conditions' => [['field' => 'deferred_until', 'op' => 'is_not_empty']]],
        ]]))->toBe(['hidden' => 1, 'deferred' => 2]);

    // the next day in Berlin, 00:30: back by its day alone
    $this->travelTo(CarbonImmutable::parse('2026-11-03 23:30', 'UTC'));
    expect($keys(QueryWorkItems::run($mara, ['show_deferred' => false])))->toBe($all);
});

it('ends a deferral when the item closes or is archived, without a notice, and keeps it on other moves', function () use ($world, $end) {
    $w = $world();
    $tom = actor($w['tom']);
    $item = WorkItem::factory()->for($w['web'])->inState('Backlog')->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-12-01']);
    $state = fn (string $name): string => (string) $w['web']->workflow()->firstOrFail()->states()->where('name', $name)->value('id');

    TransitionWorkItem::run($tom, $item, ['to_state_id' => $state('In Progress')]);
    expect($item->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-12-01');

    TransitionWorkItem::run($tom, $item->fresh(), ['to_state_id' => $state('Done')]);
    expect($item->fresh()->deferred_until)->toBeNull()
        ->and(eventsOf(EventType::WorkItemStateChanged, $item)->last()->changes['deferred_until'])->toBe(['old' => '2026-12-01', 'new' => null]);

    $closed = WorkItem::factory()->for($w['web'])->closed()->create(['deferred_until' => '2026-12-01']);
    $done = WorkItem::factory()->for($w['web'])->closed()->create();
    ArchiveWorkItem::run($tom, $closed);
    ArchiveWorkItem::run($tom, $done);

    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'UTC'));
    expect($closed->fresh()->deferred_until)->toBeNull()
        ->and(eventsOf(EventType::WorkItemArchived, $closed)->sole()->changes)->toHaveKey('deferred_until', ['old' => '2026-12-01', 'new' => null])
        ->and(eventsOf(EventType::WorkItemArchived, $done)->sole()->changes)->not->toHaveKey('deferred_until')
        ->and($end())->toBe(0)
        ->and(Notification::query()->where('kind', NotificationKind::DeferralEnded)->count())->toBe(0);
});

it('tells the assignee once, from 08:00 of the day in their zone, and ends the deferral as a change of the default bot', function () use ($world, $end) {
    withoutReferenceLinks(); // the events of the item are counted
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'created_by' => $w['tom']->id, 'deferred_until' => '2026-11-05']);
    $nina = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['nina']->id, 'deferred_until' => '2026-11-05']);

    // 07:59 in Berlin
    $this->travelTo(CarbonImmutable::parse('2026-11-05 06:59', 'UTC'));
    expect($end())->toBe(0);

    $this->travelTo(CarbonImmutable::parse('2026-11-05 07:00', 'UTC'));
    expect($end())->toBe(1)->and($end())->toBe(0);

    $notice = Notification::query()->where('kind', NotificationKind::DeferralEnded)->sole();
    $event = eventsOf(EventType::WorkItemUpdated, $item)->sole();
    expect([$notice->user_id, $notice->work_item_id, $notice->project_id, $notice->data, $notice->inbox, $notice->dedupe_key, $notice->mail_id])
        ->toBe([$w['mara']->id, $item->id, $w['web']->id, ['deferred_until' => '2026-11-05'], true, "deferral:{$item->id}:2026-11-05", null])
        ->and($item->fresh()->deferred_until)->toBeNull()
        ->and($item->fresh()->updated_at->equalTo(now()))->toBeTrue()
        ->and($event->changes)->toBe(['deferred_until' => ['old' => '2026-11-05', 'new' => null]])
        ->and([$event->actor_id, $event->meta['reason']])->toBe([User::defaultBot()->id, 'deferral_ended'])
        // 02:00 in New York: Nina's day has not come to its morning
        ->and($nina->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-11-05')
        // the lead watches the item, but the end is no change anyone hears of
        ->and(NotifyRecipients::run(Actor::system(User::defaultBot(), 'notifications'), $event))->toBe(0);

    // 08:00 in New York
    $this->travelTo(CarbonImmutable::parse('2026-11-05 13:00', 'UTC'));
    expect($end())->toBe(1)
        ->and(Notification::query()->where('kind', NotificationKind::DeferralEnded)->where('user_id', $w['nina']->id)->sole()->work_item_id)->toBe($nina->id);
});

it('makes up for a morning the server missed, and does nothing for an hour more than a day ago', function () use ($world, $end) {
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-05']);

    $this->travelTo(CarbonImmutable::parse('2026-11-06 14:00', 'UTC'));
    expect(EndDeferrals::run(Actor::system(User::defaultBot(), 'deferrals'), CarbonImmutable::parse('2026-11-05 07:00', 'UTC')))->toBe(0)
        ->and($end())->toBe(1)
        ->and($item->fresh()->deferred_until)->toBeNull()
        ->and(Notification::query()->where('user_id', $w['mara']->id)->sole()->dedupe_key)->toBe("deferral:{$item->id}:2026-11-05");
});

it('tells whoever made the item when nobody or a bot is assigned, and nobody when no person is left', function () use ($world, $end) {
    $w = $world();
    $bot = User::factory()->bot()->create();
    $unassigned = WorkItem::factory()->for($w['web'])->create(['created_by' => $w['tom']->id, 'deferred_until' => '2026-11-04']);
    $botted = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $bot->id, 'created_by' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    $gone = User::factory()->create(['disabled_at' => now()]);
    $orphan = WorkItem::factory()->for($w['web'])->create(['created_by' => $gone->id, 'deferred_until' => '2026-11-04']);

    $this->travelTo(CarbonImmutable::parse('2026-11-04 07:00', 'UTC'));
    expect($end())->toBe(3)
        ->and(Notification::query()->where('kind', NotificationKind::DeferralEnded)->orderBy('user_id')->pluck('work_item_id', 'user_id')->all())
        ->toEqual([$w['tom']->id => $unassigned->id, $w['mara']->id => $botted->id])
        ->and($orphan->fresh()->deferred_until)->toBeNull();
});

it('tells nobody who switched the notice off, no longer sees the project or whose project is archived, and mails with the reminders of the day', function () use ($world, $end) {
    config(['mail.default' => 'smtp']);
    Mail::fake();
    Queue::fake([SendNotificationMailJob::class]);
    $w = $world();
    SaveNotificationPreferences::run(actor($w['mara']), ['preferences' => [['event' => 'deferral_ended', 'channel' => 'inbox', 'enabled' => false]]]);
    SaveNotificationPreferences::run(actor($w['tom']), ['preferences' => [['event' => 'deferral_ended', 'channel' => 'mail', 'enabled' => true]]]);
    $off = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    $mailed = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['tom']->id, 'deferred_until' => '2026-11-04']);
    $stranger = User::factory()->create();
    $ops = Project::factory()->identifier('OPS')->private()->create();
    $unseen = WorkItem::factory()->for($ops)->create(['assignee_id' => $stranger->id, 'deferred_until' => '2026-11-04']);
    $shelved = Project::factory()->identifier('OLD')->public()->member($w['nina'], ProjectRole::Member)->create(['archived_at' => now()]);
    $archived = WorkItem::factory()->for($shelved)->create(['assignee_id' => $w['nina']->id, 'deferred_until' => '2026-11-04']);

    $this->travelTo(CarbonImmutable::parse('2026-11-04 13:00', 'UTC'));
    expect($end())->toBe(4);

    $notice = Notification::query()->where('kind', NotificationKind::DeferralEnded)->sole();
    expect([$notice->user_id, $notice->work_item_id, $notice->inbox])->toBe([$w['tom']->id, $mailed->id, true])
        ->and(NotificationMail::query()->findOrFail($notice->mail_id)->scope)->toBe('due:2026-11-04')
        ->and(collect([$off, $unseen, $archived])->map(fn (WorkItem $item) => $item->fresh()->deferred_until)->filter()->all())->toBe([]);
});

it('leaves an item alone whose deferral changed meanwhile or whose project is being deleted, and goes on after one that fails', function () use ($world, $end) {
    Exceptions::fake();
    $w = $world();
    $moved = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    $doomed = Project::factory()->identifier('DEL')->public()->create(['deleting_at' => now()]);
    $deleting = WorkItem::factory()->for($doomed)->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    $failing = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);
    $fine = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'deferred_until' => '2026-11-04']);

    // someone defers it anew after the run read it and before it locks it
    WorkItem::retrieved(function (WorkItem $item) use ($moved) {
        if ($item->id === $moved->id && $item->deferred_until?->format('Y-m-d') === '2026-11-04') {
            DB::table('work_items')->where('id', $moved->id)->update(['deferred_until' => '2026-12-24']);
        }
    });
    WorkItem::saving(fn (WorkItem $item) => $item->id === $failing->id ? throw new RuntimeException('Platte voll') : null);

    $this->travelTo(CarbonImmutable::parse('2026-11-04 07:00', 'UTC'));
    expect($end())->toBe(1)
        ->and($fine->fresh()->deferred_until)->toBeNull()
        ->and($moved->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-12-24')
        ->and($deleting->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-11-04')
        ->and($failing->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-11-04');
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Platte voll');
});

it('is ended by the hourly job before the reminders, which leave a deferred item alone', function () use ($world) {
    $w = $world();
    $deferred = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'due_date' => '2026-11-03', 'deferred_until' => '2026-11-10']);
    $back = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id, 'due_date' => '2026-11-03', 'deferred_until' => '2026-11-04']);

    $this->travelTo(CarbonImmutable::parse('2026-11-04 07:00', 'UTC'));
    expect(SendDueReminders::run(Actor::system(User::defaultBot(), 'due_reminders'), now()->utc()->startOfHour()->toImmutable()))->toBe(0);

    (new SendDueRemindersJob(now()->utc()->startOfHour()->toImmutable()))->handle();

    expect(Notification::query()->where('user_id', $w['mara']->id)->orderBy('kind')->get()->map(fn ($n) => [$n->kind->value, $n->work_item_id])->all())
        ->toEqualCanonicalizing([['deferral_ended', $back->id], ['due', $back->id]])
        ->and($deferred->fresh()->deferred_until?->format('Y-m-d'))->toBe('2026-11-10');
});

it('closes no deferred item by Auto-Close, and counts the end of the deferral as activity', function () use ($end) {
    automation(AutomationKey::AutoClose, true);
    $project = Project::factory()->create();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 02:00', 'UTC'));
    $item = WorkItem::factory()->for($project)->inState('Backlog')
        ->create(['created_at' => now()->subDays(200), 'updated_at' => now()->subDays(100), 'deferred_until' => '2026-11-11']);
    $night = fn (string $at): array => RunDailyAutomations::run(Actor::system(User::defaultBot(), 'daily_automations'), CarbonImmutable::parse($at, 'UTC'));

    expect($night('2026-11-10 02:00'))->toMatchArray(['closed' => 0]);

    $this->travelTo(CarbonImmutable::parse('2026-11-11 07:00', 'UTC'));
    expect($end())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-11-12 02:00', 'UTC'));
    expect($night('2026-11-12 02:00'))->toMatchArray(['closed' => 0])
        ->and($item->fresh()->closed_at)->toBeNull();
});

it('hears of no deferral as a change of the item', function () use ($world) {
    withoutReferenceLinks(); // the notifications of the change are counted
    $w = $world();
    $item = WorkItem::factory()->for($w['web'])->create(['assignee_id' => $w['mara']->id]);

    UpdateWorkItem::run(actor($w['mara']), $item, ['deferred_until' => '2026-12-01']);

    expect(NotifyRecipients::run(Actor::system(User::defaultBot(), 'notifications'), eventsOf(EventType::WorkItemUpdated, $item)->sole()))->toBe(0);
});
