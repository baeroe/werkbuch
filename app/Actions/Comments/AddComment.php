<?php

namespace App\Actions\Comments;

use App\Access\Authorize;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\Comment;
use App\Models\WorkItem;
use App\Models\WorkItemSubscriber;
use App\RichText\Document;
use App\Support\Actor;
use App\Support\AttachmentLinks;
use App\Support\CommentInput;
use App\Support\ItemLock;
use App\Support\ItemReferences;
use App\Support\Mentions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Adds a comment to a work item (`POST /api/v1/work-items/{item}/comments`, spec 4.10): whoever reads the item
 * (`item.comment`, viewers and outsiders of a public project too, bots through their tokens). The text is read through
 * the rules of saving before any lock (CommentInput); then the locks of P1 (ItemLock::take), an archived project or item
 * takes no comment (409 `project_archived`, `archived`, A240). The writer's uploads the text names become the comment's
 * (AttachmentLinks).
 *
 * A person who comments watches the item (reason `commented`) without lifting an opt-out (A246); who the comment
 * mentions watches it with an opt-out lifted (Mentions), and a mentioned bot gets `bot.mentioned` with the comment.
 * `comment.created` hangs on the item (A227) with `meta.comment_id` and `meta.mentioned` (only when it names somebody).
 * A comment changes nothing of the item: its `updated_at` stays (P1). A comment of a bot that answers a run of an agent
 * names it (`$runId`, never from the input: `comments.run_id` and `meta.run_id`, A643), as does one written through the
 * token of a run (A822).
 */
final class AddComment
{
    use AsAction;

    /** The keys of the body (the OpenAPI document names them, K15); others are passed over. */
    public const FIELDS = ['body', 'body_json'];

    /**
     * @param  array<array-key, mixed>  $input  `body` (Markdown) or `body_json` (Tiptap JSON)
     * @param  string|null  $runId  the run of an agent the comment answers (AgentFlow::comment); else the run of the token
     *
     * @throws ValidationException
     * @throws Problem
     */
    public function handle(Actor $actor, WorkItem $item, array $input, ?string $runId = null): Comment
    {
        Authorize::check($actor, 'create', Comment::class, $item);

        // reading Markdown is the expensive step: never under a lock
        [$body, $key] = CommentInput::body($input, $item->project, $actor->user, null);

        $comment = DB::transaction(function () use ($actor, $item, $body, $key, $runId): Comment {
            $locked = ItemLock::take($item);
            ItemLock::refuseArchived($locked);

            return self::write($actor, $locked, $body, $key, $runId);
        }, 3);

        Comment::loadForResource($comment, $actor->user);

        return $comment;
    }

    /**
     * Writes a comment the caller has read (CommentInput) and may write onto an item it has locked (ItemLock) in its
     * transaction: the row, its uploads, watching, the event, the bots it mentions and the references. UpdateWorkItem
     * writes the comment of a change with it (WEBU-153). Without `$runId` the comment names the run of the token (A822).
     */
    public static function write(Actor $actor, WorkItem $locked, Document $body, string $key, ?string $runId): Comment
    {
        $runId ??= $actor->token?->agent_run_id;
        $comment = Comment::query()->create([
            'work_item_id' => $locked->id,
            'author_id' => $actor->user->id,
            'run_id' => $runId,
            'body' => $body->toJson(),
            'body_text' => $body->toText(),
        ]);
        AttachmentLinks::link($comment, $locked->project, $actor->user, [$key => $body]);

        if ($actor->user->isPerson()) {
            // an existing row stays as it is: an opt-out above all (A246)
            WorkItemSubscriber::query()->firstOrCreate(['work_item_id' => $locked->id, 'user_id' => $actor->user->id], ['reason' => 'commented']);
        }
        $mentioned = ['comment' => Mentions::after($locked, [], $body->mentionedUserIds(), $actor->user)];

        EventRecorder::record(EventType::CommentCreated, $actor, $locked, $locked->project, null, ['comment_id' => $comment->id] + ($runId === null ? [] : ['run_id' => $runId]) + Mentions::meta($mentioned));
        UpdateWorkItem::announceBots($actor, $locked, $mentioned, $comment->id);
        // a bot's comment quotes code, logs and reviews: the keys there relate nothing (A796)
        if ($actor->user->isPerson()) {
            ItemReferences::queue($actor, $locked, ItemReferences::anew($locked, [], [$key => $body]));
        }

        return $comment;
    }
}
