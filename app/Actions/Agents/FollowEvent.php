<?php

namespace App\Actions\Agents;

use App\Access\Permission;
use App\Access\Visibility;
use App\Actions\AgentRuns\CancelRun;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Events\EventType;
use App\Jobs\CheckPullRequestMergeability;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Event;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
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
 * - `work_item.assigned` of a person to someone else than the bot of the strand: the strand pauses; a child of an
 *   epic the agent works through given to someone else ends its task, the epic goes on (A599);
 * - `work_item.state_changed` of a person to Canceled pauses the strand (A595), to Completed or Canceled a strand
 *   without an open PR ends (A804); a child of an epic the agent works through that a person closed ends its task;
 * - `agent_run.started`, `agent_run.finished`: the moves and what comes of the result;
 * - `project.merge_guard_confirmed`: the work the guard held back;
 * - `work_item.state_changed` to the step `review`, by anyone: the PR of the strand is looked at again (Agenten 7.1).
 * Only people (and templates) wake, and an agent in a run at another ticket than the one of its run, for `assigned`
 * and `unblocked` (spec Agenten 4.3, changes A561). Never: what the flow does itself (the actor `agent`), comments of
 * bots, a bot with a token of its own, what a session does at its own ticket (its end looks, HandleRunResult).
 * Answers what it did (for tests and the log).
 */
final class FollowEvent
{
    use AsAction;

    public function handle(Actor $actor, Event $event): string
    {
        return match ($event->type) {
            EventType::AgentRunStarted => self::ofRun($event, fn (AgentRun $run) => HandleRunStarted::run($actor, $run)) ?? 'started',
            EventType::AgentRunFinished => self::ofRun($event, fn (AgentRun $run) => HandleRunResult::run($actor, $run)) ?? 'finished',
            EventType::ProjectMergeGuardConfirmed => (string) ResumeAfterGuard::run($actor, array_values((array) ($event->meta['thread_ids'] ?? []))),
            default => self::both(self::byPeople($actor, $event), self::wake($actor, $event) ?? self::toReview($actor, $event)),
        };
    }

    /** A blocker leaving the way must not hide what the people's move did (a canceled strand pauses, A595): both run. */
    private static function both(string $byPeople, ?string $woke): string
    {
        return $woke ?? $byPeople;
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
            $freed = WorkItem::query()->whereIn('id', fn ($q) => $q->select('blocks.target_id')->from('work_item_relations as blocks')
                ->join('relation_types as block_types', 'block_types.id', '=', 'blocks.type_id')
                ->where('block_types.built_in', 'blocks')->where('blocks.source_id', $item->id))->get();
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
        if ($bot !== null && $bot->isBot() && self::on($item, AgentStep::Blocked)) {
            return WakeAgent::run($actor, $item, $bot, ['kind' => 'unblocked', 'keys' => $blocker === null ? [] : [$blocker->key]], ['trigger_event_id' => $event->id]) === null ? null : 'unblocked';
        }

        return self::begin($actor, $event, $item, 'werkbuch') === 'task' ? 'task' : null;
    }

    /**
     * A move of an item to the step `review`, by anyone (werkbuch's own too, Agenten 7.1): werkbuch looks at the PR of its
     * strand again, its conflict (CheckPullRequestMergeability), CI and verdict (HandleCheckResult::recheck).
     */
    private static function toReview(Actor $actor, Event $event): ?string
    {
        // recheck itself asks whether the item stands on `review` now (a move away and back again looks twice, harmless)
        $thread = $event->type === EventType::WorkItemStateChanged && $event->subject_type === 'work_item' ? AgentFlow::threadAt((string) $event->subject_id) : null;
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
        // a bot wakes only from a template, or as an agent in a run at another ticket: assignments and Todo (spec Agenten 4.3)
        $who = match (true) {
            ! $by->isBot() => 'person',
            $template && $event->type === EventType::BotAssigned => 'person',
            self::elsewhere($event, $item) && in_array($event->type, [EventType::BotAssigned, EventType::WorkItemStateChanged], true) => 'agent',
            default => null,
        };
        if ($who === null) {
            return 'ignored';
        }

        $bot = is_string($event->meta['bot_id'] ?? null) ? User::query()->find($event->meta['bot_id']) : null;

        return match ($event->type) {
            EventType::BotAssigned => $bot !== null && WakeAgent::run($actor, $item, $bot, ['kind' => 'assigned'], ['trigger_event_id' => $event->id], $who) !== null ? 'task' : 'ignored',
            EventType::BotMentioned => self::mentioned($actor, $event, $item, $bot),
            EventType::CommentCreated => self::commented($actor, $event, $item),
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

    /**
     * A mention of a bot in a new comment of a person who may edit items of the project (A603), never in a description,
     * a value or an edit: it steers the run of the bot that changes code at the item (WEBU-95, A808), else it wakes the
     * bot (`comment`). A bot that works here as none gets the note of the default bot (A711).
     */
    private static function mentioned(Actor $actor, Event $event, WorkItem $item, ?User $bot): string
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

        return self::asked($actor, $item, $bot, $comment);
    }

    /**
     * A new comment of a person steers the code run running at the item (A808); at an item of a bot on `blocked` it
     * wakes the bot (spec Agenten 4.1, 4). One that mentions a bot is left to `bot.mentioned`. A comment of a bot (with
     * `run_id` or without) never comes here (`byPeople`, A822).
     */
    private static function commented(Actor $actor, Event $event, WorkItem $item): string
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
        if ($bot === null || ! $bot->isBot() || ! self::on($item, AgentStep::Blocked) || ! Visibility::can($comment->author, Permission::ItemEdit, $item->project)) {
            return 'ignored';
        }

        return self::asked($actor, $item, $bot, $comment);
    }

    /** The cause `comment` of a comment of a person: its question stands in the prompt besides the ticket (spec Agenten 9.4). */
    private static function asked(Actor $actor, WorkItem $item, User $bot, Comment $comment): string
    {
        return WakeAgent::run($actor, $item, $bot, ['kind' => 'comment', 'comment_ids' => [$comment->id]],
            ['comment_id' => $comment->id, 'author' => $comment->author->name, 'question' => $comment->body_text], 'person') === null ? 'ignored' : 'comment';
    }

    /** Whether an item stands on the state of a step of its workflow. */
    private static function on(WorkItem $item, AgentStep $step): bool
    {
        $state = Workflow::query()->find($item->project->workflow_id)?->agentState($step);

        return $state !== null && $item->state_id === $state;
    }

    private static function reassigned(Actor $actor, Event $event, WorkItem $item): string
    {
        $thread = AgentThread::query()->where('work_item_id', $item->id)->where('status', AgentThread::OPEN)->orderByDesc('id')->first();
        $new = $event->changes['assignee_id']['new'] ?? null;
        $epic = self::epicOf($item);

        // a child of an epic the agent works through, given to someone else: its task ends, the epic goes on (A599)
        if ($thread === null && $epic !== null && $new !== $epic->bot_id) {
            return self::leaveChild($actor, $item, $epic);
        }

        if ($thread === null || $new === $thread->bot_id) {
            return 'ignored';
        }

        PauseThread::run($actor, $thread, 'left');

        return 'paused';
    }

    /** The open strand of the epic of an item, when its parent has one. */
    private static function epicOf(WorkItem $item): ?AgentThread
    {
        return $item->parent_id === null ? null : AgentThread::query()->where('work_item_id', $item->parent_id)->where('status', AgentThread::OPEN)->orderByDesc('id')->first();
    }

    /**
     * A child left the agent of its epic (a person took or closed it, A599): its task that waits or runs is canceled
     * (one on a runner ends with `canceled`, HandleRunResult goes on then); with nothing of the strand open the epic goes
     * on at once.
     */
    private static function leaveChild(Actor $actor, WorkItem $item, AgentThread $epic): string
    {
        $canceled = DB::transaction(function () use ($actor, $item, $epic): int {
            ItemLock::take($item);
            $runs = AgentFlow::openRuns($epic)->where('work_item_id', $item->id)->filter(fn (AgentRun $run) => $run->wokeBy('assigned'));
            foreach ($runs->filter(fn (AgentRun $run) => $run->status !== RunStatus::Canceling) as $run) {
                CancelRun::stop($actor, $run);
            }

            return $runs->count();
        }, 3);

        return HandleRunResult::continueEpic($actor, $epic) ?? ($canceled > 0 ? 'canceled' : 'ignored');
    }

    private static function setBack(Actor $actor, Event $event, WorkItem $item, string $who): string
    {
        $new = $event->changes['state_id']['new'] ?? null;
        $to = is_string($new) ? WorkflowState::query()->find($new) : null;

        if ($to !== null && $to->category->isClosed() && $who === 'person') {
            // a person closed an item of an agent: its strand without an open PR ends (WEBU-90, A804); one with an open PR
            // pauses at Canceled, its PR merged later leaves it canceled (A595)
            $own = AgentFlow::threadAt($item->id);
            $ended = $own !== null && EndClosedThread::run($actor, $own);
            $paused = false;
            if (! $ended && $own !== null && $own->status === AgentThread::OPEN && $to->category === StateCategory::Canceled) {
                PauseThread::run($actor, $own, 'left');
                $paused = true;
            }

            $epic = self::epicOf($item);

            return $epic !== null ? self::leaveChild($actor, $item, $epic) : ($ended ? 'closed' : ($paused ? 'paused' : 'ignored'));
        }

        // to Todo: the bot it is assigned to begins it, or goes on with it (a person moving it back resolves a hold)
        return $to !== null && self::isReady($item, $to) ? self::begin($actor, $event, $item, $who) : 'ignored';
    }

    /** Whether a state is the step `ready` of the workflow of the item (WEBU-44, A772). */
    private static function isReady(WorkItem $item, WorkflowState $to): bool
    {
        $steps = Workflow::query()->find($item->project->workflow_id)?->agentStates();

        return $steps !== null && $steps['ready'] === $to->id;
    }

    /**
     * An item came to Todo (`ready`) or its last blocker went: the bot it is assigned to begins it or goes on (`assigned`);
     * a child of an epic the agent works through is taken up by the epic (A772).
     */
    private static function begin(Actor $actor, Event $event, WorkItem $item, string $who): string
    {
        $bot = $item->assignee_id === null ? null : User::query()->find($item->assignee_id);
        if ($bot !== null && $bot->isBot() && WakeAgent::run($actor, $item, $bot, ['kind' => 'assigned'], ['trigger_event_id' => $event->id], $who) !== null) {
            return 'task';
        }

        $epic = self::epicOf($item);

        return $epic !== null && ($item->assignee_id === null || $item->assignee_id === $epic->bot_id) && in_array(HandleRunResult::continueEpic($actor, $epic), ['next_child', 'advance_epic'], true) ? 'task' : 'ignored';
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
