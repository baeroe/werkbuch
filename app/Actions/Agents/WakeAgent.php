<?php

namespace App\Actions\Agents;

use App\Actions\AgentRuns\CancelRun;
use App\Actions\AgentRuns\EnqueueRun;
use App\Actions\GitHub\DetectUnauthorizedPush;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunFlow;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Agents\WokeBy;
use App\Domain\Workflow\AgentStep;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The one door every cause goes through (spec Agenten 4.2): `assigned`, `pull_request`, `unblocked`, `comment`, `epic`,
 * `unfinished`, `answer` wake the agent `$bot` at `$item` with at most one run of work per ticket and bot.
 * - It checks whether the bot works here (AgentFlow::refusal): an agent switched off still gets its run, it waits with
 *   `agent_off` (as with the merge guard); any other refusal makes no run.
 * - The strand: the open or held strand of the bot while the item is his; a new one when the item is his and the cause
 *   is `assigned` (in Todo and not blocked) or it stands on `working`, `review` or `blocked`; else none (a question at
 *   someone else's ticket: a light run). A strand of another bot pauses, the item went to this one; the strand of an
 *   epic goes with the epic.
 * - A held strand (`needs_person`) goes on only for a person (`$by` WokeBy::Person), who sets the brakes back to zero, as does
 *   any assignment by a person; the guard and GitHub disconnected wait for the admins.
 * - A run that waits takes the cause (strand and `light` anew); while one runs at the strand the cause waits there
 *   (`pending_causes`), the end of the run wakes with it (HandleRunResult).
 * - Brakes (spec 4.4, 7.1): a `pull_request` once per head commit, counted against `max_corrections` (a conflict against
 *   `max_conflicts`); an agent that wakes a ticket a strand worked on before counts one round too, even with another
 *   bot or after the strand ended. At the brake the strand holds for a person.
 * Epics (spec Agenten 8): the agent leads them; a strand at an epic holds its branch and PR (`per_child`), a child gets a
 * strand of its own into it, and work at the epic is light while its PR is missing or a draft (6.3). The cause `epic`
 * comes from the changes of its children (FollowEvent).
 * Locks the item (a child, then its epic), the runs, then the strand (A592).
 *
 * @phpstan-import-type PendingCause from RunFlow
 */
final class WakeAgent
{
    use AsAction;

    /** Where the findings of a `pull_request` that counts against `max_corrections` come from: CI, the review, people, a merge GitHub refused, the guard (a `conflict` counts apart). */
    public const SOURCES = ['ci', 'review', 'comments', 'merge', 'guard'];

    /** The causes that run light without a strand: a question to the agent, and the answer to one of its own (WEBU-246). */
    public const LIGHT = ['comment', 'answer'];

    /** Why a strand pauses that only the admins open again: the guard against an unauthorized merge, GitHub gone. */
    public const HELD = ['guard', 'github'];

    /**
     * @param  array<string, mixed>  $cause  `{kind, …facts}` (AgentRun::CAUSES)
     * @param  array<string, mixed>  $context  what the prompt keeps (`findings`, `source`, `question`, `author`, `head_sha`, `trigger_event_id`)
     * @param  bool  $kept  a cause that waited at the strand for a run that pushed nothing: its head gets no second look
     */
    public function handle(Actor $actor, WorkItem $item, User $bot, array $cause, array $context = [], WokeBy $by = WokeBy::Werkbuch, bool $kept = false): ?AgentRun
    {
        return DB::transaction(function () use ($actor, $item, $bot, $cause, $context, $by, $kept): ?AgentRun {
            $locked = ItemLock::take($item);
            // a child locks its epic too, before the runs (A592): the strand it opens may make the one of the epic
            if ($locked->parent_id !== null) {
                WorkItem::query()->lockForUpdate()->find($locked->parent_id);
            }
            $kind = $cause['kind'];
            $own = $locked->assignee_id === $bot->id;
            if ($locked->archived_at !== null || (! $own && $kind !== 'comment')) {
                return null;
            }
            // a bot switched off still gets the run: it waits with `agent_off` (spec Agenten 4.2)
            if (AgentFlow::refusal($bot, $locked->project, steps: ! in_array($kind, self::LIGHT, true), off: false) !== null) {
                return null;
            }

            $runs = AgentRun::query()->lockForUpdate()->where('work_item_id', $locked->id)->where('bot_id', $bot->id)->where('type', RunType::Work->value)
                ->whereIn('status', [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value])->orderBy('id')->get();
            $thread = self::strand($actor, $locked, $bot, $kind, $by);
            if ($thread === false) {
                return null;
            }

            // a person who gives the strand back or moves it to Todo: what people wrote since its last run (spec 7.2)
            if ($thread !== null && $by === WokeBy::Person && $kind === 'assigned' && ! $thread->wasRecentlyCreated) {
                $context += ['source' => 'comments', 'findings' => AgentFlow::commentsSince($thread, $locked)];
            }

            $waiting = $runs->first(fn (AgentRun $run) => $run->status->pending());
            if ($waiting !== null) {
                return self::join($waiting, $thread, $cause, $context);
            }
            // while a run of the bot works at the ticket the cause waits for its end: at the strand, or, without one, at the
            // light run itself (spec Agenten 4.2); one being canceled goes, the cause gets a run of its own
            $running = $runs->first(fn (AgentRun $run) => $run->status === RunStatus::Running && in_array($run->thread_id, [null, $thread?->id], true));
            if ($running !== null) {
                self::remember($thread ?? $running, ['cause' => $cause, 'context' => $context, 'by' => $by->value, ...($kept ? ['kept' => true] : [])]);

                return null;
            }

            return self::enqueue($actor, $locked, $bot, $thread, $cause, $context, $by, $kept);
        }, 3);
    }

    /**
     * A cause that waits for the end of the run that works: in `pending_causes` of the strand, else in the flow of the
     * light run (HandleRunResult wakes with it). The same cause waits once.
     *
     * @param  PendingCause  $entry
     */
    private static function remember(AgentThread|AgentRun $holder, array $entry): void
    {
        $pending = $holder instanceof AgentThread ? ($holder->pending_causes ?? []) : $holder->flow->pendingCauses;
        if (in_array($entry, $pending, true)) {
            return;
        }
        $holder instanceof AgentThread
            ? $holder->forceFill(['pending_causes' => [...$pending, $entry]])->save()
            : $holder->forceFill(['flow' => $holder->flow->withPendingCauses([...$pending, $entry])])->save();
    }

    /**
     * The door for a strand: its item and its bot.
     *
     * @param  array<string, mixed>  $cause
     * @param  array<string, mixed>  $context
     */
    public static function atStrand(Actor $actor, AgentThread $thread, array $cause, array $context = []): ?AgentRun
    {
        return self::run($actor, WorkItem::query()->findOrFail($thread->work_item_id), User::query()->findOrFail($thread->bot_id), $cause, $context);
    }

    /**
     * The cause `pull_request` at a strand (spec Agenten 4.1, 2): CI red, findings of the review, a conflict, people, a
     * merge GitHub refused, the guard lifted; the findings stand in the prompt besides the ticket (spec Agenten 9.4). A
     * conflict names the commit of the base GitHub compared with (`base_sha`, WEBU-225), when it said; red CI its red
     * checks (`checks`, `<kind>:<id>`, WEBU-332).
     *
     * @param  list<string>|null  $checks
     */
    public static function pullRequest(Actor $actor, AgentThread $thread, string $reason, ?string $findings, ?string $head = null, ?string $base = null, ?array $checks = null): ?AgentRun
    {
        return self::atStrand($actor, $thread, ['kind' => 'pull_request', 'reason' => $reason, 'pr_number' => $thread->pr_number, 'head_sha' => $head,
            ...($base === null ? [] : ['base_sha' => $base]), ...($checks === null ? [] : ['checks' => $checks])],
            array_filter(['head_sha' => $head, 'source' => $reason, 'findings' => $findings], fn ($value) => $value !== null));
    }

    /**
     * The strand the run takes (locked, after the runs), null for none, false when nothing may wake: a held strand and no
     * person, an assignment that cannot begin yet (Backlog, a blocker), a strand that ended.
     */
    private static function strand(Actor $actor, WorkItem $item, User $bot, string $kind, WokeBy $by): AgentThread|false|null
    {
        $thread = $previous = AgentFlow::threadAt($item->id);
        $own = $item->assignee_id === $bot->id;
        if ($thread !== null && $thread->bot_id !== $bot->id && $own) {
            if ($thread->per_child) {
                // the strand of an epic holds its branch and PR and the strands of its children: it goes with the epic
                [, $thread] = AgentFlow::lockStrand($thread);
                $thread->forceFill(['bot_id' => $bot->id])->save();
            } else {
                PauseThread::run($actor, $thread, Pause::Left); // the item went to this bot: the strand of the other one holds
                $thread = null;
            }
        }
        $begins = AgentFlow::readyToBegin($item) && AgentFlow::blockers($item) === [];

        if ($thread !== null && $thread->bot_id === $bot->id && $own) {
            [, $thread] = AgentFlow::lockStrand($thread);
            $person = $by === WokeBy::Person;
            if (in_array($thread->pause_reason, self::HELD, true) || ($thread->status === AgentThread::PAUSED && ! $person) || ($kind === 'assigned' && ! $person && ! $begins)) {
                return false;
            }
            if ($person && ($thread->status === AgentThread::PAUSED || $kind === 'assigned')) {
                // a person goes on: the brakes start again; while the guard holds the project the strand stays held for it,
                // the run waits with the runs of the project (A597)
                $guarded = AgentFlow::guarded($thread->project_id);
                $thread->forceFill(['corrections' => 0, 'conflicts' => 0, 'status' => $guarded ? AgentThread::PAUSED : AgentThread::OPEN,
                    'pause_reason' => $guarded ? DetectUnauthorizedPush::REASON : null])->save();
            }

            return $thread;
        }

        // a pull request and an unclear end belong to a strand that is there; any other cause opens one where the item stands
        $working = ! in_array($kind, ['pull_request', 'unfinished'], true) && in_array($item->state_id, AgentFlow::steps($item, AgentStep::Working, AgentStep::Review, AgentStep::Blocked), true);
        if ($own && ($kind === 'assigned' ? $begins : $working)) {
            return self::open($item, $bot, AgentFlow::repositoryOf($item->project_id), $by, previous: $previous);
        }

        return in_array($kind, self::LIGHT, true) ? null : false; // only a question and its answer run without a strand
    }

    /**
     * A new strand of the bot at the item from the base of the project; at an epic it holds the branch and PR of the epic
     * (`per_child`), a child works into the branch of its epic (WEBU-71). Woken by an agent at an item a strand worked on
     * before, it keeps the brake where that one stood (spec Agenten 4.4).
     */
    private static function open(WorkItem $item, User $bot, ?ProjectRepository $repo, WokeBy $by, ?AgentThread $previous = null): AgentThread
    {
        $before = $by === WokeBy::Agent ? $previous ?? AgentThread::query()->where('work_item_id', $item->id)->orderByDesc('updated_at')->orderByDesc('id')->first() : null;
        $epic = $item->parent_id === null ? null : self::epicStrand($bot, $item->parent_id, $repo);

        return AgentThread::query()->create([
            'bot_id' => $bot->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'status' => AgentThread::OPEN,
            'repository_github_id' => $repo?->repository->github_id, 'base_branch' => $repo === null ? null : ($epic->branch ?? $repo->base_branch),
            'branch' => AgentThread::freshBranchFor($item), 'corrections' => $before->corrections ?? 0, 'conflicts' => 0,
            'per_child' => $item->type->is_epic, 'parent_thread_id' => $epic?->id,
        ]);
    }

    /**
     * The strand of the epic of a child, locked after the child (A592): the open or paused one, else in a project with a
     * repo a new one from the base for the bot (its branch takes the child); without a repo none. Two children that
     * start at once make one: the epic row is locked first.
     */
    private static function epicStrand(User $bot, string $epicId, ?ProjectRepository $repo): ?AgentThread
    {
        $epic = WorkItem::query()->lockForUpdate()->findOrFail($epicId);
        $thread = AgentFlow::threadAt($epic->id);
        if ($thread !== null) {
            return AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
        }

        return $repo === null ? null : self::open($epic, $bot, $repo, WokeBy::Werkbuch);
    }

    /** Whether work at a strand runs light (spec Agenten 6.3): without a strand, or at an epic while its PR is missing or a draft (8). */
    public static function light(?AgentThread $thread): bool
    {
        return $thread === null || ($thread->per_child && ($thread->pr_number === null || $thread->pr_draft));
    }

    /**
     * A run that waits takes the cause (spec Agenten 4.2): its strand and `light` anew, the findings and the question
     * after its own.
     *
     * @param  array<string, mixed>  $cause
     * @param  array<string, mixed>  $context
     */
    private static function join(AgentRun $waiting, ?AgentThread $thread, array $cause, array $context): AgentRun
    {
        $mine = $waiting->context ?? [];
        foreach (['findings', 'question'] as $text) {
            if (is_string($context[$text] ?? null) && is_string($mine[$text] ?? null) && ! str_contains($mine[$text], $context[$text])) {
                $context[$text] = $mine[$text]."\n\n".$context[$text];
            }
        }
        $light = self::light($thread);
        $merged = array_diff_key($context, array_flip(EnqueueRun::COLUMNS)) + $mine;
        $flow = $thread !== null && ! $light && ! $waiting->flow->headNoted ? $waiting->flow->withStartHead($thread->head_sha) : $waiting->flow;

        $waiting->forceFill(['thread_id' => $thread?->id, 'light' => $light, 'context' => $merged, 'flow' => $flow,
            'causes' => in_array($cause, $waiting->causes, true) ? $waiting->causes : [...$waiting->causes, $cause]])->save();

        return $waiting;
    }

    /**
     * Queues the run, with the brakes of spec Agenten 4.4 and 7.1 at a strand: a `pull_request` once per head commit,
     * counted; an agent waking a ticket a strand worked on before counts a round; at the brake the strand holds.
     *
     * @param  array<string, mixed>  $cause
     * @param  array<string, mixed>  $context
     */
    private static function enqueue(Actor $actor, WorkItem $item, User $bot, ?AgentThread $thread, array $cause, array $context, WokeBy $by, bool $kept): ?AgentRun
    {
        $reason = $cause['kind'] === 'pull_request' ? (string) $cause['reason'] : null;
        $counts = $thread !== null && ($reason !== null || ($by === WokeBy::Agent && AgentRun::query()->where('work_item_id', $item->id)->whereNotNull('thread_id')->exists()));

        if ($thread !== null && $reason !== null && ! self::fresh($thread, $item, $cause, $kept)) {
            return null;
        }

        // a conflict at another base than the last one is no failed round of the agent: the base moved on, it counts from one (WEBU-225)
        $base = $reason === 'conflict' && is_string($cause['base_sha'] ?? null) ? $cause['base_sha'] : null;
        $conflicts = $thread !== null && ($base === null || $base === $thread->conflict_base_sha) ? $thread->conflicts : 0;
        if ($counts) {
            $settings = AgentProjectSettings::of($thread->project_id);
            if (! Brakes::allows($reason ?? 'comments', $thread->corrections, $conflicts, $settings->max_corrections, $settings->max_conflicts)) {
                $findings = is_string($context['findings'] ?? null) ? "\n\n".$context['findings'] : '';
                PauseThread::run($actor, $thread, Pause::Person, __('agents.comment.brake', [], AgentFlow::locale()).$findings, cause: Hold::Brake);

                return null;
            }
        }

        // the refusal above read the agent configuration EnqueueRun needs: it refuses nothing here
        $run = EnqueueRun::run($actor, $bot, $item->project, $item, RunType::Work->value, $thread, $context, [$cause], self::light($thread));

        if ($counts) {
            // a conflict (a push follows) stops the reviews of the PR; every round ends what a review decided before (A606)
            if ($reason === 'conflict') {
                foreach (AgentFlow::openRuns($thread, RunType::Review) as $review) {
                    CancelRun::stop($actor, $review);
                }
            }
            $counted = $reason === 'conflict' ? ['conflicts' => $conflicts + 1, 'conflict_base_sha' => $base ?? $thread->conflict_base_sha] : ['corrections' => $thread->corrections + 1];
            $thread->forceFill([...$counted, 'merge_sha' => null, 'review_sha' => null, 'review_verdict' => null])->save();
        }

        return $run;
    }

    /**
     * Whether a `pull_request` cause is new: a conflict only while the item stands on `review` with the bot (Agenten 7.1),
     * and each source once per head commit (a round a move back to `review` superseded counts no more, recheck; findings
     * that waited at the strand for a run that pushed nothing, `kept`, were never worked on). Red CI that names its checks
     * is new only with a red check no run of the strand was woken with at that head, superseded, kept or not: jobs a person
     * starts again leave the red ones of the attempt before standing until theirs come (WEBU-332).
     *
     * @param  array<string, mixed>  $cause
     */
    private static function fresh(AgentThread $thread, WorkItem $item, array $cause, bool $kept): bool
    {
        $reason = (string) $cause['reason'];
        $head = $cause['head_sha'] ?? null;
        if ($reason === 'conflict' && ! AgentFlow::onReview($thread, $item)) {
            return false;
        }
        if ($head === null) {
            return true;
        }
        $runs = AgentRun::query()->where('thread_id', $thread->id)->whereNot('status', RunStatus::Canceled->value);
        if ($reason === 'ci' && is_array($cause['checks'] ?? null)) {
            $seen = [];
            foreach ($runs->wokeBy('pull_request', 'ci')->get() as $run) {
                foreach ($run->causes as $woke) {
                    if (($woke['reason'] ?? null) === 'ci' && ($woke['head_sha'] ?? null) === $head && is_array($woke['checks'] ?? null)) {
                        $seen = [...$seen, ...$woke['checks']];
                    }
                }
            }

            return array_diff($cause['checks'], $seen) !== [];
        }
        $sources = $reason === 'conflict' ? ['conflict'] : self::SOURCES;

        return $kept || ! $runs->wokeBy('pull_request', ...$sources)->where('head_sha', $head)->get()->contains(fn (AgentRun $run) => ! $run->flow->superseded);
    }
}
