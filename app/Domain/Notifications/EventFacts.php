<?php

namespace App\Domain\Notifications;

/**
 * What `Recipients` needs to know about an event of the outbox; the consumer reads it (phase 8, task 5). IDs are the
 * ULIDs of the accounts; who is a person, active and still sees the project, the caller checks afterwards.
 */
final readonly class EventFacts
{
    /**
     * The fields nobody hears of as a change: the manual order (A270) and the deferral (WEBU-141: the day it ends has a
     * notification of its own, `deferral_ended`).
     */
    public const QUIET_FIELDS = ['rank', 'deferred_until'];

    /**
     * @param  string  $type  the event type, `work_item.updated`
     * @param  list<string>  $changedFields  the fields of the change as `fieldsOf()` reads them
     * @param  list<string>  $mentioned  the people mentioned anew (`meta.mentioned`), only people, without the actor
     * @param  ?string  $assignee  the new assignee of `work_item.assigned` and `work_item.created`, otherwise null
     * @param  list<string>  $watchers  the subscribers of the item without `unsubscribed_at`
     * @param  list<string>  $optedOut  the subscribers of the item with `unsubscribed_at`
     * @param  ?string  $leadId  the lead of the project
     * @param  ?array<string, mixed>  $stateSnapshot  `meta.states` of `work_item.state_changed`
     * @param  ?string  $templateAuthorId  who wrote the template of `template.run_failed` (`meta.author_id`)
     * @param  ?string  $causedBy  the person an automation or a template run acted for (`meta.on_behalf_of`, A342,
     *                             K12): left out like the actor
     * @param  list<string>  $orgAdmins  the active people with the org role admin, for `webhook.disabled` (phase 11, K12) and `project.merge_guard_detected` (WEBU-24)
     */
    public function __construct(
        public string $type,
        public ?string $actorId,
        public ?string $projectId,
        public ?string $itemId,
        public array $changedFields,
        public array $mentioned,
        public ?string $assignee,
        public array $watchers,
        public array $optedOut,
        public ?string $leadId,
        public ?array $stateSnapshot,
        public ?string $templateAuthorId = null,
        public ?string $causedBy = null,
        public array $orgAdmins = [],
    ) {}

    /**
     * The fields an event changed, in the order of its `changes`: without QUIET_FIELDS, `attachment` for `changes.attachments`, `relation` for a relation added or removed, `pull_request`
     * for a PR linked or merged (WEBU-25).
     *
     * @param  ?array<string, mixed>  $changes
     * @return list<string>
     */
    public static function fieldsOf(string $type, ?array $changes): array
    {
        if (in_array($type, ['work_item.relation_added', 'work_item.relation_removed'], true)) {
            return ['relation'];
        }

        if (in_array($type, ['work_item.link_added', 'work_item.link_merged'], true)) {
            return ['pull_request'];
        }

        $fields = [];
        foreach (array_keys($changes ?? []) as $field) {
            if (! in_array($field, self::QUIET_FIELDS, true)) {
                $fields[] = $field === 'attachments' ? 'attachment' : $field;
            }
        }

        return $fields;
    }
}
