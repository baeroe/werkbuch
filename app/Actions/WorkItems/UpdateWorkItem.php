<?php

namespace App\Actions\WorkItems;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Actions\Comments\AddComment;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Http\Resources\WorkItemResource;
use App\Models\Comment;
use App\Models\Event;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemSubscriber;
use App\RichText\Document;
use App\RichText\RichTextInput;
use App\Support\Actor;
use App\Support\AttachmentLinks;
use App\Support\BotIds;
use App\Support\ItemInput;
use App\Support\ItemLock;
use App\Support\ItemReferences;
use App\Support\ItemValues;
use App\Support\ManagerRounds;
use App\Support\Mentions;
use App\Support\RichTextRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Changes fields of a work item (members and admins of the project, `item.edit`): only what the input sends, all of it
 * checked before anything changes. The rich text is read before any lock; then the locks of P1 (ItemLock::take: the
 * organization shared, the project shared, the item `for update`), and everything checked against the item as locked.
 * An archived project and an archived item are read-only (409 `project_archived`, `archived`).
 *
 * The description has a version (P3): it counts up with every change of the description. A client that names the
 * version it edited (`base_description_version`) gets a 409 `description_conflict` with the item as it is now
 * (`current`) and the name of whoever changed the description last, when it has moved on meanwhile; without a version
 * the last write wins (spec 4.8). The check runs under the lock of the item, so of two edits on the same version the
 * second one always sees the first.
 *
 * The transaction runs up to three times (`DB::transaction(…, 3)`): two updates that make each other's item the parent
 * crosswise lock their own item and then the other's shared (a deadlock Laravel retries); so does an update that keeps
 * its `parent_id` while that parent is deleted (the delete locks the parent, then its children).
 */
final class UpdateWorkItem
{
    use AsAction;

    /** What the token of a run may change of an item (spec Agenten 5.2): description, values, state (RunTokenGuard::checkMove), assignee and parent, with a comment it may also write alone (WEBU-195). */
    public const AGENT_KEYS = ['description', 'description_json', 'base_description_version', 'values', 'state_id', 'resolution_id', 'assignee_id', 'parent_id', 'comment', 'comment_json'];

    /** What the token of a round of the manager may change (spec Klaus 8.3): assign, move (never to a closed state), defer, with a comment. */
    public const ROUND_KEYS = ['state_id', 'assignee_id', 'deferred_until', 'comment', 'comment_json'];

    /** The keys of the body (the OpenAPI document names them, K15); others are passed over. */
    public const FIELDS = ['title', 'description', 'description_json', 'base_description_version', 'priority', 'label_ids', 'start_date', 'due_date', 'deferred_until', 'assignee_id', 'parent_id', 'values', 'rank', 'state_id', 'resolution_id', 'comment', 'comment_json'];

    /**
     * @param  array<array-key, mixed>  $input  `title`, `description` or `description_json`, `base_description_version`, `priority`, `label_ids`, `start_date`, `due_date`, `deferred_until` (a day after today, or `null`; WEBU-141), `parent_id` (ULID or key), `values` (property key → value; only the keys sent), `rank`, `assignee_id`, `state_id` and `resolution_id` (a move, TransitionWorkItem), `comment` or `comment_json` (a comment written with the change, all or nothing, WEBU-153)
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, WorkItem $item, array $input): WorkItem
    {
        // an agent writes the description and values, moves, assigns and sets the parent (spec Agenten 5.2); the rest stays a person's
        $forbidden = array_diff(array_keys($input), RunTokenGuard::isRound($actor) ? self::ROUND_KEYS : self::AGENT_KEYS);
        if ($forbidden !== []) {
            // the detail names only fields of the body; a key that is none (`id` of an item sent back whole) has the general one
            RunTokenGuard::refuse($actor, array_diff($forbidden, self::FIELDS) === [] ? $forbidden : []);
        }

        Authorize::check($actor, 'update', $item);

        // reading Markdown is the expensive step: never under a lock
        $comment = self::comment($actor, $item, $input);
        [$input, $refused, $texts] = ItemInput::documents($input, $item->project, $actor, $item);

        $item = DB::transaction(function () use ($actor, $item, $input, $refused, $texts, $comment): WorkItem {
            $locked = ItemLock::take($item);

            if ($locked->project->archived_at !== null) {
                throw Problem::conflict('project_archived', [], __('problem.detail.project_archived'));
            }
            if ($locked->archived_at !== null) {
                throw Problem::conflict('archived', [], __('problem.detail.item_archived', ['key' => $locked->key]));
            }

            self::apply($actor, $locked, $input, refused: $refused, texts: $texts);
            if ($comment !== null) {
                AddComment::write($actor, $locked, $comment[0], $comment[1], null);
            }

            return $locked;
        }, 3);

        WorkItem::loadForResource($item, $actor->user);

        return $item;
    }

    /**
     * The comment sent with a change, read like AddComment reads one (its right, the rules of saving) before any lock;
     * `null` when none is sent or it is empty.
     *
     * @param  array<array-key, mixed>  $input
     * @return array{0: Document, 1: string}|null the text and the key that sent it
     *
     * @throws ValidationException
     * @throws Problem
     */
    private static function comment(Actor $actor, WorkItem $item, array $input): ?array
    {
        if (! array_key_exists('comment', $input) && ! array_key_exists('comment_json', $input)) {
            return null;
        }
        Authorize::check($actor, 'create', Comment::class, $item);
        /** @var array<string, mixed> $input */
        $body = RichTextInput::from($input, 'comment', RichTextRules::context($item->project, $actor->user, null));

        return $body === null ? null : [$body, array_key_exists('comment', $input) ? 'comment' : 'comment_json'];
    }

    /**
     * Applies a change to an item the caller has locked (ItemLock) and may change: no right, no lock and no archive
     * check here (BulkUpdateWorkItems checks those per item). Everything is checked before the first change. Then the
     * fields that really change are written: a new description counts its version up and refreshes its text for the
     * search; **one** `work_item.updated` names the changes as `{old, new}` (`values.<key>`, `label_ids` as lists in
     * catalog order, `description` as Tiptap JSON, `rank`); a new assignee is a `work_item.assigned` of its own
     * (`changes.assignee_id`) and watches the item from now on (reason `assigned`), even after unsubscribing before
     * (spec 4.10). A `state_id` or `resolution_id` is a move (TransitionWorkItem::move()): checked with the rest, made
     * after the fields (its own `work_item.state_changed`). `updated_at` moves only when something changed. `$reason`
     * notes why in the events (an automation). The texts sent (`$texts`) get their uploads (AttachmentLinks); whoever
     * they mention anew watches the item (Mentions) and is named in `meta.mentioned` of `work_item.updated`, a bot gets
     * its `bot.mentioned` after it.
     *
     * @param  array<array-key, mixed>  $input  as ItemInput::documents() answers it (read before the locks)
     * @param  array<string, list<string>>  $refused  the field errors of ItemInput::documents()
     * @param  array<string, Document>  $texts  the texts ItemInput::documents() read, by the key that sent them
     * @return bool whether anything changed
     *
     * @throws ValidationException
     * @throws Problem
     */
    public static function apply(Actor $actor, WorkItem $locked, array $input, ?string $reason = null, array $refused = [], array $texts = []): bool
    {
        $locked->loadMissing(['type', 'labels:labels.id', 'values.property']);
        $fields = ItemInput::patch($input, $locked, $actor->user, $refused);

        $parent = $fields['parent'] ?? null;
        if ($parent !== null) {
            ItemInput::assertTwoLevels($locked->type, $parent);
        }

        $document = $fields['description'] ?? null;
        $description = array_key_exists('description', $fields) ? $document?->toJson() : $locked->description;
        $descriptionChanged = json_encode($description) !== json_encode($locked->description);
        $base = $fields['base_description_version'] ?? null;
        if ($descriptionChanged && $base !== null && $base !== $locked->description_version) {
            throw self::conflict($actor, $locked);
        }

        // a move (`state_id`, `resolution_id`) is checked with the rest and made after the fields, like a transition
        $moving = array_key_exists('state_id', $input) || array_key_exists('resolution_id', $input);
        $state = array_key_exists('state_id', $input) ? $input['state_id'] : $locked->state_id;
        $state = is_string($state) ? $state : '';
        $resolution = TransitionWorkItem::resolutionOf($input['resolution_id'] ?? null);
        if ($moving) {
            TransitionWorkItem::check($actor, $locked, $state, $resolution);
        }
        AttachmentLinks::link($locked, $locked->project, $actor->user, $texts);
        $mentionedBefore = $texts === [] ? [] : Mentions::ofItem($locked);
        $referencedBefore = $texts === [] ? [] : ItemReferences::ofItem($locked);

        $actor = $reason === null ? $actor : $actor->withReason($reason);
        $changes = [];
        $record = function (string $field, mixed $old, mixed $new) use (&$changes): void {
            if (json_encode($old) !== json_encode($new)) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        };

        if (array_key_exists('title', $fields)) {
            $record('title', $locked->title, $fields['title']);
            $locked->title = $fields['title'];
        }
        if (array_key_exists('priority', $fields)) {
            $record('priority', $locked->priority->value, $fields['priority']->value);
            $locked->priority = $fields['priority'];
        }
        if (array_key_exists('start_date', $fields)) {
            $record('start_date', $locked->start_date?->format('Y-m-d'), $fields['start_date']);
            $locked->setAttribute('start_date', $fields['start_date']);
        }
        if (array_key_exists('due_date', $fields)) {
            $record('due_date', $locked->due_date?->format('Y-m-d'), $fields['due_date']);
            $locked->setAttribute('due_date', $fields['due_date']);
        }
        if (array_key_exists('deferred_until', $fields)) {
            $record('deferred_until', $locked->deferred_until?->format('Y-m-d'), $fields['deferred_until']);
            $locked->setAttribute('deferred_until', $fields['deferred_until']);
        }
        if (array_key_exists('parent', $fields)) {
            $record('parent_id', $locked->parent_id, $parent?->id);
            $locked->parent_id = $parent?->id;
        }
        if ($descriptionChanged) {
            $record('description', $locked->description, $description);
            $locked->description = $description;
            $locked->description_text = $document?->toText();
            $locked->description_version += 1;
        }
        if (array_key_exists('rank', $fields)) {
            $record('rank', $locked->rank, $fields['rank']);
            $locked->rank = $fields['rank'];
        }

        if (array_key_exists('label_ids', $fields)) {
            $labels = $fields['label_ids'];
            sort($labels, SORT_STRING);
            $record('label_ids', $locked->labels->modelKeys(), $labels);
            if (isset($changes['label_ids'])) {
                $locked->labels()->sync($labels);
            }
        }

        if (array_key_exists('values', $fields)) {
            $before = ItemValues::of($locked);
            $after = $fields['values'];
            $keys = array_unique([...array_keys($before), ...array_keys($after)]);
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $record("values.{$key}", $before[$key] ?? null, $after[$key] ?? null);
            }
            ItemValues::store($locked, $after, $before);
        }

        $assignee = array_key_exists('assignee_id', $fields) && $fields['assignee_id'] !== $locked->assignee_id;
        $previous = $locked->assignee_id;
        if ($assignee && $fields['assignee_id'] !== null && RunTokenGuard::wakesAgents($actor) && app(BotIds::class)->isBot($fields['assignee_id'])) {
            RunTokenGuard::checkHeld($locked);
            ManagerRounds::brake($actor, [$locked->id]); // assigning wakes the bot: a nudge of a round (spec Klaus 8.3)
            ManagerRounds::limit($actor, $locked->project_id, $fields['assignee_id'], $locked->id);
        }
        if ($assignee) {
            $locked->assignee_id = $fields['assignee_id'];
        }

        $changed = $changes !== [] || $assignee;
        if ($changed) {
            $locked->updated_at = $locked->freshTimestamp();
            $locked->save();
        }

        $mentioned = Mentions::anew($locked, $mentionedBefore, $texts, $actor->user);
        if ($changes !== []) {
            EventRecorder::record(EventType::WorkItemUpdated, $actor, $locked, $locked->project, $changes, Mentions::meta($mentioned));
        }
        self::announceBots($actor, $locked, $mentioned);
        ItemReferences::queue($actor, $locked, ItemReferences::anew($locked, $referencedBefore, $texts));
        if ($assignee) {
            self::watch($locked, $locked->assignee_id);
            EventRecorder::record(EventType::WorkItemAssigned, $actor, $locked, $locked->project, ['assignee_id' => ['old' => $previous, 'new' => $locked->assignee_id]]);
            self::announceAssignedBot($actor, $locked);
        }

        if ($moving) {
            $changed = TransitionWorkItem::move($actor, $locked, $state, $resolution, $reason, assigneeNamed: array_key_exists('assignee_id', $fields)) || $changed;
        }

        return $changed;
    }

    /**
     * `bot.mentioned` for each bot a text of the item mentions anew (Mentions), with where (`source`: `description`,
     * `values`, `comment`) and, for a comment, which one; after the event of the change itself.
     *
     * @param  array<string, list<User>>  $mentioned  source → accounts mentioned anew
     */
    public static function announceBots(Actor $actor, WorkItem $item, array $mentioned, ?string $commentId = null, bool $edited = false): void
    {
        foreach ($mentioned as $source => $accounts) {
            foreach ($accounts as $account) {
                if ($account->isBot()) {
                    EventRecorder::record(EventType::BotMentioned, $actor, $item, $item->project, null, ['bot_id' => $account->id, 'source' => $source] + ($commentId === null ? [] : ['comment_id' => $commentId]) + ($edited ? ['edited' => true] : []));
                }
            }
        }
    }

    /**
     * `bot.assigned` when the assignee of the item is a bot and not the actor itself (A371, K9; a bot that takes an item
     * on its own needs no call to hear of it, but an agent through the token of a run does, spec Agenten 4.3): subject the item, `meta.bot_id` the bot. After `work_item.assigned` of
     * a change (apply) and after `work_item.created` of an item made for a bot (CreateWorkItem::insert: a request, a
     * template, a schedule). Whether the assignee is a bot answers BotIds (a bulk change preloads its assignees).
     */
    public static function announceAssignedBot(Actor $actor, WorkItem $item): void
    {
        $assignee = $item->assignee_id;
        // an agent in a run that takes another ticket wakes for it (spec Agenten 4.3, 5.4): its run names it
        if ($assignee === null || ($assignee === $actor->user->id && ! RunTokenGuard::isRunToken($actor))) {
            return;
        }
        if (app(BotIds::class)->isBot($assignee)) {
            EventRecorder::record(EventType::BotAssigned, $actor, $item, $item->project, null, ['bot_id' => $assignee]);
        }
    }

    /**
     * The 409 of a description edited on an old version: the item as it is now, for the reader who sent the change
     * (K5), and who changed the description last (whoever recorded the last change of it; "someone" when no event says).
     */
    private static function conflict(Actor $actor, WorkItem $locked): Problem
    {
        $editor = Event::query()
            ->where('subject_type', $locked->getMorphClass())->where('subject_id', $locked->id)
            ->whereJsonContainsKey('changes->description')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->first()?->actor;

        WorkItem::loadForResource($locked, $actor->user);

        return Problem::conflict(
            'description_conflict',
            ['current' => (new WorkItemResource($locked))->resolve()],
            __('problem.detail.description_conflict', ['name' => $editor->name ?? __('items.someone')]),
        );
    }

    /**
     * The new assignee watches the item (reason `assigned`); an earlier unsubscription is lifted (spec 4.10). Bots get
     * no notifications and watch nothing; a person who watches already keeps the reason they have. Also for an assignee
     * an automation set (RunMoveAutomations).
     */
    public static function watch(WorkItem $item, ?string $assigneeId): void
    {
        $assignee = $assigneeId === null ? null : User::query()->find($assigneeId);
        if ($assignee === null || ! $assignee->isPerson()) {
            return;
        }

        $row = WorkItemSubscriber::query()->where('work_item_id', $item->id)->where('user_id', $assignee->id)->first();
        if ($row === null) {
            WorkItemSubscriber::query()->create(['work_item_id' => $item->id, 'user_id' => $assignee->id, 'reason' => 'assigned']);
        } elseif ($row->unsubscribed_at !== null) {
            $row->update(['reason' => 'assigned', 'unsubscribed_at' => null]);
        }
    }
}
