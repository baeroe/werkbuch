<?php

namespace App\Actions\Notifications;

use App\Access\OrgRole;
use App\Access\Visibility;
use App\Domain\Notifications\Channel;
use App\Domain\Notifications\NotificationKind;
use App\Domain\Notifications\Preferences;
use App\Domain\Notifications\Recipients;
use App\Enums\AccountType;
use App\Events\EventType;
use App\Jobs\SendNotificationMailJob;
use App\Live\NotificationsChanged;
use App\Models\Event;
use App\Models\Notification;
use App\Models\NotificationMail;
use App\Models\NotificationPreference;
use App\Models\Project;
use App\Models\User;
use App\Support\Actor;
use App\Support\MailSetup;
use App\Support\NotificationFacts;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Turns an event of the outbox into notifications (spec 4.14, phase plan 8 "Empfängerregel"): Recipients decides who
 * hears of it as what; of them only active people who still see the project count (Visibility, read afresh). Each gets
 * at most one row, of the first of their kinds that has a channel on (A267): `inbox` says whether the inbox shows it,
 * a row with only mail on stays out of the inbox (A271). Mail counts as off while no mail server is set (K9, A274). The
 * row is unique per person and event (`dedupe_key` `event:<id>`): an event that arrives twice writes once, besides the
 * claim of the outbox. A row with mail on joins the open mail collection of its person and item (phase plan 8 "Mail",
 * A273; of its template for a failed run, A348), which the first one opens; SendNotificationMail sends it once it is due. Runs in the claim transaction of
 * NotificationConsumer; work of a job without an event of its own, like PurgeProject. After the commit, every person
 * with a new row in the inbox hears `notifications.changed` on their live channel (NotificationsChanged). Every statement
 * takes at most BLOCK rows or IDs: an event with thousands of watchers stays below the 65 535 placeholders MariaDB takes
 * in one statement, with a fixed number of queries per block.
 */
final class NotifyRecipients
{
    use AsAction;

    /**
     * Rows or IDs per statement, here and in SendDueReminders: a notification binds 13 values, a mail collection 9, so
     * 1 000 rows stay far below the 65 535 placeholders MariaDB takes in one statement.
     */
    public const BLOCK = 1000;

    /**
     * @return int how many notifications it wrote
     */
    public function handle(Actor $actor, Event $event): int
    {
        $facts = NotificationFacts::of($event);
        $recipients = $facts === null ? [] : Recipients::of($facts);
        if ($facts === null || $recipients === []) {
            return 0;
        }

        $people = $this->reachable($facts->projectId, array_map(fn ($recipient) => $recipient->userId, $recipients));
        $stored = NotificationPreference::storedFor(array_values($people->keys()->all()));
        $described = null;
        $created = $event->occurred_at->format('Y-m-d H:i:s.u');
        $now = now()->format('Y-m-d H:i:s.u');

        $rows = $mailing = [];
        foreach ($recipients as $recipient) {
            if (! $people->has($recipient->userId)) {
                continue;
            }
            $theirs = $stored[$recipient->userId] ?? [];

            foreach ($recipient->kinds as $kind) {
                [$inbox, $mail] = self::channels($kind, $theirs);
                if (! $inbox && ! $mail) {
                    continue;
                }

                $inDescription = false;
                if ($kind === NotificationKind::Mentioned && ! str_starts_with($facts->type, 'comment.')) {
                    $described ??= NotificationFacts::describedIn((string) $facts->itemId);
                    $inDescription = in_array($recipient->userId, $described, true);
                }

                $rows[] = [
                    'id' => (new Notification)->newUniqueId(),
                    'user_id' => $recipient->userId,
                    'kind' => $kind->value,
                    'event_id' => $event->id,
                    'project_id' => $facts->projectId,
                    'work_item_id' => $facts->itemId,
                    'actor_id' => $event->actor_id,
                    'data' => json_encode(NotificationFacts::data($event, $kind, $inDescription), JSON_THROW_ON_ERROR),
                    'inbox' => $inbox,
                    'dedupe_key' => "event:{$event->id}",
                    // the moment of the event, not of the consumer (P2): a late consumer sorts it where it happened
                    'created_at' => $created,
                    'updated_at' => $now,
                ];
                if ($mail) {
                    $mailing[] = $recipient->userId;
                }
                break;
            }
        }

        $fresh = $this->unwritten($event, array_column($rows, 'user_id'));
        $inboxes = array_column(array_filter($rows, fn (array $row) => $row['inbox']), 'user_id');

        return self::deliver($rows, array_values(array_intersect($mailing, $fresh)), array_values(array_intersect($inboxes, $fresh)), self::scopeOf($event, $facts->itemId));
    }

    /**
     * Whether a notification of the kind goes to the inbox and by mail, as the stored choices of the person say; mail
     * counts as off while no mail server is set (K9, A274). Shared with SendDueReminders and EndDeferrals.
     *
     * @param  array<string, bool>  $stored
     * @return array{bool, bool} inbox, mail
     */
    public static function channels(NotificationKind $kind, array $stored): array
    {
        return [Preferences::enabled($kind, Channel::Inbox, $stored), MailSetup::configured() && Preferences::enabled($kind, Channel::Mail, $stored)];
    }

    /**
     * Writes the rows (without `mail_id`) per BLOCK, unless one with the same `dedupe_key` is there: each row of a
     * person in `$mailing` joins their open mail collection of the scope (collect), and the people in `$inboxing` hear
     * `notifications.changed` after the commit. Who counts as new decides the caller. Shared with SendDueReminders and
     * EndDeferrals; runs inside the caller's transaction.
     *
     * @param  array<array-key, array<string, mixed>>  $rows
     * @param  list<string>  $mailing
     * @param  list<string>  $inboxing
     * @return int how many rows it wrote
     */
    public static function deliver(array $rows, array $mailing, array $inboxing, string $scope): int
    {
        $mails = self::collect($mailing, $scope);
        NotificationsChanged::dispatchFor($inboxing, null);

        $written = 0;
        foreach (array_chunk($rows, self::BLOCK) as $block) {
            $written += Notification::query()->insertOrIgnore(array_map(fn (array $row) => [...$row, 'mail_id' => $mails[$row['user_id']] ?? null], $block));
        }

        return $written;
    }

    /**
     * The mail collection a row of the event joins: the one of its item, or of its template for a failed run, which has
     * no item (A348), of its webhook for one the system switched off (phase 11), or of its project for an unauthorized
     * merge (WEBU-24).
     */
    private static function scopeOf(Event $event, ?string $itemId): string
    {
        return match ($event->type) {
            EventType::TemplateRunFailed => "template:{$event->subject_id}",
            EventType::WebhookDisabled => "webhook:{$event->subject_id}",
            EventType::ProjectMergeGuardDetected => "guard:{$event->subject_id}",
            default => "item:{$itemId}",
        };
    }

    /**
     * The people among the IDs who have no notification of the event yet: only they join a mail and hear that their
     * inbox grew (a second delivery of the event writes nothing, its rows joined their mails the first time). No query
     * without anybody.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function unwritten(Event $event, array $ids): array
    {
        $written = [];
        foreach (array_chunk($ids, self::BLOCK) as $block) {
            array_push($written, ...Notification::query()->where('dedupe_key', "event:{$event->id}")->whereIn('user_id', $block)->pluck('user_id')->all());
        }

        return array_values(array_diff($ids, $written));
    }

    /**
     * The open mail collection of each person for the scope, by person, locked until the claim commits (K7): per BLOCK
     * people one insert for all that are missing, which the unique `open_key` decides against a second consumer, then
     * one locking read; the people go in the order of their IDs, so two callers lock the same keys in the same order.
     * The insert of a key whose collection SendNotificationMail is sending waits for the send and then opens a new one;
     * should a collection close between the insert and the read all the same, the read does not find it and a second
     * round opens a new one: no line ever joins a mail that went out. A collection that is due but not sent yet stays
     * open, a line joins it and goes out with it. A new collection gets its job, after its delay and only after the
     * commit. Shared with SendDueReminders (scope `due:<day>`); runs inside the caller's transaction.
     *
     * @param  list<string>  $ids
     * @return array<string, string> the collection by person
     */
    public static function collect(array $ids, string $scope): array
    {
        $due = now()->addMinutes((int) config('werkbuch.notification_mail_delay'));
        sort($ids);
        $open = [];
        for ($round = 0; $round < 2 && count($open) < count($ids); $round++) {
            foreach (array_chunk(array_diff($ids, array_keys($open)), self::BLOCK) as $block) {
                $new = [];
                foreach ($block as $id) {
                    $new["{$id}:{$scope}"] = [
                        'id' => (new NotificationMail)->newUniqueId(), 'user_id' => $id, 'scope' => $scope, 'open_key' => "{$id}:{$scope}",
                        // its job tries first at `due_at`: the sweeper counts its pause from there (T7-M2)
                        'due_at' => $due, 'dispatched_at' => $due, 'created_at' => now(), 'updated_at' => now(),
                    ];
                }
                NotificationMail::query()->insertOrIgnore(array_values($new));

                $found = NotificationMail::query()->whereIn('open_key', array_keys($new))->whereNull('sent_at')->lockForUpdate()->get(['id', 'user_id', 'open_key']);
                foreach ($found as $collection) {
                    $open[$collection->user_id] = $collection->id;
                    if ($collection->id === $new[(string) $collection->open_key]['id']) {
                        SendNotificationMailJob::dispatch($collection->id)->delay($due)->afterCommit();
                    }
                }
            }
        }

        return $open;
    }

    /**
     * The candidates who are active people and see the project now (without a project: active org admins), by ID, with
     * one query per BLOCK candidates and a fixed number besides (Visibility::seeing); the role index is read afresh
     * (A35), a change of access earlier in the same process counts.
     *
     * @param  list<string>  $ids
     * @return Collection<string, User>
     */
    private function reachable(?string $projectId, array $ids): Collection
    {
        Visibility::forget();
        $people = new EloquentCollection;
        foreach (array_chunk($ids, self::BLOCK) as $block) {
            $people = $people->concat(User::query()->whereKey($block)->where('type', AccountType::Person)->get());
        }
        if ($projectId === null) {
            // no project (`webhook_disabled`, K12): the rule of Notification::visibleTo, active org admins
            return $people->filter(fn (User $person) => ! $person->isDisabled() && Visibility::orgRole($person) === OrgRole::Admin)->keyBy('id');
        }
        $project = Project::query()->find($projectId);

        return collect($project === null ? [] : Visibility::seeing($project, $people))->keyBy('id');
    }
}
