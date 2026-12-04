<?php

namespace App\Actions\Agents;

use App\Actions\AgentRuns\CancelRun;
use App\Actions\AgentRuns\EnqueueRun;
use App\Actions\GitHub\DetectUnauthorizedPush;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Exceptions\Problem;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The one door every cause goes through (spec Agenten 4.2): `assigned`, `pull_request`, `unblocked`, `comment`,
 * `unfinished` wake the agent `$bot` at `$item` with at most one run of work per ticket and bot.
 * - It checks whether the bot works here (AgentFlow::refusal): an agent switched off still gets its run, it waits with
 *   `agent_off` (as with the merge guard); any other refusal makes no run.
 * - The strand: the open or held strand of the bot while the item is his; a new one when the item is his and the cause
 *   is `assigned` (in Todo and not blocked) or it stands on `working`, `review` or `blocked`; else none (a question at
 *   someone else's ticket: a light run). A strand of another bot pauses, the item went to this one.
 * - A held strand (`needs_person`) goes on only for a person (`$by` `person`), who sets the brakes back to zero, as does
 *   any assignment by a person; the guard and GitHub disconnected wait for the admins.
 * - A run that waits takes the cause (strand and `light` anew); while one runs at the strand the cause waits there
 *   (`pending_causes`), the end of the run wakes with it (HandleRunResult).
 * - Brakes (spec 4.4, 7.1): a `pull_request` once per head commit, counted against `max_corrections` (a conflict against
 *   `max_conflicts`); an agent that wakes a ticket a strand worked on before counts one round too, even with another
 *   bot or after the strand ended. At the brake the strand holds for a person.
 * Epics keep their way until Agenten 8 (WEBU-121): an assignment of an epic or of a child of one goes through `epic`.
 * Locks the item, the runs, then the strand (A592).
 */
final class WakeAgent
{
    use AsAction;

    /** Who woke the agent: a person (a template too), an agent in a run at another ticket, werkbuch itself. */
    public const BY = ['person', 'agent', 'werkbuch'];

    /** Where the findings of a `pull_request` that counts against `max_corrections` come from: CI, the review, people, a merge GitHub refused, the guard (a `conflict` counts apart). */
    public const SOURCES = ['ci', 'review', 'comments', 'merge', 'guard'];

    /** Why a strand pauses that only the admins open again: the guard against an unauthorized merge, GitHub gone. */
    public const HELD = ['guard', 'github'];

    /**
     * @param  array<string, mixed>  $cause  `{kind, …facts}` (AgentRun::CAUSES)
     * @param  array<string, mixed>  $context  what the prompt keeps (`findings`, `source`, `question`, `author`, `head_sha`, `trigger_event_id`)
     */
    public function handle(Actor $actor, WorkItem $item, User $bot, array $cause, array $context = [], string $by = 'werkbuch'): ?AgentRun
    {
        return DB::transaction(function () use ($actor, $item, $bot, $cause, $context, $by): ?AgentRun {
            $locked = ItemLock::take($item);
            $kind = $cause['kind'];
            $own = $locked->assignee_id === $bot->id;
            if ($locked->archived_at !== null || (! $own && $kind !== 'comment')) {
                return null;
            }
            // a bot switched off still gets the run: it waits with `agent_off` (spec Agenten 4.2)
            if (AgentFlow::refusal($bot, $locked->project, steps: $kind !== 'comment', off: false) !== null) {
                return null;
            }

            if ($kind === 'assigned' && ($epic = self::epic($actor, $locked, $bot, $context)) !== false) {
                return $epic;
            }

            $runs = AgentRun::query()->lockForUpdate()->where('work_item_id', $locked->id)->where('bot_id', $bot->id)->where('type', RunType::Work->value)
                ->whereIn('status', [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value])->orderBy('id')->get();
            $thread = self::strand($actor, $locked, $bot, $kind, $by);
            if ($thread === false) {
                return null;
            }

            // a person who gives the strand back or moves it to Todo: what people wrote since its last run (spec 7.2)
            if ($thread !== null && $by === 'person' && $kind === 'assigned' && ! $thread->wasRecentlyCreated) {
                $context += ['source' => 'comments', 'findings' => AgentFlow::commentsSince($thread, $locked)];
            }

            $waiting = $runs->first(fn (AgentRun $run) => $run->status->pending());
            if ($waiting !== null) {
                // a run that waits at a strand keeps it (a child of an epic by rule A runs at the strand of the epic)
                return self::join($waiting, $thread ?? $waiting->thread, $cause, $context);
            }
            // while a run of the bot works at the ticket the cause waits for its end: at the strand, or, without one, at the
            // light run itself (spec Agenten 4.2); one being canceled goes, the cause gets a run of its own
            $running = $runs->first(fn (AgentRun $run) => $run->status === RunStatus::Running && in_array($run->thread_id, [null, $thread?->id], true));
            if ($running !== null) {
                self::remember($thread ?? $running, ['cause' => $cause, 'context' => $context, 'by' => $by]);

                return null;
            }

            return self::enqueue($actor, $locked, $bot, $thread, $cause, $context, $by);
        }, 3);
    }

    /**
     * A cause that waits for the end of the run that works: in `pending_causes` of the strand, else in the context of the
     * light run (HandleRunResult wakes with it). The same cause waits once.
     *
     * @param  array{cause: array<string, mixed>, context: array<string, mixed>, by: string}  $entry
     */
    private static function remember(AgentThread|AgentRun $holder, array $entry): void
    {
        $pending = $holder instanceof AgentThread ? ($holder->pending_causes ?? []) : ($holder->context['pending_causes'] ?? []);
        if (in_array($entry, $pending, true)) {
            return;
        }
        $holder instanceof AgentThread
            ? $holder->forceFill(['pending_causes' => [...$pending, $entry]])->save()
            : $holder->forceFill(['context' => [...($holder->context ?? []), 'pending_causes' => [...$pending, $entry]]])->save();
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
     * merge GitHub refused, the guard lifted; the findings stand in the prompt besides the ticket (spec Agenten 9.4).
     */
    public static function pullRequest(Actor $actor, AgentThread $thread, string $reason, ?string $findings, ?string $head = null): ?AgentRun
    {
        return self::atStrand($actor, $thread, ['kind' => 'pull_request', 'reason' => $reason, 'pr_number' => $thread->pr_number, 'head_sha' => $head],
            array_filter(['head_sha' => $head, 'source' => $reason, 'findings' => $findings], fn ($value) => $value !== null));
    }

    /**
     * The strand the run takes (locked, after the runs), null for none, false when nothing may wake: a held strand and no
     * person, an assignment that cannot begin yet (Backlog, a blocker), a strand that ended.
     */
    private static function strand(Actor $actor, WorkItem $item, User $bot, string $kind, string $by): AgentThread|false|null
    {
        $thread = $previous = AgentFlow::threadAt($item->id);
        $own = $item->assignee_id === $bot->id;
        if ($thread !== null && $thread->bot_id !== $bot->id && $own) {
            PauseThread::run($actor, $thread, 'left'); // the item went to this bot: the strand of the other one holds
            $thread = null;
        }
        $begins = AgentFlow::readyToBegin($item) && AgentFlow::blockers($item) === [];

        if ($thread !== null && $thread->bot_id === $bot->id && $own) {
            [, $thread] = AgentFlow::lockStrand($thread);
            $person = $by === 'person';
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
        $working = ! in_array($kind, ['pull_request', 'unfinished'], true) && in_array($item->state_id, self::steps($item, AgentStep::Working, AgentStep::Review, AgentStep::Blocked), true);
        if ($own && ($kind === 'assigned' ? $begins : $working)) {
            return self::open($item, $bot, AgentFlow::repositoryOf($item->project_id), $by, previous: $previous);
        }

        return $kind === 'comment' ? null : false; // only a question runs without a strand
    }

    /**
     * A new strand of the bot at the item from the base of the project. Woken by an agent at an item a strand worked on
     * before, it keeps the brake where that one stood (spec Agenten 4.4).
     */
    private static function open(WorkItem $item, User $bot, ?ProjectRepository $repo, string $by, bool $perChild = false, ?AgentThread $previous = null): AgentThread
    {
        $before = $by === 'agent' ? $previous ?? AgentThread::query()->where('work_item_id', $item->id)->orderByDesc('updated_at')->orderByDesc('id')->first() : null;

        return AgentThread::query()->create([
            'bot_id' => $bot->id, 'project_id' => $item->project_id, 'work_item_id' => $item->id, 'status' => AgentThread::OPEN,
            'repository_github_id' => $repo?->repository->github_id, 'base_branch' => $repo?->base_branch,
            'branch' => AgentThread::freshBranchFor($item), 'corrections' => $before->corrections ?? 0, 'conflicts' => 0, 'per_child' => $perChild,
        ]);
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
        $light = $thread === null;
        $merged = array_diff_key($context, array_flip(EnqueueRun::COLUMNS)) + $mine;
        if (! $light && ! array_key_exists('start_head', $merged)) {
            $merged['start_head'] = $thread->head_sha;
        }

        $waiting->forceFill(['thread_id' => $thread?->id, 'light' => $light, 'context' => $merged,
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
    private static function enqueue(Actor $actor, WorkItem $item, User $bot, ?AgentThread $thread, array $cause, array $context, string $by): ?AgentRun
    {
        $reason = $cause['kind'] === 'pull_request' ? (string) $cause['reason'] : null;
        // findings that waited at the strand for a run that pushed nothing were never worked on: no second look at the head
        $head = ($context['kept'] ?? false) === true ? null : ($cause['head_sha'] ?? null);
        $counts = $thread !== null && ($reason !== null || ($by === 'agent' && AgentRun::query()->where('work_item_id', $item->id)->whereNotNull('thread_id')->exists()));

        if ($thread !== null && $reason !== null && ! self::fresh($thread, $item, $reason, $head)) {
            return null;
        }

        if ($counts) {
            $settings = AgentProjectSettings::of($thread->project_id);
            if (! Brakes::allows($reason ?? 'comments', $thread->corrections, $thread->conflicts, $settings->max_corrections, $settings->max_conflicts)) {
                $findings = is_string($context['findings'] ?? null) ? "\n\n".$context['findings'] : '';
                PauseThread::run($actor, $thread, 'person', __('agents.comment.brake', [], AgentFlow::locale()).$findings);

                return null;
            }
        }

        // the refusal above read the agent configuration EnqueueRun needs: it refuses nothing here
        $run = EnqueueRun::run($actor, $bot, $item->project, $item, RunType::Work->value, $thread, $context, [$cause], $thread === null);

        if ($counts) {
            // a conflict (a push follows) stops the reviews of the PR; every round ends what a review decided before (A606)
            if ($reason === 'conflict') {
                foreach (AgentFlow::openRuns($thread, RunType::Review) as $review) {
                    CancelRun::stop($actor, $review);
                }
            }
            $field = $reason === 'conflict' ? 'conflicts' : 'corrections';
            $thread->forceFill([$field => $thread->{$field} + 1, 'merge_sha' => null, 'review_sha' => null, 'review_verdict' => null])->save();
        }

        return $run;
    }

    /**
     * Whether a `pull_request` cause is new: a conflict only while the item stands on `review` with the bot (Agenten 7.1),
     * and each source once per head commit (a round a move back to `review` superseded counts no more, recheck).
     */
    private static function fresh(AgentThread $thread, WorkItem $item, string $reason, ?string $head): bool
    {
        if ($reason === 'conflict' && ! AgentFlow::onReview($thread, $item)) {
            return false;
        }
        if ($head === null) {
            return true;
        }
        $sources = $reason === 'conflict' ? ['conflict'] : self::SOURCES;

        return ! AgentRun::query()->where('thread_id', $thread->id)->wokeBy('pull_request', ...$sources)->where('head_sha', $head)
            ->whereNot('status', RunStatus::Canceled->value)->get()->contains(fn (AgentRun $run) => ! ($run->context['superseded'] ?? false));
    }

    /**
     * The states of steps of the workflow of an item.
     *
     * @return list<string>
     */
    private static function steps(WorkItem $item, AgentStep ...$steps): array
    {
        $workflow = Workflow::query()->find($item->project->workflow_id);

        return $workflow === null ? [] : array_values(array_filter(array_map(fn (AgentStep $step) => $workflow->agentState($step), $steps)));
    }

    /**
     * An assignment of an epic or of a child of one, as before Agenten 8 (WEBU-121 replaces it): false when the item is
     * neither, so the door goes on.
     * - an epic with children in a project with a repo (WEBU-71): a strand at the epic for its branch and PR, and for its
     *   first open child a strand of the child into the branch of the epic; an epic strand of before goes on with its
     *   next child (another bot takes it);
     * - a child of an epic in a project with a repo: a strand of its own into the branch of the epic (the epic strand is
     *   made first); a strand it had on the base of the project ends;
     * - a child of an epic the bot works through by rule A: it joins the strand of the epic;
     * - an epic without a repo: a strand at the epic, a task for its first open child.
     *
     * @param  array<string, mixed>  $context
     */
    private static function epic(Actor $actor, WorkItem $item, User $bot, array $context): AgentRun|false|null
    {
        $trigger = is_string($context['trigger_event_id'] ?? null) ? $context['trigger_event_id'] : null;
        $thread = AgentFlow::threadAt($item->id);
        $repo = AgentFlow::repositoryOf($item->project_id);
        $parent = $item->parent_id === null || $item->type->is_epic ? null : WorkItem::query()->find($item->parent_id);
        $epic = $parent === null ? null : AgentFlow::threadAt($parent->id);
        // the branch of the epic takes its children (WEBU-71), not a strand of before at a rule A epic
        $onEpicBranch = $parent !== null && $repo !== null && ($epic === null || $epic->per_child);
        $hasChildren = $item->type->is_epic && WorkItem::query()->where('parent_id', $item->id)->exists();

        if ($thread !== null && $onEpicBranch && $thread->parent_thread_id === null) {
            self::retire($actor, $thread);
            $thread = null;
        }

        if ($thread !== null && $thread->per_child && $thread->ready_requested_at === null) {
            [, $thread] = AgentFlow::lockStrand($thread);
            $thread->forceFill(['bot_id' => $bot->id, 'status' => AgentThread::OPEN, 'pause_reason' => null])->save();

            return self::nextOfEpic($actor, $thread, $item, $bot, $trigger);
        }

        $ruleA = $epic !== null && ! $onEpicBranch && $epic->bot_id === $bot->id && $epic->status === AgentThread::OPEN;
        if ($thread !== null || ! ($onEpicBranch || $hasChildren || $ruleA)) {
            return false;
        }
        if (! AgentFlow::readyToBegin($item) || AgentFlow::blockers($item) !== []) {
            return null; // it waits for Todo (A772) and for its blockers (WEBU-51)
        }

        if ($onEpicBranch) {
            return self::childStrand($actor, self::epicStrand($bot, $parent, $repo), $item, $bot, $trigger);
        }
        if ($ruleA) {
            [$runs] = AgentFlow::lockStrand($epic);

            return $runs->isEmpty() ? self::task($actor, $bot, $epic, $item, $trigger) : null;
        }

        $thread = self::open($item, $bot, $repo, 'person', $repo !== null);
        if ($thread->per_child) {
            return self::nextOfEpic($actor, $thread, $item, $bot, $trigger);
        }
        $first = self::nextChild($thread, $item, $bot);

        return $first === null ? null : self::task($actor, $bot, $thread, $first, $trigger);
    }

    /**
     * The next child of an epic the agent works on (rule A): open (not Completed or Canceled), not archived, nobody's or
     * the bot's, neither done in this strand nor with a task of it that waits or runs; in order of rank.
     */
    public static function nextChild(AgentThread $thread, WorkItem $epic, User $bot): ?WorkItem
    {
        return self::candidates($thread, $epic, $bot)
            ->when(self::readyStates($epic) !== null, fn ($query) => $query->whereIn('state_id', self::readyStates($epic)))
            ->orderBy('rank')->orderBy('id')->first();
    }

    /** Whether open children wait for Todo: the epic is not ready while some do (A772). */
    public static function waitsForReady(AgentThread $thread, WorkItem $epic, User $bot): bool
    {
        $ready = self::readyStates($epic);

        // only children still in Backlog or Unstarted wait for Todo; a child that is started or failed is not waited for
        return $ready !== null && self::candidates($thread, $epic, $bot)
            ->whereNotIn('state_id', $ready)
            ->whereHas('state', fn ($query) => $query->whereIn('category', [StateCategory::Backlog->value, StateCategory::Unstarted->value]))
            ->exists();
    }

    /** @return Builder<WorkItem> */
    private static function candidates(AgentThread $thread, WorkItem $epic, User $bot)
    {
        return self::openChildren(WorkItem::query()->where('parent_id', $epic->id)->whereNull('archived_at'))
            ->where(fn ($query) => $query->whereNull('assignee_id')->orWhere('assignee_id', $bot->id))
            ->whereNotExists(fn ($done) => $done->selectRaw('1')->from('agent_runs')->where('agent_runs.thread_id', $thread->id)
                ->whereColumn('agent_runs.work_item_id', 'work_items.id')->whereJsonContains('agent_runs.causes', ['kind' => 'assigned'])
                ->whereIn('agent_runs.status', [RunStatus::Succeeded->value, RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value]));
    }

    /**
     * The states a child of the epic may begin from (`ready`), null without the step `ready`.
     *
     * @return list<string>|null
     */
    private static function readyStates(WorkItem $epic): ?array
    {
        $steps = Workflow::query()->find($epic->project->workflow_id)?->agentStates();

        return $steps === null || $steps['ready'] === null ? null : [$steps['ready']];
    }

    /**
     * The next child of an epic on its own branch (WEBU-71): none while a child strand of it is open (one child at a
     * time), else the first open child (in order of rank) that nobody or the bot has, is not blocked, may begin and
     * has no strand: a strand of its own into the branch of the epic, and its task.
     */
    public static function nextOfEpic(Actor $actor, AgentThread $epicThread, WorkItem $epic, User $bot, ?string $triggerId): ?AgentRun
    {
        if (AgentThread::query()->where('parent_thread_id', $epicThread->id)->where('status', AgentThread::OPEN)->exists()) {
            return null;
        }

        $child = self::nextCandidate($epic, $bot);

        return $child === null ? null : self::childStrand($actor, $epicThread, ItemLock::take($child), $bot, $triggerId);
    }

    /** The child of an epic on its own branch that would begin next (nextOfEpic), read without a lock. */
    public static function nextCandidate(WorkItem $epic, User $bot): ?WorkItem
    {
        return self::childCandidates($epic, $bot)
            ->when(self::readyStates($epic) !== null, fn ($query) => $query->whereIn('state_id', self::readyStates($epic)))
            ->orderBy('rank')->orderBy('id')->first();
    }

    /**
     * The open children of an epic on its own branch that wait for a strand: nobody's or the bot's, not blocked, without
     * a strand that is open or paused.
     *
     * @return Builder<WorkItem>
     */
    public static function childCandidates(WorkItem $epic, User $bot)
    {
        return self::openChildren(WorkItem::query()->where('parent_id', $epic->id)->whereNull('archived_at'))
            ->where(fn ($query) => $query->whereNull('assignee_id')->orWhere('assignee_id', $bot->id))
            ->whereNotExists(fn ($strand) => $strand->selectRaw('1')->from('agent_threads')->whereColumn('agent_threads.work_item_id', 'work_items.id')
                ->whereIn('agent_threads.status', [AgentThread::OPEN, AgentThread::PAUSED]));
    }

    /**
     * The strand of an epic on its own branch (WEBU-71): the open or paused one, else a new one from the base of the
     * project for the bot. The epic row is locked: two children that start at once make one.
     */
    private static function epicStrand(User $bot, WorkItem $epic, ProjectRepository $repo): AgentThread
    {
        WorkItem::query()->lockForUpdate()->findOrFail($epic->id);
        $thread = AgentFlow::threadAt($epic->id);
        if ($thread !== null) {
            return AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
        }

        return self::open($epic, $bot, $repo, 'person', true);
    }

    /** A strand of a child on a branch from the branch of its epic, its PR into it (WEBU-71), and its task. */
    private static function childStrand(Actor $actor, AgentThread $epicThread, WorkItem $child, User $bot, ?string $triggerId): ?AgentRun
    {
        $thread = AgentThread::query()->create([
            'bot_id' => $bot->id, 'project_id' => $child->project_id, 'work_item_id' => $child->id, 'status' => AgentThread::OPEN,
            'repository_github_id' => $epicThread->repository_github_id, 'base_branch' => $epicThread->branch,
            'branch' => AgentThread::freshBranchFor($child), 'corrections' => 0, 'conflicts' => 0, 'per_child' => false,
            'parent_thread_id' => $epicThread->id,
        ]);

        return self::task($actor, $bot, $thread, $child, $triggerId);
    }

    /** Ends a strand the child had of its own before WEBU-71: what of it waits or runs stops, the item stays as it is. */
    private static function retire(Actor $actor, AgentThread $thread): void
    {
        [$runs, $locked] = AgentFlow::lockStrand($thread);
        foreach ($runs as $run) {
            CancelRun::stop($actor, $run);
        }
        $locked->forceFill(['status' => AgentThread::CLOSED])->save();
    }

    /**
     * @param  Builder<WorkItem>  $query
     * @return Builder<WorkItem>
     */
    private static function openChildren(Builder $query): Builder
    {
        return $query->whereHas('state', fn ($state) => $state->whereNotIn('category', [StateCategory::Completed->value, StateCategory::Canceled->value]))
            ->whereNotExists(fn ($blocked) => $blocked->selectRaw('1')->from('work_item_relations as blocks')
                ->join('relation_types as block_types', 'block_types.id', '=', 'blocks.type_id')
                ->join('work_items as blocker', 'blocker.id', '=', 'blocks.source_id')
                ->join('workflow_states as blocker_states', 'blocker_states.id', '=', 'blocker.state_id')
                ->where('block_types.built_in', 'blocks')->whereColumn('blocks.target_id', 'work_items.id')
                ->whereNotIn('blocker_states.category', [StateCategory::Completed->value, StateCategory::Canceled->value]));
    }

    /** Queues the task of a child (or epic) at a strand of an epic. */
    public static function task(Actor $actor, User $bot, AgentThread $thread, WorkItem $item, ?string $triggerId): ?AgentRun
    {
        try {
            return EnqueueRun::run($actor, $bot, $item->project, $item, RunType::Work->value, $thread, ['trigger_event_id' => $triggerId], [['kind' => 'assigned']]);
        } catch (Problem) {
            return null;
        }
    }
}
