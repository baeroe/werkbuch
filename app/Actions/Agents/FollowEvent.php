<?php

namespace App\Actions\Agents;

use App\Access\Permission;
use App\Access\Visibility;
use App\Actions\Comments\AddComment;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\Pause;
use App\Domain\Agents\WokeBy;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Events\EventType;
use App\Jobs\CheckPullRequestMergeability;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\User;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The causes of spec Agenten 4.1 among the events of werkbuch, for AgentConsumer; each goes through the one door
 * (WakeAgent):
 * - `assigned`: `bot.assigned`, and a move of an item of a bot to the step `ready` (Todo);
 * - `unblocked`: the last open blocker of an item on `blocked` closed or its relation went; an item in Todo whose last
 *   blocker went begins (`assigned`);
 * - `comment`: a mention of the bot in a new comment of a person, and any new comment of a person at an item of a bot
 *   that stands on `blocked`; a comment while a run changes code at the item steers that run instead (WEBU-95, A808);
 *   a switched on bot with its own token does the same, like an agent, past Brakes::BOT_COMMENTS no more (WEBU-188);
 * - `epic`: a change at a child of an epic with a strand (spec Agenten 8, 3), whoever made it but the session at the
 *   epic: at once when the child closed, was deleted or went to `blocked`, any other change (new, moved, assigned, a blocker gone)
 *   only while no child is with an agent; an epic on `review` gets ready with its last child, an epic of nobody whose
 *   children are all closed goes to the bot of its strand; a ready epic that lost its last open child (closed, left or
 *   deleted) decides its merge again;
 * - `work_item.assigned` of a person to someone else than the bot of the strand: the strand pauses;
 * - `work_item.state_changed` of a person to Canceled pauses the strand (A595), to Completed or Canceled a strand
 *   without an open PR ends (A804);
 * - `answer`: `question.answered` of a question a bot asked (WEBU-246), by the person who answered;
 * - `agent_run.finished`: what comes of the result;
 * - `project.merge_guard_confirmed`: the work the guard held back;
 * - `work_item.state_changed` to the step `review`, by anyone: the PR of the strand is looked at again (Agenten 7.1), the
 *   PR of an epic gets ready (ReadyEpic).
 * Only people (and templates) wake, and like an agent an agent in a run at another ticket than the one of its run and a
 * bot an org admin switched on (`wakes_agents`) with its own token, for `assigned` and `unblocked` and with its new
 * comments (spec Agenten 4.3, changes A561, WEBU-187, WEBU-188). Never: what the flow does itself (the actor `agent`),
 * comments from the token of a run (A822), any other bot with a token of its own, what a session does at its own
 * ticket (its end looks, HandleRunResult).
 * Answers what it did (for tests and the log).
 */
final class FollowEvent
{
    use AsAction;

    public function handle(Actor $actor, Event $event): string
    {
        return match ($event->type) {
            EventType::AgentRunFinished => self::ofRun($event, fn (AgentRun $run) => HandleRunResult::run($actor, $run)) ?? 'finished',
            EventType::ProjectMergeGuardConfirmed => (string) ResumeAfterGuard::run($actor, array_values((array) ($event->meta['thread_ids'] ?? []))),
            EventType::WorkItemCreated, EventType::WorkItemUpdated, EventType::WorkItemDeleted => self::epic($actor, $event) ?? 'ignored',
            EventType::QuestionAnswered => self::answered($actor, $event),
            default => self::both(self::byPeople($actor, $event), self::wake($actor, $event) ?? self::toReview($actor, $event), self::epic($actor, $event)),
        };
    }

    /**
     * An answer to a question of a bot wakes it through the door with `answer` (WEBU-246, spec Zu tun 6.2): as a person,
     * like an agent when a bot answered (an org admin). A question of a person or of werkbuch wakes nobody. The answer
     * stands in the prompt (RunPrompts); a question answers once, so it wakes once.
     */
    private static function answered(Actor $actor, Event $event): string
    {
        $question = is_string($event->meta['question_id'] ?? null) ? Question::query()->find($event->meta['question_id']) : null;
        $asker = $question?->asked_by === null ? null : User::query()->find($question->asked_by);
        $item = WorkItem::query()->find($event->subject_id);
        $by = User::query()->find($event->actor_id);
        if ($question === null || $asker === null || ! $asker->isBot() || $item === null || $by === null) {
            return 'ignored';
        }

        return WakeAgent::run($actor, $item, $asker, ['kind' => 'answer', 'question_id' => $question->id], ['trigger_event_id' => $event->id],
            $by->isBot() ? WokeBy::Agent : WokeBy::Person) === null ? 'ignored' : 'answer';
    }

    /** A blocker leaving the way must not hide what the people's move did (a canceled strand pauses, A595): all run. */
    private static function both(string $byPeople, ?string $woke, ?string $epic): string
    {
        return $woke ?? $epic ?? $byPeople;
    }

    /** The changes at a child that reach its epic (spec Agenten 8, 3); `work_item.updated` only for its parent or rank. */
    private const EPIC_EVENTS = [EventType::WorkItemCreated, EventType::WorkItemUpdated, EventType::WorkItemStateChanged, EventType::WorkItemAssigned, EventType::WorkItemRelationRemoved, EventType::WorkItemDeleted];

    /**
     * A change at a child of an epic with a strand (spec Agenten 8, 3); null for any other event. After its PR got ready
     * only the last open child that closes or leaves counts: the merge it held is decided again.
     * Each epic the change reaches once: the parent of the item (also the one it left), and of the items a closed
     * blocker frees.
     */
    private static function epic(Actor $actor, Event $event): ?string
    {
        $deleted = $event->type === EventType::WorkItemDeleted;
        $item = match (true) {
            ! in_array($event->type, self::EPIC_EVENTS, true) || $event->subject_type !== 'work_item' => null,
            // the item is gone: its last event names what its epic needs (WEBU-171)
            $deleted => (new WorkItem)->forceFill(['id' => $event->subject_id, 'project_id' => $event->project_id, 'number' => $event->meta['number'] ?? 0, 'parent_id' => $event->meta['parent_id'] ?? null]),
            default => WorkItem::query()->find($event->subject_id),
        };
        $changes = $event->changes ?? [];
        if ($item === null || ($event->type === EventType::WorkItemUpdated && ! isset($changes['parent_id']) && ! isset($changes['rank']))) {
            return null;
        }
        $new = $event->type === EventType::WorkItemStateChanged ? ($changes['state_id']['new'] ?? null) : null;
        $to = is_string($new) ? WorkflowState::query()->find($new) : null;
        // a deleted child counts like a closed one
        $closed = $deleted || $to?->category->isClosed();

        /** @var array<string, WorkItem> $epics the epic → the child that changed */
        $epics = array_filter([(string) $item->parent_id => $item, (string) ($changes['parent_id']['old'] ?? '') => $item], fn ($key) => $key !== '', ARRAY_FILTER_USE_KEY);
        if ($closed) {
            // a blocker that closed frees the children it blocks: a change at their epics too
            foreach (AgentFlow::blockedBy($item->id)->whereNotNull('parent_id')->orderBy('id')->get() as $freed) {
                $epics[(string) $freed->parent_id] ??= $freed;
            }
        }

        $run = is_string($event->meta['run_id'] ?? null) ? AgentRun::query()->find($event->meta['run_id']) : null;
        $woke = null;
        foreach ($epics as $epicId => $child) {
            $thread = AgentThread::query()->where('work_item_id', $epicId)->where('per_child', true)->where('status', AgentThread::OPEN)->first();
            // the session at the epic made it itself: its end looks (spec Agenten 8, 3)
            if ($thread === null || $run?->work_item_id === $epicId) {
                continue;
            }
            // a ready epic lost an open child (it closed, left or was deleted): the merge it held decides again (WEBU-150)
            if ($thread->ready_requested_at !== null) {
                $left = $child->is($item) && ($closed || ($changes['parent_id']['old'] ?? null) === $epicId);
                $woke = ($left ? ReadyEpic::decideAgain($actor, $thread) : null) ?? $woke;

                continue;
            }
            $now = $child->is($item) && ($closed || ($to !== null && AgentFlow::on($item, AgentStep::Blocked)));
            $woke = self::wakeEpic($actor, $event, $thread, $child, $now) ?? $woke;
        }

        return $woke;
    }

    /**
     * Wakes the agent of an epic with `epic` for a change at one of its children (`$now`: it closed or went to
     * `blocked`, else only while no child is with an agent). An epic on `review` with its last child closed gets ready
     * instead; an epic of nobody whose children are all closed goes to the bot of its strand first. An epic of a person
     * or a closed one: nothing.
     */
    private static function wakeEpic(Actor $actor, Event $event, AgentThread $thread, WorkItem $child, bool $now): ?string
    {
        $epic = WorkItem::query()->findOrFail($thread->work_item_id);
        $ready = ReadyEpic::run($actor, $thread);
        if ($ready !== 'waiting') {
            return $ready;
        }
        if ($epic->state->category->isClosed() || (! $now && ReadyEpic::atWork($thread))) {
            return null;
        }

        if ($epic->assignee_id === null && ReadyEpic::done($thread, $epic)) {
            $bot = User::query()->findOrFail($thread->bot_id);
            DB::transaction(fn () => AgentFlow::assign($bot, ItemLock::take($epic), $bot->id), 3);
        }
        $bot = User::query()->find($epic->fresh()?->assignee_id);

        return $bot !== null && $bot->isBot() && WakeAgent::run($actor, $epic, $bot, ['kind' => 'epic', 'keys' => [$child->key]], ['trigger_event_id' => $event->id]) !== null ? 'epic' : null;
    }

    /**
     * What a blocker leaving the way frees (WEBU-51): its Completed/Canceled state (whoever moved it, werkbuch's own merge
     * too) frees the items it blocks, a removed relation frees the item of its event; each begins like after an
     * assignment. Null for any other event.
     */
    private static function wake(Actor $actor, Event $event): ?string
    {
        $item = $event->subject_type === 'work_item' ? WorkItem::query()->find($event->subject_id) : null;
        if ($item === null) {
            return null;
        }

        if ($event->type === EventType::WorkItemRelationRemoved) {
            // only a `blocks` relation that the item was the target of frees it (not "relates", not the blocker's own end)
            $old = $event->changes['relation']['old'] ?? null;
            $blocks = is_array($old) && ($old['direction'] ?? null) === 'inward'
                && RelationType::query()->whereKey($old['relation_type_id'] ?? null)->where('built_in', 'blocks')->exists();
            if (! $blocks) {
                return null;
            }
            $freed = collect([$item]);
        } elseif ($event->type === EventType::WorkItemStateChanged && WorkflowState::query()->whereKey($event->changes['state_id']['new'] ?? null)->first()?->category->isClosed()) {
            $freed = AgentFlow::blockedBy($item->id)->get();
        } else {
            return null;
        }

        $started = $freed->map(fn (WorkItem $blocked) => $blocked->archived_at === null && AgentFlow::blockers($blocked) === [] ? self::freed($actor, $event, $blocked, $event->type === EventType::WorkItemRelationRemoved ? null : $item) : null)->filter();

        return $started->first();
    }

    /**
     * An item whose last blocker went: on `blocked` its bot wakes with `unblocked` (spec Agenten 4.1, 3), in Todo it begins.
     */
    private static function freed(Actor $actor, Event $event, WorkItem $item, ?WorkItem $blocker): ?string
    {
        $bot = $item->assignee_id === null ? null : User::query()->find($item->assignee_id);
        if ($bot !== null && $bot->isBot() && AgentFlow::on($item, AgentStep::Blocked)) {
            return WakeAgent::run($actor, $item, $bot, ['kind' => 'unblocked', 'keys' => $blocker === null ? [] : [$blocker->key]], ['trigger_event_id' => $event->id]) === null ? null : 'unblocked';
        }

        return self::begin($actor, $event, $item, WokeBy::Werkbuch) === 'task' ? 'task' : null;
    }

    /**
     * A move of an item to the step `review`, by anyone (werkbuch's own too, Agenten 7.1): werkbuch looks at the PR of its
     * strand again, its conflict (CheckPullRequestMergeability), CI and verdict (HandleCheckResult::recheck).
     */
    private static function toReview(Actor $actor, Event $event): ?string
    {
        // recheck itself asks whether the item stands on `review` now (a move away and back again looks twice, harmless)
        $thread = $event->type === EventType::WorkItemStateChanged && $event->subject_type === 'work_item' ? AgentFlow::threadAt((string) $event->subject_id) : null;
        if ($thread !== null && $thread->per_child && $thread->ready_requested_at === null) {
            $ready = ReadyEpic::run($actor, $thread); // it asks whether the epic stands on `review`, with no child open

            return $ready === 'waiting' ? null : $ready;
        }
        if ($thread?->pr_number === null) {
            return null;
        }

        $outcome = HandleCheckResult::recheck($actor, $thread);
        if ($outcome !== null) {
            CheckPullRequestMergeability::dispatch($thread->id);
        }

        return $outcome;
    }

    private static function byPeople(Actor $actor, Event $event): string
    {
        $by = User::query()->find($event->actor_id);
        $item = $event->subject_type === 'work_item' ? WorkItem::query()->find($event->subject_id) : null;
        $template = ($event->meta['via'] ?? null) === Actor::VIA_TEMPLATE;
        if ($by === null || $item === null || ($event->meta['reason'] ?? null) === Actor::AGENT) {
            return 'ignored';
        }
        // a bot wakes only from a template, or like an agent: in a run at another ticket by assignments and Todo, with its
        // own token switched on by comments too (spec Agenten 4.3, WEBU-187, WEBU-188)
        $wakes = [EventType::BotAssigned, EventType::WorkItemStateChanged];
        $who = match (true) {
            ! $by->isBot() => WokeBy::Person,
            $template && $event->type === EventType::BotAssigned => WokeBy::Person,
            self::elsewhere($event, $item) && in_array($event->type, $wakes, true) => WokeBy::Agent,
            self::manager($event, $by) && in_array($event->type, [...$wakes, EventType::BotMentioned, EventType::CommentCreated], true) => WokeBy::Agent,
            default => null,
        };
        if ($who === null) {
            return 'ignored';
        }

        $bot = is_string($event->meta['bot_id'] ?? null) ? User::query()->find($event->meta['bot_id']) : null;

        return match ($event->type) {
            EventType::BotAssigned => $bot !== null && WakeAgent::run($actor, $item, $bot, ['kind' => 'assigned'], ['trigger_event_id' => $event->id], $who) !== null ? 'task' : 'ignored',
            EventType::BotMentioned => self::mentioned($actor, $event, $item, $bot, $who),
            EventType::CommentCreated => self::commented($actor, $event, $item, $who),
            EventType::WorkItemAssigned => self::reassigned($actor, $event, $item),
            default => self::setBack($actor, $event, $item, $who),
        };
    }

    /** Whether an event comes from the token of a run at another ticket than its subject (spec Agenten 4.3). */
    private static function elsewhere(Event $event, WorkItem $item): bool
    {
        $run = is_string($event->meta['run_id'] ?? null) ? AgentRun::query()->find($event->meta['run_id']) : null;

        return $run !== null && $run->work_item_id !== $item->id;
    }

    /** Whether an event comes from the own token of a bot an org admin switched on to wake agents (`wakes_agents`, WEBU-187). */
    private static function manager(Event $event, User $by): bool
    {
        return $by->wakes_agents && isset($event->meta['token_id']) && ! isset($event->meta['run_id']);
    }

    /**
     * A mention of a bot in a new comment of a person who may edit items of the project (A603), never in a description,
     * a value or an edit: it steers the run of the bot that changes code at the item (WEBU-95, A808), else it wakes the
     * bot (`comment`). A bot that works here as none gets the note of the default bot (A711).
     */
    private static function mentioned(Actor $actor, Event $event, WorkItem $item, ?User $bot, WokeBy $who): string
    {
        $id = $event->meta['comment_id'] ?? null;
        $comment = ($event->meta['source'] ?? null) === 'comment' && ! isset($event->meta['edited']) && is_string($id) ? Comment::query()->find($id) : null;

        if ($bot === null || $comment === null || ! Visibility::can($comment->author, Permission::ItemEdit, $item->project)) {
            return 'ignored';
        }
        if (SteerRun::run($actor, $item, $comment, $bot) !== null) {
            return 'steered';
        }
        if (AgentFlow::refusal($bot, $item->project, steps: false, off: false) !== null) {
            NoteMentionRefusal::run($actor, $item, $comment, $bot);

            return 'ignored';
        }

        return self::asked($actor, $item, $bot, $comment, $who);
    }

    /**
     * A new comment of a person steers the code run running at the item (A808); at an item of a bot on `blocked` it
     * wakes the bot (spec Agenten 4.1, 4). One that mentions a bot is left to `bot.mentioned`. Of bots only a switched on
     * one with its own token comes here, never a comment from the token of a run (`byPeople`, A822, WEBU-188).
     */
    private static function commented(Actor $actor, Event $event, WorkItem $item, WokeBy $who): string
    {
        $comment = is_string($event->meta['comment_id'] ?? null) ? Comment::query()->find($event->meta['comment_id']) : null;
        $mentioned = array_values((array) ($event->meta['mentioned'] ?? []));
        if ($comment === null || User::query()->whereIn('id', $mentioned)->where('type', 'bot')->exists()) {
            return 'ignored';
        }
        if (SteerRun::run($actor, $item, $comment) !== null) {
            return 'steered';
        }

        $bot = $item->assignee_id === null ? null : User::query()->find($item->assignee_id);
        if ($bot === null || ! $bot->isBot() || ! AgentFlow::on($item, AgentStep::Blocked) || ! Visibility::can($comment->author, Permission::ItemEdit, $item->project)) {
            return 'ignored';
        }

        return self::asked($actor, $item, $bot, $comment, $who);
    }

    /**
     * The cause `comment` of a new comment: its question stands in the prompt besides the ticket (spec Agenten 9.4). Of a
     * switched on bot it wakes like an agent, and not past the limit of comments of bots (WEBU-188).
     */
    private static function asked(Actor $actor, WorkItem $item, User $bot, Comment $comment, WokeBy $who): string
    {
        if ($who === WokeBy::Agent && self::talkative($item, $comment)) {
            return 'ignored';
        }

        return WakeAgent::run($actor, $item, $bot, ['kind' => 'comment', 'comment_ids' => [$comment->id]],
            ['comment_id' => $comment->id, 'author' => $comment->author->name, 'question' => $comment->body_text], $who) === null ? 'ignored' : 'comment';
    }

    /**
     * Whether switched on bots wrote more than Brakes::BOT_COMMENTS comments at the item up to this one since the last
     * comment of a person before it (WEBU-188): a mention answers in a light run without a brake of its own, two bots
     * could talk for ever. Counted in the order of the comments, not of their events, so a consumer behind changes
     * nothing; comments from the token of a run do not count. Past the limit the default bot says so, once since that
     * person.
     */
    private static function talkative(WorkItem $item, Comment $comment): bool
    {
        $comments = Comment::query()->where('work_item_id', $item->id);
        $person = (clone $comments)->where('id', '<', $comment->id)->whereHas('author', fn ($query) => $query->where('type', 'person'))->max('id');
        $since = (clone $comments)->when($person !== null, fn ($query) => $query->where('id', '>', $person));
        $count = (clone $since)->where('id', '<=', $comment->id)->whereNull('run_id')
            ->whereHas('author', fn ($query) => $query->where('type', 'bot')->where('wakes_agents', true))->count();
        if ($count <= Brakes::BOT_COMMENTS) {
            return false;
        }

        $note = __('agents.comment.bots_limit', ['count' => Brakes::BOT_COMMENTS], AgentFlow::locale());
        $bot = User::defaultBot();
        if (! $since->where('author_id', $bot->id)->where('body_text', $note)->exists()) {
            AddComment::run(Actor::agent($bot), $item, ['body' => $note]);
        }

        return true;
    }

    private static function reassigned(Actor $actor, Event $event, WorkItem $item): string
    {
        $thread = AgentThread::query()->where('work_item_id', $item->id)->where('status', AgentThread::OPEN)->orderByDesc('id')->first();
        $new = $event->changes['assignee_id']['new'] ?? null;

        if ($thread === null || $new === $thread->bot_id) {
            return 'ignored';
        }

        PauseThread::run($actor, $thread, Pause::Left);

        return 'paused';
    }

    private static function setBack(Actor $actor, Event $event, WorkItem $item, WokeBy $who): string
    {
        $new = $event->changes['state_id']['new'] ?? null;
        $to = is_string($new) ? WorkflowState::query()->find($new) : null;

        if ($to !== null && $to->category->isClosed() && $who === WokeBy::Person) {
            // a person closed an item of an agent: its strand without an open PR ends (WEBU-90, A804); one with an open PR
            // pauses at Canceled, its PR merged later leaves it canceled (A595)
            $own = AgentFlow::threadAt($item->id);
            if ($own !== null && EndClosedThread::run($actor, $own)) {
                return 'closed';
            }
            if ($own !== null && $own->status === AgentThread::OPEN && $to->category === StateCategory::Canceled) {
                PauseThread::run($actor, $own, Pause::Left);

                return 'paused';
            }

            return 'ignored';
        }

        // to Todo: the bot it is assigned to begins it, or goes on with it (a person moving it back resolves a hold)
        return $to !== null && in_array($to->id, AgentFlow::steps($item, AgentStep::Ready), true) ? self::begin($actor, $event, $item, $who) : 'ignored';
    }

    /**
     * An item came to Todo (`ready`) or its last blocker went: the bot it is assigned to begins it or goes on (`assigned`).
     */
    private static function begin(Actor $actor, Event $event, WorkItem $item, WokeBy $who): string
    {
        $bot = $item->assignee_id === null ? null : User::query()->find($item->assignee_id);

        return $bot !== null && $bot->isBot() && WakeAgent::run($actor, $item, $bot, ['kind' => 'assigned'], ['trigger_event_id' => $event->id], $who) !== null ? 'task' : 'ignored';
    }

    /**
     * @param  callable(AgentRun): mixed  $then
     */
    private static function ofRun(Event $event, callable $then): ?string
    {
        $run = AgentRun::query()->find($event->subject_id);
        if ($run === null) {
            return 'ignored';
        }

        $answer = $then($run);

        return is_string($answer) ? $answer : null;
    }
}
