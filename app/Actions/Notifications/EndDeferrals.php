<?php

namespace App\Actions\Notifications;

use App\Access\Visibility;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\Notifications\Channel;
use App\Domain\Notifications\NotificationKind;
use App\Domain\Notifications\Preferences;
use App\Domain\Notifications\Reminders;
use App\Exceptions\Problem;
use App\Live\NotificationsChanged;
use App\Models\Notification;
use App\Models\NotificationPreference;
use App\Models\Organization;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ItemLock;
use App\Support\MailSetup;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

/**
 * Ends the deferrals whose day came (WEBU-141), run every hour by SendDueRemindersJob for the hour it was planned in.
 * The day counts in the zone of the recipient: the assignee when it is an active person, else whoever made the item
 * when they are one, else nobody (the zone of the organization). From 08:00 of that day on (Reminders::deferralOver),
 * so a run after the server was off makes up for it. Each item in a transaction of its own, locked and read again: the
 * deferral is cleared through UpdateWorkItem::apply (one `work_item.updated` with reason `deferral_ended`, a new
 * `updated_at`: activity for auto-close), and the recipient gets one notification `deferral_ended` (`dedupe_key`
 * `deferral:<item>:<day>`, `data` `{deferred_until}`) as their preferences say, while they still see the project; a
 * mail joins the reminders of their day (`due:<day>`). Because the field is empty after the commit, no later run tells
 * anyone again. An item that fails is reported and leaves the others alone; the run never throws.
 */
final class EndDeferrals
{
    use AsAction;

    public const REASON = 'deferral_ended';

    /** Items per read. */
    private const BLOCK = 200;

    /**
     * @return int how many deferrals it ended
     */
    public function handle(Actor $actor, CarbonImmutable $hourUtc): int
    {
        $hour = $hourUtc->utc()->startOfHour();
        // a job back from failed_jobs after a day would end deferrals by an hour long gone
        if ($hour->lessThan(now()->subDay())) {
            return 0;
        }
        $organization = Organization::current()->timezone;
        $ended = 0;

        // no zone is more than a day ahead of UTC: a later day cannot have come anywhere
        WorkItem::query()->whereNotNull('deferred_until')->where('deferred_until', '<=', $hour->addDay()->format('Y-m-d'))
            ->with(['assignee', 'creator'])
            ->chunkById(self::BLOCK, function (Collection $items) use ($actor, $hour, $organization, &$ended): void {
                foreach ($items as $item) {
                    /** @var WorkItem $item */
                    $day = (string) $item->deferred_until?->format('Y-m-d');
                    $recipient = self::recipient($item);
                    if (! Reminders::deferralOver($day, $hour->toDateTimeImmutable(), new DateTimeZone($recipient->timezone ?? $organization))) {
                        continue;
                    }
                    try {
                        $ended += self::end($actor, $item, $day, $recipient, $hour) ? 1 : 0;
                    } catch (Throwable $failure) {
                        report($failure);
                    }
                }
            }, 'work_items.id', 'id');

        return $ended;
    }

    /** Who hears of the end: the assignee when an active person, else the maker of the item when one, else nobody. */
    private static function recipient(WorkItem $item): ?User
    {
        foreach ([$item->assignee, $item->creator] as $account) {
            if ($account instanceof User && $account->isPerson() && $account->disabled_at === null) {
                return $account;
            }
        }

        return null;
    }

    /** Ends the deferral of the item until `$day`, unless it changed meanwhile; whether it did. */
    private static function end(Actor $actor, WorkItem $item, string $day, ?User $recipient, CarbonImmutable $hour): bool
    {
        return DB::transaction(function () use ($actor, $item, $day, $recipient, $hour): bool {
            try {
                $locked = ItemLock::take($item);
            } catch (Problem $gone) {
                // the item or its project went meanwhile
                return $gone->status === 404 ? false : throw $gone;
            }
            if ($locked->deferred_until?->format('Y-m-d') !== $day) {
                return false;
            }

            UpdateWorkItem::apply($actor, $locked, ['deferred_until' => null], self::REASON);
            if ($recipient !== null && $locked->project->archived_at === null && Visibility::roleIn($recipient, $locked->project) !== null) {
                self::notify($recipient, $locked, $day, Reminders::localDay($hour->toDateTimeImmutable(), new DateTimeZone($recipient->effectiveTimezone())));
            }

            return true;
        }, 3);
    }

    /** The notification of the end, as the preferences of the person say; mail counts as off without a mail server. */
    private static function notify(User $person, WorkItem $item, string $day, string $today): void
    {
        $stored = NotificationPreference::storedFor([$person->id])[$person->id] ?? [];
        $inbox = Preferences::enabled(NotificationKind::DeferralEnded, Channel::Inbox, $stored);
        $mail = MailSetup::configured() && Preferences::enabled(NotificationKind::DeferralEnded, Channel::Mail, $stored);
        if (! $inbox && ! $mail) {
            return;
        }

        Notification::query()->insertOrIgnore([
            'id' => (new Notification)->newUniqueId(),
            'user_id' => $person->id,
            'kind' => NotificationKind::DeferralEnded->value,
            'event_id' => null,
            'project_id' => $item->project_id,
            'work_item_id' => $item->id,
            'actor_id' => null,
            'data' => json_encode(['deferred_until' => $day], JSON_THROW_ON_ERROR),
            'inbox' => $inbox,
            'dedupe_key' => "deferral:{$item->id}:{$day}",
            'mail_id' => $mail ? NotifyRecipients::collect([$person->id], "due:{$today}")[$person->id] : null,
            'created_at' => now()->format('Y-m-d H:i:s.u'),
            'updated_at' => now()->format('Y-m-d H:i:s.u'),
        ]);
        if ($inbox) {
            NotificationsChanged::dispatchFor([$person->id], null);
        }
    }
}
