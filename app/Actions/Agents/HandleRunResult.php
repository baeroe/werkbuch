<?php

namespace App\Actions\Agents;

use App\Domain\Agents\Contract;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Events\EventType;
use App\Jobs\AdvanceAgentEpic;
use App\Jobs\PostReviewVerdict as PostReviewVerdictJob;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Event;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * What werkbuch does with the end of a run (spec Agenten 7.2): it reads how the ticket stands, never a line of the answer.
 * - `review`: the verdict and the findings as a comment at the item and at the PR (for a PR of a person a GitHub
 *   review: approve or a comment, never „request changes“); at the PR of an agent an approve may merge, findings make a
 *   correction. A review of a commit the PR has left behind changes nothing.
 * - work at the item of a strand: the table of 7.2 (causes that wait, taken, `blocked`, closed, a question answered,
 *   `review` with a PR, another state the agent may set, a forgotten `review`, else `unfinished` once, then a person).
 *   The final text becomes a comment of the bot only when the session wrote none at the item and it was asked or the
 *   item now waits or is closed. Work without a strand only answers; a child of an epic by rule A goes on as before.
 * - `failed`, `timed_out`, `lost`: a comment with the reason; at a strand it holds for a person (spec Agenten 7.3).
 * - `canceled`: nothing.
 */
final class HandleRunResult
{
    use AsAction;

    public function handle(Actor $actor, AgentRun $run): string
    {
        $run = $run->fresh(['bot', 'workItem', 'thread', 'project']) ?? $run;

        return match (true) {
            $run->status === RunStatus::Canceled => self::canceled($actor, $run),
            ! $run->status->finished() => 'nothing',
            $run->status !== RunStatus::Succeeded => self::failed($actor, $run),
            $run->type === RunType::Review => self::review($actor, $run),
            default => self::code($actor, $run),
        };
    }

    /**
     * A run failed for good, ran out of time or was lost (spec Agenten 7.3): a comment with the reason; at its strand
     * (a review of the PR of an agent too, A598) the strand holds for a person, the item goes to „Pending“ and to the
     * responsible person of the bot. A run without a strand only says so.
     */
    private static function failed(Actor $actor, AgentRun $run): string
    {
        $item = $run->workItem;
        if ($item === null) {
            return 'nothing';
        }

        // findings that waited for a run that changes code die with it: the next run starts from the item (A607)
        if ($run->thread !== null && $run->codes()) {
            AgentThread::query()->whereKey($run->thread->id)->update(['pending_causes' => null]);
        }

        $reason = $run->error ?? $run->status->value;
        AgentFlow::comment($run->bot, $item, __('agents.comment.failed', ['type' => $run->type->value, 'reason' => $reason], AgentFlow::locale()), $run->id);
        if ($run->thread?->work_item_id === $item->id) {
            PauseThread::run($actor, $run->thread, 'person');
        } elseif ($run->thread !== null) {
            AgentFlow::move($run->bot, $item, AgentStep::Blocked); // a child of an epic by rule A (until Agenten 8)
        } elseif ($run->type === RunType::Work) {
            self::wakeWaiting($actor, $run, $item); // what waited for a light run is not lost with it (spec Agenten 4.2)
        }

        return 'failed';
    }

    /**
     * A task of a child of an epic was canceled because the child left the agent (a person took or closed it, A599): the
     * strand goes on with the next child, or the epic is ready. A light run wakes with what waited for it (spec Agenten
     * 4.2). Any other canceled run: nothing.
     */
    private static function canceled(Actor $actor, AgentRun $run): string
    {
        $thread = $run->thread;
        if ($thread === null && $run->type === RunType::Work && $run->workItem !== null) {
            return self::wakeWaiting($actor, $run, $run->workItem) ? 'woke' : 'nothing';
        }
        $child = $run->workItem?->fresh(['state']);
        if (! $run->wokeBy('assigned') || $thread === null || $child === null || $thread->work_item_id === $child->id || $thread->status !== AgentThread::OPEN) {
            return 'nothing';
        }

        // a child still with the agent: someone stopped the run itself, the strand waits for them
        if (in_array($child->assignee_id, [$run->bot_id, null], true) && ! $child->state->category->isClosed()) {
            return 'nothing';
        }

        return self::continueEpic($actor, $thread) ?? 'nothing';
    }

    /**
     * The next step of an epic the agent works through, once none of its runs is open any more: the task of the next
     * child, else ReadyEpic. Null while a run of the strand is open.
     */
    public static function continueEpic(Actor $actor, AgentThread $thread): ?string
    {
        if ($thread->fresh()?->status !== AgentThread::OPEN || AgentFlow::openRuns($thread)->isNotEmpty()) {
            return null;
        }

        // an epic on its own branch never goes by rule A: its children run in strands of their own (WEBU-71, WEBU-77)
        if ($thread->per_child) {
            AdvanceAgentEpic::dispatch($thread->id)->afterCommit();

            return 'advance_epic';
        }

        $epic = WorkItem::query()->findOrFail($thread->work_item_id);
        $bot = User::query()->findOrFail($thread->bot_id);
        $next = WakeAgent::nextChild($thread, $epic, $bot);

        if ($next === null && WakeAgent::waitsForReady($thread, $epic, $bot)) {
            return 'waiting_ready'; // children in the backlog: the epic is not ready yet (A772)
        }

        return $next !== null && WakeAgent::task($actor, $bot, $thread, $next, null) !== null ? 'next_child' : ReadyEpic::run($actor, $thread);
    }

    /**
     * The full answer of a run as people read it, without a `Verdict:` line werkbuch read (WEBU-99); a runner before
     * WEBU-89 sends only the summary, cut at 2 000 characters. Null without an answer, or when the line was all of it.
     */
    private static function report(AgentRun $run): ?string
    {
        $text = Contract::forPeople((string) ($run->result['text'] ?? $run->result['summary'] ?? ''));

        return $text === '' ? null : $text;
    }

    private static function review(Actor $actor, AgentRun $run): string
    {
        $verdict = $run->result['verdict'] ?? 'changes';
        $text = Contract::forPeople((string) ($run->result['text'] ?? ''));

        return DB::transaction(function () use ($actor, $run, $verdict, $text): string {
            $items = WorkItem::query()->whereIn('id', WorkItemLink::query()->select('work_item_id')
                ->where('repository_github_id', $run->repository_github_id)->where('number', $run->pr_number))->orderBy('id')->get();
            foreach ($items as $item) {
                ItemLock::take($item);
            }

            // the items, the runs of the strand, then the strand (A592)
            [$runs, $thread] = $run->thread === null ? [collect(), null] : AgentFlow::lockStrand($run->thread);
            if ($thread !== null && ($thread->status !== AgentThread::OPEN || $thread->head_sha !== $run->head_sha)) {
                return 'stale';
            }

            // the PR of a person moved on meanwhile: no approve of a commit it left, the links keep their review (A596)
            if ($thread === null && WorkItemLink::query()->where('repository_github_id', $run->repository_github_id)->where('number', $run->pr_number)
                ->where('head_sha', '!=', $run->head_sha)->exists()) {
                return 'stale';
            }

            // a run that changes code is at work (a correction a person asked for, A606): an approve of the commit it
            // starts on is no verdict the strand keeps, and none goes to GitHub; findings wait for its end (A607)
            $coding = $thread !== null && $runs->contains(fn (AgentRun $open) => $open->codes());
            $held = $coding && $verdict === 'approve';

            WorkItemLink::query()->where('repository_github_id', $run->repository_github_id)->where('number', $run->pr_number)
                ->update(['review' => $held ? null : $verdict, 'review_sha' => $held ? null : $run->head_sha]);
            $sha = substr((string) $run->head_sha, 0, 7);
            $body = ($held ? __('agents.comment.review.held', ['pr' => '#'.$run->pr_number, 'sha' => $sha], AgentFlow::locale())
                : __('agents.comment.review.'.$verdict, ['pr' => '#'.$run->pr_number, 'sha' => $sha], AgentFlow::locale()))."\n\n".$text;
            foreach ($thread === null ? $items : $items->where('id', $thread->work_item_id) as $item) {
                AgentFlow::comment($run->bot, $item, $body, $run->id);
            }
            if (! $held) {
                PostReviewVerdictJob::dispatch($run->id)->afterCommit();
            }

            if ($thread === null) {
                return 'reviewed';
            }

            if ($held) {
                return 'held';
            }
            if (! $coding) {
                $thread->forceFill(['review_sha' => $run->head_sha, 'review_verdict' => $verdict])->save();
            }

            if ($verdict === 'approve') {
                ApproveAndMerge::run($actor, $thread);

                return 'approved';
            }

            WakeAgent::pullRequest($actor, $thread, 'review', $text, $run->head_sha);

            return 'changes';
        }, 3);
    }

    /**
     * The end of a session of work (spec Agenten 7.2): werkbuch reads how the ticket stands, never a line of the answer.
     * A run without a strand only answers; a child of an epic by rule A goes on as before (Agenten 8 replaces it).
     */
    private static function code(Actor $actor, AgentRun $run): string
    {
        $thread = $run->thread;
        $item = $run->workItem;
        if ($item === null) {
            return 'nothing';
        }

        // whether the session wrote at the ticket itself: read before werkbuch writes anything of its own
        $wrote = Comment::query()->where('work_item_id', $item->id)->where('run_id', $run->id)->exists();
        if ($thread === null) {
            $answered = self::closing($run, $item, $wrote);
            if (self::wakeWaiting($actor, $run, $item)) {
                return 'woke';
            }

            return self::handOver($actor, $run, $item) ? 'handed' : ($answered ? 'answered' : 'nothing');
        }

        return $thread->work_item_id === $item->id ? self::own($actor, $run, $thread, $item, $wrote) : self::child($actor, $run, $thread, $item, $wrote);
    }

    /** The rows of the table of spec Agenten 7.2 for the item of the strand itself, in their order (the epic waits for Agenten 8). */
    private static function own(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item, bool $wrote): string
    {
        // a new commit in this session: the commit the runner reports, or the head the strand knew at the start moved
        $fresh = $thread->fresh() ?? $thread;
        $context = $run->context ?? [];
        $start = $context['start_head'] ?? null;
        $commit = self::commit($run);
        $pushed = $commit !== null || (array_key_exists('start_head', $context) && $fresh->head_sha !== $start);
        $unarrived = $commit !== null && $fresh->pr_number !== null && $fresh->head_sha === $start;
        $pending = $fresh->pending_causes ?? [];
        $fresh->forceFill(['pending_causes' => null] + ($pushed ? ['pushed_sha' => $unarrived ? $commit : null, 'pushed_at' => $unarrived ? now() : null] : []))->save();

        // causes that wait at the strand wake it and nothing else counts (spec Agenten 4.2, 7.2): comments handed to the run
        // that never reached its session (WEBU-95, A808), and what came while it ran; a `pull_request` of a head a push
        // left behind judged something else and goes (A607), a commit the PR does not have yet is awaited (A610)
        $missed = Comment::query()->with('author')->where('steer_run_id', $run->id)->whereNull('steered_at')->orderBy('id')->get();
        if ($missed->isNotEmpty()) {
            $pending[] = ['cause' => ['kind' => 'comment', 'comment_ids' => $missed->modelKeys()], 'by' => 'werkbuch', 'context' => ['source' => 'comments',
                'findings' => __('agents.findings.steered', [], AgentFlow::locale())."\n\n".$missed->map(fn (Comment $comment) => "{$comment->author->name}: {$comment->body_text}")->implode("\n\n")]];
        }
        $woke = null;
        foreach ($pending as $entry) {
            $head = $entry['cause']['head_sha'] ?? null;
            if ($entry['cause']['kind'] === 'pull_request' && $head !== null && ($pushed || $head !== $fresh->head_sha)) {
                continue;
            }
            $woke = WakeAgent::run($actor, $item, $run->bot, $entry['cause'], $entry['context'] + ['kept' => true], $entry['by']) ?? $woke;
        }
        if ($woke !== null) {
            return 'woke';
        }

        // a strand a person or werkbuch holds stays held: only a person goes on
        if ($fresh->status !== AgentThread::OPEN) {
            return 'nothing';
        }
        // an epic still working through its children goes on (until Agenten 8): on its own branch ReadyEpic, by rule A
        // the next child or ready
        if (AgentFlow::epicPending($fresh)) {
            return $fresh->per_child ? ReadyEpic::run($actor, $fresh) : (self::continueEpic($actor, $fresh) ?? 'waiting');
        }

        $item = $item->fresh(['state', 'project']) ?? $item;
        if ($item->assignee_id !== $run->bot_id) {
            return self::handOver($actor, $run, $item) ? 'handed' : 'taken';
        }

        self::closing($run, $item, $wrote);
        $openPr = EndClosedThread::openPr($fresh);
        $closed = $item->state->category->isClosed();

        if (self::on($item, AgentStep::Blocked)) {
            return self::unblocked($actor, $run, $fresh, $item) ?? 'blocked';
        }
        // closed without code: done ends the strand as merged (a child of an epic has the epic go on), canceled as closed (A804)
        if ($closed && ! $pushed && ! $openPr) {
            if ($item->state->category === StateCategory::Completed) {
                CompleteThread::run($actor, $fresh, 'merged');

                return 'done';
            }
            EndClosedThread::run($actor, $fresh);

            return 'closed';
        }
        // a question answered: the ticket stays as it was
        if ($run->causes !== [] && collect($run->causes)->every(fn (array $cause) => $cause['kind'] === 'comment') && ! $pushed
            && ! Event::query()->where('type', EventType::WorkItemStateChanged->value)->where('subject_id', $item->id)->where('meta->run_id', $run->id)->exists()) {
            return 'answered';
        }
        // CI and review judge the PR; a conflict the run did not resolve stays one (the door makes one per head)
        if (self::on($item, AgentStep::Review) && $openPr && ($pushed || ! $run->wokeBy('pull_request', 'conflict'))) {
            HandleCheckResult::recheck($actor, $fresh);

            return 'review';
        }
        if (! $closed && ! self::on($item, AgentStep::Working, AgentStep::Ready, AgentStep::Review)) {
            $workflow = Workflow::query()->find($item->project->workflow_id);
            if (in_array($item->state_id, [...($workflow?->agentExtraStates() ?? []), $workflow?->initial_state_id], true)) {
                return 'nothing'; // the agent put it there on purpose (spec Agenten 5.3)
            }
        }

        // commits without a PR yet: its webhook may come a little later, the sweep says „no PR“ after that (noPr)
        if ($fresh->repository_github_id !== null && $fresh->pr_number === null && $pushed && ($closed || self::on($item, AgentStep::Working, AgentStep::Ready, AgentStep::Review))) {
            if ($closed) {
                AgentFlow::move($run->bot, $item, AgentStep::Working, true);
            }
            $fresh->forceFill(['awaiting_pr_since' => now()])->save();

            return 'awaiting_pr';
        }
        // it only forgot to say it is done
        if (self::on($item, AgentStep::Working, AgentStep::Ready) && $openPr && ! $fresh->pr_draft && $pushed) {
            AgentFlow::move($run->bot, $item, AgentStep::Review);

            return 'review';
        }

        return self::unfinished($actor, $fresh, $item, $fresh->repository_github_id !== null && $fresh->pr_number === null && self::on($item, AgentStep::Review) ? 'no_pr' : 'open', $wrote ? null : self::report($run));
    }

    /**
     * The causes that came while a light run worked (spec Agenten 4.2): kept at the run, or at the strand of the bot a
     * person opened meanwhile (an assignment); its end wakes with them through the door, each once, whether it succeeded,
     * failed or was canceled: nothing waits for a run that is gone. Answers whether it woke.
     */
    private static function wakeWaiting(Actor $actor, AgentRun $run, WorkItem $item): bool
    {
        $pending = $run->context['pending_causes'] ?? [];
        $strand = AgentThread::query()->where('work_item_id', $item->id)->where('bot_id', $run->bot_id)->where('status', AgentThread::OPEN)->whereNotNull('pending_causes')->first();
        if ($strand !== null) {
            $pending = [...$pending, ...($strand->pending_causes ?? [])];
            $strand->forceFill(['pending_causes' => null])->save();
        }

        $woke = false;
        foreach ($pending as $entry) {
            $woke = WakeAgent::run($actor, $item, $run->bot, $entry['cause'], $entry['context'], $entry['by']) !== null || $woke;
        }

        return $woke;
    }

    /**
     * After the end of a session (spec Agenten 4.2): when it moved its ticket or assigned it, and it had no strand or the
     * ticket now belongs to another agent, the door looks at the cause `assigned` for the bot it belongs to now. So a
     * light run takes the ticket it runs at, and an agent hands its ticket on; own changes never wake mid-session.
     */
    private static function handOver(Actor $actor, AgentRun $run, WorkItem $item): bool
    {
        $bot = $item->assignee_id === null ? null : User::query()->find($item->assignee_id);
        $touched = Event::query()->where('subject_id', $item->id)->where('meta->run_id', $run->id)
            ->whereIn('type', [EventType::WorkItemStateChanged->value, EventType::WorkItemAssigned->value])->exists();

        return $touched && $bot !== null && $bot->isBot() && WakeAgent::run($actor, $item, $bot, ['kind' => 'assigned'], [], 'agent') !== null;
    }

    /**
     * The session ended without it being clear how the ticket goes on (spec Agenten 7.2): once the cause `unfinished`
     * wakes the agent; when the session it woke ended so too, the strand pauses for a person (`needs_person`: „Pending“,
     * the responsible person, a comment of what is missing). Also the sweep for a strand whose PR never came.
     */
    public static function unfinished(Actor $actor, AgentThread $thread, WorkItem $item, string $reason, ?string $said = null): string
    {
        $last = AgentRun::query()->where('thread_id', $thread->id)->whereNotNull('finished_at')->orderByDesc('finished_at')->orderByDesc('id')->first();
        if ($last?->wokeBy('unfinished')) {
            PauseThread::run($actor, $thread, 'person', rtrim(__('agents.comment.needs_person', [], AgentFlow::locale())."\n\n".__('agents.comment.unfinished.'.$reason, [], AgentFlow::locale())."\n\n".($said ?? '')), $last->id);

            return 'needs_person';
        }

        return WakeAgent::atStrand($actor, $thread, ['kind' => 'unfinished', 'reason' => $reason]) === null ? 'nothing' : 'unfinished';
    }

    /**
     * The ticket waits on `blocked` (spec Agenten 4.1 to 3): a blocker that closed during the session must not be lost.
     * With none open any more and one closed since the run started, the agent wakes with `unblocked`. Null otherwise.
     */
    private static function unblocked(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item): ?string
    {
        $closed = WorkItem::query()->whereIn('id', fn ($q) => $q->select('blocks.source_id')->from('work_item_relations as blocks')
            ->join('relation_types as block_types', 'block_types.id', '=', 'blocks.type_id')
            ->where('block_types.built_in', 'blocks')->where('blocks.target_id', $item->id))
            ->where('closed_at', '>=', $run->started_at ?? $run->created_at)->orderBy('id')->get()->map(fn (WorkItem $blocker) => $blocker->key);
        if ($closed->isEmpty() || AgentFlow::blockers($item) !== []) {
            return null;
        }

        return WakeAgent::atStrand($actor, $thread, ['kind' => 'unblocked', 'keys' => $closed->all()]) === null ? null : 'unblocked';
    }

    /**
     * The final text of the session as a comment of the bot (spec Agenten 7.2): only when the session wrote none at the
     * ticket and it was asked something or the ticket now waits (`blocked`) or is closed. Answers whether it wrote.
     */
    private static function closing(AgentRun $run, WorkItem $item, bool $wrote): bool
    {
        $asked = $run->wokeBy('comment');
        $item = $item->fresh(['state', 'project']) ?? $item;
        $text = self::report($run) ?? ($asked ? (string) __('agents.comment.no_answer', [], AgentFlow::locale()) : null);
        if ($wrote || $text === null || ! ($asked || $item->state->category->isClosed() || self::on($item, AgentStep::Blocked))) {
            return false;
        }
        AgentFlow::comment($run->bot, $item, $text, $run->id);

        return true;
    }

    /** Whether an item stands on the state of one of the steps of its workflow. */
    private static function on(WorkItem $item, AgentStep ...$steps): bool
    {
        $workflow = Workflow::query()->find($item->project->workflow_id);

        return $workflow !== null && in_array($item->state_id, array_map(fn (AgentStep $step) => $workflow->agentState($step), $steps), true);
    }

    /**
     * A child of an epic by rule A (until Agenten 8): the agent set its state; a child still with it, open and not
     * waiting (the agent's or nobody's) goes to „In Review“ for the PR of the epic (without a repo to „Gemergt“), then
     * the epic goes on.
     */
    private static function child(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item, bool $wrote): string
    {
        self::closing($run, $item, $wrote);
        $item = $item->fresh(['state', 'project']) ?? $item;
        if (in_array($item->assignee_id, [$run->bot_id, null], true) && ! $item->state->category->isClosed() && ! self::on($item, AgentStep::Blocked)) {
            AgentFlow::move($run->bot, $item, $thread->repository_github_id === null ? AgentStep::Merged : AgentStep::Review);
        }

        return self::continueEpic($actor, $thread) ?? 'waiting';
    }

    /**
     * The commit the runner reports, null without one or when it is the head the run started on: a worktree behind its
     * branch that pulled the head of the PR reports it as new (WEBU-105, A814).
     */
    private static function commit(AgentRun $run): ?string
    {
        $commit = $run->result['commit'] ?? null;

        return is_string($commit) && $commit !== '' && $commit !== ($run->context['start_head'] ?? null) ? $commit : null;
    }
}
