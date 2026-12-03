<?php

namespace App\Actions\Agents;

use App\Domain\Agents\Contract;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStep;
use App\Events\EventType;
use App\Jobs\AdvanceAgentEpic;
use App\Jobs\PostReviewVerdict as PostReviewVerdictJob;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Event;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * What werkbuch does with the end of a run (spec 7.1, 7.2): the agent never does it itself.
 * - `comment`: its answer as a comment of the bot at the item.
 * - `review`: the verdict and the findings as a comment at the item and at the PR (for a PR of a person a GitHub
 *   review: approve or a comment, never „request changes“); at the PR of an agent an approve may merge, findings make a
 *   correction. A review of a commit the PR has left behind changes nothing.
 * - `task`, `correction`, `conflict`: with a repo the item goes to „In Review“ once the strand has its PR (a task waits
 *   for it, SweepAgentThreads); a child of an epic hands over to the next child, the last makes the PR ready. Without a
 *   repo, or when the agent says the item needs no code (`Outcome: no_code`, WEBU-94), the summary becomes a comment and the item „Gemergt“ (spec 7.1; the full `text` when the runner sends it, WEBU-89). A run at a PR that pushed nothing merges
 *   nothing: findings that waited meanwhile make a correction, else the strand pauses for a person (A606, A607).
 *   Comments of people handed to the run that never reached its session make a correction first (WEBU-95, A808).
 * - `failed`, `timed_out`, `lost`: a comment with the reason, the item to „Korrektur“, no new attempt (spec 7.2).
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
            $run->status !== RunStatus::Succeeded => self::failed($run),
            $run->type === RunType::Comment => self::answer($run),
            $run->type === RunType::Review => self::review($actor, $run),
            default => self::code($actor, $run),
        };
    }

    private static function failed(AgentRun $run): string
    {
        $item = $run->workItem;
        if ($item === null) {
            return 'nothing';
        }

        // findings that waited for a run that changes code die with it: the next run starts from the item (A607)
        if ($run->thread !== null && in_array($run->type, AgentFlow::CODE, true)) {
            AgentThread::query()->whereKey($run->thread->id)->update(['pending_findings' => null]);
        }

        $reason = $run->error ?? $run->status->value;
        AgentFlow::comment($run->bot, $item, __('agents.comment.failed', ['type' => $run->type->value, 'reason' => $reason], AgentFlow::locale()), $run->id);
        // a review of the PR of an agent that failed holds the strand as a failed correction would (A598)
        if (! $run->type->light() || ($run->type === RunType::Review && $run->thread !== null)) {
            AgentFlow::move($run->bot, $item, AgentStep::Correction);
        }

        return 'failed';
    }

    /**
     * A task of a child of an epic was canceled because the child left the agent (a person took or closed it, A599): the
     * strand goes on with the next child, or the epic is ready. Any other canceled run: nothing.
     */
    private static function canceled(Actor $actor, AgentRun $run): string
    {
        $thread = $run->thread;
        $child = $run->workItem?->fresh(['state']);
        if ($run->type !== RunType::Task || $thread === null || $child === null || $thread->work_item_id === $child->id || $thread->status !== AgentThread::OPEN) {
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
        $next = StartTask::nextChild($thread, $epic, $bot);

        if ($next === null && StartTask::waitsForReady($thread, $epic, $bot)) {
            return 'waiting_ready'; // children in the backlog: the epic is not ready yet (A772)
        }

        return $next !== null && StartTask::enqueue($actor, $bot, $thread, $next, null) !== null ? 'next_child' : ReadyEpic::run($actor, $thread);
    }

    private static function answer(AgentRun $run): string
    {
        if ($run->workItem !== null) {
            AgentFlow::comment($run->bot, $run->workItem, self::report($run) ?? __('agents.comment.no_answer', [], AgentFlow::locale()), $run->id);
        }

        return 'answered';
    }

    /**
     * The full answer of a run as people read it, without the `Outcome:` line werkbuch read (WEBU-99); a runner before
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
            $coding = $thread !== null && $runs->contains(fn (AgentRun $open) => in_array($open->type, AgentFlow::CODE, true));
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

            StartCorrection::run($actor, $thread, 'review', $text, $run->head_sha);

            return 'changes';
        }, 3);
    }

    private static function code(Actor $actor, AgentRun $run): string
    {
        $thread = $run->thread;
        $item = $run->workItem;
        if ($thread === null || $item === null) {
            return 'nothing';
        }

        if (($run->result['outcome'] ?? null) === 'blocked') {
            return self::blocked($actor, $run, $thread, $item);
        }

        // the item needed no code (`Outcome: no_code`, WEBU-94): without a PR the strand ends as one without a repo; at a
        // PR it counts as done
        $noCode = ($run->result['outcome'] ?? null) === 'no_code';
        if ($noCode && $thread->work_item_id === $item->id && $thread->pr_number === null) {
            return self::noCode($actor, $run, $thread, $item);
        }

        // comments handed to the run that never reached its session (a CLI that cannot be steered, a comment just
        // before the end) become a correction (WEBU-95, A808)
        if ($thread->work_item_id === $item->id && ($missed = self::missedComments($run, $thread)) !== null
            && StartCorrection::run($actor, $thread, 'comments', $missed) !== null) {
            $thread->forceFill(['pending_findings' => null])->save();

            return 'correction';
        }

        // the run of the strand's own item at a PR: did it push (A606)? The head the strand knows, or the commit the runner
        // reports (the webhook of the push may come after the result)
        $start = $run->context['start_head'] ?? null;
        $own = $thread->repository_github_id !== null && $thread->work_item_id === $item->id && is_string($start);
        $commit = self::commit($run);
        $unmoved = $own && $thread->fresh()?->head_sha === $start;
        $recheck = false;
        if ($unmoved && $commit === null) {
            $outcome = self::unchanged($actor, $run, $thread, $item);
            // an epic whose PR werkbuch gave up making ready (A601) is made ready again, the strand does not pause (WEBU-70)
            if ($outcome === 'ready_epic') {
                return ReadyEpic::run($actor, $thread);
            }
            if ($outcome !== 'recheck') {
                return $outcome;
            }
            $recheck = true;
        } elseif ($own) {
            // a commit the PR does not have yet: the webhook of its push should come; the sweep looks when it does not
            // (A610)
            $thread->forceFill(['pending_findings' => null, 'pushed_sha' => $unmoved ? $commit : null, 'pushed_at' => $unmoved ? now() : null])->save();
        }

        $outcome = self::coded($actor, $run, $thread, $item, $noCode);

        // CI and review of the head waited for the run (A593): now they count; a head the strand does not know yet
        // (the push is on its way) waits for its webhook
        $fresh = $thread->fresh();
        if ($fresh !== null && $fresh->status === AgentThread::OPEN && $fresh->repository_github_id !== null && $fresh->head_sha !== null
            && (! $own || $fresh->head_sha !== $start || $recheck)) {
            HandleCheckResult::run($actor, $fresh->repository_github_id, $fresh->head_sha);
        }

        return $outcome;
    }

    /**
     * The agent could not do what the item asks (`Outcome: blocked`, WEBU-50): a comment of what it needs, the item to
     * „Pending“ and to the responsible person, no review, no merge. At its own item the strand pauses (`needs_person`);
     * a child of an epic leaves the strand running, the next child goes on and the epic is not ready while a child waits.
     */
    private static function blocked(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item): string
    {
        $text = self::report($run);

        if ($thread->work_item_id === $item->id) {
            PauseThread::run($actor, $thread, 'needs_person', $text, $run->id);

            return 'blocked';
        }

        AgentFlow::comment($run->bot, $item, rtrim(__('agents.comment.needs_person', [], AgentFlow::locale())."\n\n".($text ?? '')), $run->id);
        AgentFlow::move($run->bot, $item, AgentStep::Blocked);
        if ($run->bot->owner_id !== null) {
            AgentFlow::assign($run->bot, $item, $run->bot->owner_id);
        }

        return self::continueEpic($actor, $thread) ?? 'blocked';
    }

    /**
     * A run that should change the code of a PR pushed nothing (A606, A607): no merge on the verdicts of before. Findings
     * of CI or a review that came meanwhile become a correction (the brake counts); without any the strand pauses, the
     * item goes to „Korrektur“ and to the responsible person with a comment that nothing changed. The correction after
     * the guard on a head no review judged is no such case: it answers `recheck`, the head is looked at (A610); so is any
     * task or correction on a head without a review whose CI is not red (A814).
     */
    private static function unchanged(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item): string
    {
        return DB::transaction(function () use ($actor, $run, $thread, $item): string {
            ItemLock::take($item);
            [, $locked] = AgentFlow::lockStrand($thread);
            // findings of the head the run started on and left as it was; of another head they judged something else
            $pending = $locked->pending_findings;
            $pending = $pending !== null && $pending['head'] === $locked->head_sha ? $pending : null;
            $locked->forceFill(['pending_findings' => null])->save();
            if ($locked->status !== AgentThread::OPEN) {
                return 'nothing';
            }

            if ($pending !== null) {
                return StartCorrection::run($actor, $locked, $pending['source'], $pending['text']) === null ? 'nothing' : 'correction';
            }

            // the correction after the guard had nothing to change (the work of the canceled run stood already): its
            // head was never judged, CI and review look at it now (A610)
            if (($run->context['source'] ?? null) === 'guard' && $locked->review_sha !== $locked->head_sha) {
                return 'recheck';
            }

            // a correction that only set the proof of the item changed nothing to review in the code: the head is judged
            // again (the review of it no longer counts, so a new one may start)
            if ($run->type === RunType::Correction && self::setProof($run, $item)) {
                AgentRun::query()->where('repository_github_id', $locked->repository_github_id)->where('pr_number', $locked->pr_number)
                    ->where('type', RunType::Review->value)->where('head_sha', $locked->head_sha)->get()
                    ->each(fn (AgentRun $review) => $review->forceFill(['context' => [...($review->context ?? []), 'superseded' => true]])->save());
                $locked->forceFill(['review_sha' => null, 'review_verdict' => null])->save();

                return 'recheck';
            }

            // an epic whose PR werkbuch gave up making ready: nothing to push, ReadyEpic tries again (WEBU-70)
            if ($locked->pr_number !== null && AgentFlow::epicPending($locked) && ReadyEpic::done($locked, $item)) {
                return 'ready_epic';
            }

            // a head no review judged (a review StartReview would not start again) and whose CI is not red: CI and review
            // look at it; red CI pauses, StartCorrection makes one correction per head (WEBU-105, A814). Not after a
            // conflict: StartConflict makes one per head and the PR stays dirty, a recheck would hang in review
            $link = AgentFlow::linkOf($locked);
            $reviewed = AgentRun::query()->where('repository_github_id', $locked->repository_github_id)->where('pr_number', $locked->pr_number)
                ->where('type', RunType::Review->value)->where('head_sha', $locked->head_sha)->whereNot('status', RunStatus::Canceled->value)->get()
                ->contains(fn (AgentRun $review) => ! ($review->context['superseded'] ?? false));
            if ($run->type !== RunType::Conflict && ! $reviewed && ($link === null || $link->head_sha !== $locked->head_sha || AgentFlow::ci($link) !== 'failure')) {
                return 'recheck';
            }

            PauseThread::run($actor, $locked, 'no_change', self::report($run), $run->id);

            return 'no_change';
        }, 3);
    }

    /**
     * The comments handed to a run that the runner never confirmed (A808), as findings; null without any. Findings of CI
     * or a review that waited at the strand join them when the run pushed nothing (they judged the head it left as it
     * was, A607); after a push they judged something else and go.
     */
    private static function missedComments(AgentRun $run, AgentThread $thread): ?string
    {
        $comments = Comment::query()->with('author')->where('steer_run_id', $run->id)->whereNull('steered_at')->orderBy('id')->get();
        if ($comments->isEmpty()) {
            return null;
        }

        $missed = __('agents.findings.steered', [], AgentFlow::locale())."\n\n"
            .$comments->map(fn (Comment $comment) => "{$comment->author->name}: {$comment->body_text}")->implode("\n\n");
        $fresh = $thread->fresh();
        $pending = $fresh?->pending_findings;
        $pushed = self::commit($run) !== null || $fresh?->head_sha !== ($run->context['start_head'] ?? null);

        return $pending !== null && ! $pushed && $pending['head'] === $fresh->head_sha ? $missed."\n\n".$pending['text'] : $missed;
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

    /** Did the run set `resolution_proof` of the item (its token wrote the event while it ran)? */
    private static function setProof(AgentRun $run, WorkItem $item): bool
    {
        return Event::query()->where('type', EventType::WorkItemUpdated->value)->where('actor_id', $run->bot_id)
            ->where('subject_type', $item->getMorphClass())->where('subject_id', $item->id)
            ->where('occurred_at', '>=', $run->started_at)->get()
            ->contains(fn (Event $event) => isset($event->changes['values.resolution_proof']));
    }

    /**
     * The item needed no change of the code (`Outcome: no_code`, WEBU-94, A807), its strand has no PR: the answer as a
     * comment, the strand ends `merged` and the item goes to „Gemergt“, as without a repo; no PR is awaited, no review
     * runs. A child of an epic on its own branch has the epic go on (CompleteThread). An item a person took meanwhile
     * keeps its state and its strand (A599).
     */
    private static function noCode(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item): string
    {
        AgentFlow::comment($run->bot, $item, self::report($run) ?? __('agents.comment.done', [], AgentFlow::locale()), $run->id);
        if (! in_array($item->fresh()?->assignee_id, [$run->bot_id, null], true)) {
            return 'taken';
        }
        CompleteThread::run($actor, $thread, 'merged');

        return 'no_code';
    }

    private static function coded(Actor $actor, AgentRun $run, AgentThread $thread, WorkItem $item, bool $noCode = false): string
    {
        // the moves only while the item is still with the agent, or nobody's (a person may have taken it meanwhile, A599)
        $mine = fn (WorkItem $of): bool => in_array($of->fresh()?->assignee_id, [$run->bot_id, null], true);

        if ($thread->repository_github_id === null) {
            AgentFlow::comment($run->bot, $item, self::report($run) ?? __('agents.comment.done', [], AgentFlow::locale()), $run->id);
            if ($thread->work_item_id === $item->id) {
                CompleteThread::run($actor, $thread, 'merged');

                return 'done';
            }
            if ($mine($item)) {
                AgentFlow::move($run->bot, $item, AgentStep::Merged);
            }

            return self::continueEpic($actor, $thread) ?? 'waiting';
        }

        if ($thread->work_item_id !== $item->id) {
            if ($mine($item)) {
                // a child by rule A that needed no code is done; the others wait for the PR of the epic
                AgentFlow::move($run->bot, $item, $noCode ? AgentStep::Merged : AgentStep::Review);
            }

            return self::continueEpic($actor, $thread) ?? 'waiting';
        }

        $outcome = DB::transaction(function () use ($run, $thread, $item, $mine): string {
            ItemLock::take($item);
            [, $locked] = AgentFlow::lockStrand($thread);
            if ($locked->pr_number !== null) {
                // an epic with children before it is ready stays where it is: ReadyEpic moves it once it is (WEBU-72)
                if ($mine($item) && $locked->status === AgentThread::OPEN && ! AgentFlow::epicPending($locked)) {
                    AgentFlow::move($run->bot, $item, AgentStep::Review);
                }

                return 'review';
            }

            $locked->forceFill(['awaiting_pr_since' => now()])->save();

            return 'awaiting_pr';
        }, 3);

        if ($outcome !== 'review' || ! AgentFlow::epicPending($thread)) {
            return $outcome;
        }

        // a run at an epic by rule A while children are open (a conflict, a correction): the next child or ready
        // (WEBU-72); a correction at an epic whose PR werkbuch could not make ready (A601) makes it ready again
        return $thread->per_child ? ReadyEpic::run($actor, $thread) : (self::continueEpic($actor, $thread) ?? 'waiting');
    }
}
