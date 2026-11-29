<?php

namespace App\Live;

use App\Events\EventType;
use App\Models\Event;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * One message on one live channel (phase plan 8 "Live"), sent at once (ShouldBroadcastNow, through Broadcasts) under
 * the name `live`. It carries IDs and the type only, never a title, a text or a value (A279): the browser reads again
 * through the API, which checks the right to read. `$socket` is the tab that made the change: Reverb leaves it out
 * (A282).
 */
final class LiveMessage implements ShouldBroadcastNow
{
    /**
     * The most pages a `page.deleted` names in `page_ids` (T6-M3): Reverb takes a request of 10 000 bytes at most
     * (`max_request_size`, with the request line and the headers), and each ID costs 31 bytes in the escaped `data`.
     * 200 IDs stay near 6 500 bytes; the browser remembers as many deleted IDs (`GONE_MAX` in `hooks/live.ts`).
     */
    public const PAGE_IDS_MAX = 200;

    /**
     * The most channels one message names (A451): the Pusher client refuses more than 100 in one call, and a request
     * with 100 own channels (`presence-user.` and an ULID, about 45 bytes each in the body) and the IDs of a project
     * event stays near 5 500 bytes, within the 10 000 Reverb takes. The consumer splits longer lists itself.
     */
    public const CHANNELS_MAX = 100;

    /**
     * @param  list<Channel>  $channels  one to CHANNELS_MAX
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        private readonly array $channels,
        private readonly array $payload,
        public readonly ?string $socket = null,
    ) {}

    /**
     * What an event says on a channel: `{event_id, type, project_id, page_id, template_id, item_id, comment_id,
     * actor_id}`, missing ones as `null`. The item is the subject of `work_item.*` and `comment.*` (A227), the comment
     * stands in their meta, the page is the subject of `page.*` (A318), the template the subject of `template.*` and the
     * one a run made an item from (`meta.template.id` of its `work_item.created`, A352): the browser loads that
     * template's log and next run again and leaves a deleted one alone (T14-I1/I2); `automation.updated` names nothing (it holds
     * for the organisation, WEBU-73); `agent_run.*` names the item of the run (`meta.item_id`, A478), whose activity shows it. `page.deleted` adds `page_ids`, the whole subtree from `meta.page_ids`
     * (the root first); a subtree of more than PAGE_IDS_MAX pages is too large to name and comes as `null`, as does an
     * event that names none: the browser loads the tree again and takes what is no longer in it as gone. The same
     * message may go to several channels at once (the own channels of the people who see a project, A451).
     */
    public static function of(Event $event, Channel ...$channels): self
    {
        $group = $event->type->group();
        $item = in_array($group, ['work_item', 'comment'], true) ? $event->subject_id : null;
        if ($group === 'agent_run') {
            $named = $event->meta['item_id'] ?? null;
            $item = is_string($named) ? $named : null;
        }
        $comment = $event->meta['comment_id'] ?? null;
        $socket = $event->meta['socket'] ?? null;
        $template = $group === 'template' ? $event->subject_id : null;
        if ($event->type === EventType::WorkItemCreated) {
            $named = $event->meta['template']['id'] ?? null;
            $template = is_string($named) ? $named : null;
        }

        $payload = [
            'event_id' => $event->id,
            'type' => $event->type->value,
            'project_id' => $event->project_id,
            'page_id' => $group === 'page' ? $event->subject_id : null,
            'template_id' => $template,
            'item_id' => $item,
            'comment_id' => is_string($comment) ? $comment : null,
            'actor_id' => $event->actor_id,
        ];
        if ($event->type === EventType::PageDeleted) {
            $named = $event->meta['page_ids'] ?? null;
            $ids = is_array($named) ? array_values(array_filter($named, 'is_string')) : [];
            // none named (an event without the list) is not "no page": `null` lets the browser read the tree (T10-M3)
            $payload['page_ids'] = $ids === [] || count($ids) > self::PAGE_IDS_MAX ? null : $ids;
        }

        return new self(array_values($channels), $payload, is_string($socket) ? $socket : null);
    }

    /**
     * The badge and the inbox of the person load again (`notifications.changed`, no event behind it).
     */
    public static function notificationsChanged(string $userId, ?string $socket): self
    {
        return new self([new PresenceChannel("user.{$userId}")], [
            'event_id' => null,
            'type' => 'notifications.changed',
            'project_id' => null,
            'page_id' => null,
            'template_id' => null,
            'item_id' => null,
            'comment_id' => null,
            'actor_id' => null,
            'unread_changed' => true,
        ], $socket);
    }

    /**
     * New lines in the log of a run at an item (`agent_run.log` on `private-work-item.{id}`, WEBU-28, A641): the item
     * reads them through the API (`filter[after]`); no event behind it, sent by RunLog at most once a run and second.
     */
    public static function runLog(string $runId, string $itemId, string $projectId): self
    {
        return new self([new PrivateChannel("work-item.{$itemId}")], [
            'event_id' => null,
            'type' => 'agent_run.log',
            'project_id' => $projectId,
            'page_id' => null,
            'template_id' => null,
            'item_id' => $itemId,
            'comment_id' => null,
            'actor_id' => null,
            'run_id' => $runId,
        ]);
    }

    /**
     * The checks of a PR linked to an item changed (`work_item.checks_changed` on `private-project.{id}`, WEBU-28, A648):
     * a check run, a workflow run or a commit status came or changed; no event behind it, sent by ChecksChanged. The
     * browser loads the item again as for every `work_item.*`.
     */
    public static function checksChanged(string $itemId, string $projectId): self
    {
        return new self([new PrivateChannel("project.{$projectId}")], [
            'event_id' => null,
            'type' => 'work_item.checks_changed',
            'project_id' => $projectId,
            'page_id' => null,
            'template_id' => null,
            'item_id' => $itemId,
            'comment_id' => null,
            'actor_id' => null,
        ]);
    }

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return $this->channels;
    }

    public function broadcastAs(): string
    {
        return 'live';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
