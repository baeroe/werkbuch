<?php

namespace App\Access;

use App\Actions\Agents\PauseThread;
use App\Domain\Agents\Hold;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStates;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Project;
use App\Models\Question;
use App\Models\Template;
use App\Models\User;
use App\Models\View;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\ManagerRounds;

/**
 * The rights of run tokens (spec Agenten 5.2, 5.3, A477, A823): an agent working through the token of its run may read,
 * create items (with a start state and an assignee), write the description and values of an item, move it within the
 * states its workflow allows agents (`checkMove`), assign it, set its parent, comment, react, upload, ask and withdraw questions, add and remove
 * relations, watch (bots watch nothing: the policy refuses), write wiki pages, read the skills of the project of its
 * run (ListSkills and ListSkillProposals list the catalog and the proposals without text themselves, WEBU-310)
 * and start failed CI jobs of its own branch again; everything else (type, archive, restore, delete, bulk edits, projects, catalogs, people, tokens, webhooks,
 * automations, templates, views, deleting pages and attachments, steering runs) is a 403 `agent_forbidden`. `Authorize` asks first for every policy (an
 * allow-list of abilities per subject); the actions whose ability allows more than a run token may do call `refuse`
 * themselves. The token of a round of the manager has its own list (`MANAGE`, spec Klaus 8.3).
 */
final class RunTokenGuard
{
    /** Ability → the subjects it is allowed on for a run token (`*`: any). */
    public const ALLOWED = [
        'view' => '*',
        'viewAny' => [View::class, Template::class, Project::class, Page::class],
        'viewMembers' => [Project::class],
        'viewSkills' => [Project::class],
        'update' => [WorkItem::class, Page::class, Comment::class],
        'create' => [Comment::class, Page::class, WorkItem::class, Question::class],
        // asking and withdrawing, never answering (WEBU-244)
        'withdraw' => [Question::class],
        'watch' => [WorkItem::class],
        'react' => [Comment::class],
        'uploadInline' => [Attachment::class],
        // only a run that changes code, for the runs at the branch of its own strand (RerunFailedJobs, WEBU-238)
        'rerunCi' => [Project::class],
    ];

    /**
     * The same for the token of a round of the manager (spec Klaus 8.3, „without a question“): read, create items,
     * comment, ask and withdraw, change items only by `UpdateWorkItem::ROUND_KEYS` (assign, move but never to a closed
     * state, defer), relations, start a run again (`steer`, but never cancel) and run failed CI jobs again. No wiki,
     * no settings; merging, closing, tags and deleting stay a question to a person.
     */
    public const MANAGE = [
        'view' => '*',
        'viewAny' => [View::class, Template::class, Project::class, Page::class],
        'viewMembers' => [Project::class],
        'viewSkills' => [Project::class],
        'update' => [WorkItem::class, Comment::class],
        'create' => [Comment::class, WorkItem::class, Question::class],
        'withdraw' => [Question::class],
        'react' => [Comment::class],
        'uploadInline' => [Attachment::class],
        'steer' => [AgentRun::class],
        'rerunCi' => [Project::class],
    ];

    /** Whether the actor acts through the token of a run. */
    public static function isRunToken(Actor $actor): bool
    {
        return $actor->token?->agent_run_id !== null;
    }

    /** Whether the actor acts through the token of a round of the manager (spec Klaus 8.2). */
    public static function isRound(Actor $actor): bool
    {
        $run = $actor->token?->agent_run_id;

        return $run !== null && AgentRun::query()->whereKey($run)->value('type') === RunType::Manage;
    }

    /**
     * Whether the actor wakes agents like an agent at another ticket (spec Agenten 4.3, WEBU-187): the token of a run, or
     * the own token of a bot an org admin switched on (`wakes_agents`).
     */
    public static function wakesAgents(Actor $actor): bool
    {
        return self::isRunToken($actor) || ($actor->token !== null && $actor->user->isBot() && $actor->user->wakes_agents);
    }

    /**
     * @param  array<array-key, int|string>  $fields  the fields of the body a run token may not send, named in the detail
     *
     * @throws Problem 403 `agent_forbidden` through a run token
     */
    public static function refuse(Actor $actor, array $fields = []): void
    {
        if (self::isRunToken($actor)) {
            throw Problem::forbidden($fields === []
                ? __('problem.detail.agent_forbidden')
                : __('problem.detail.agent_forbidden_fields', ['fields' => implode(', ', array_map(fn (int|string $field) => "`{$field}`", $fields))]), 'agent_forbidden');
        }
    }

    /**
     * Whether a run token may ask the policy at all; anybody else always may.
     *
     * @param  array<array-key, mixed>  $arguments  the arguments of the policy; the first names the subject
     */
    public static function permits(Actor $actor, string $ability, array $arguments): bool
    {
        if (! self::isRunToken($actor)) {
            return true;
        }

        $allowed = (self::isRound($actor) ? self::MANAGE : self::ALLOWED)[$ability] ?? [];
        $subject = $arguments[0] ?? null;
        $class = is_object($subject) ? $subject::class : $subject;

        return $allowed === '*' || in_array($class, $allowed, true);
    }

    /**
     * The rules of a move an agent makes through the token of its run (spec 5.3); people and every other token pass.
     * Only states its workflow allows agents (409 `agent_state_not_allowed`, AgentStates), nothing closed while a PR of
     * an agent is open at the item, a draft too (409 `agent_open_pull_request`: done comes from the merge), and an epic
     * goes to the step `review` or to a completed state only without open children (409 `agent_open_children`). An item
     * whose strand holds for a person goes to `ready`, `working` or `review` only by a person (checkHeld, also for a bot
     * that wakes agents with its own token).
     *
     * @param  Workflow  $workflow  the workflow of the item, with its states
     *
     * @throws Problem
     */
    public static function checkMove(Actor $actor, WorkItem $item, Workflow $workflow, WorkflowState $to): void
    {
        if (! self::wakesAgents($actor)) {
            return;
        }

        $steps = $workflow->agentStates();
        if (in_array($to->id, [$steps['ready'], $steps['working'], $steps['review']], true)) {
            self::checkHeld($item);
        }
        if (! self::isRunToken($actor)) {
            return;
        }

        // the manager closes and cancels nothing: that is a question to a person (spec Klaus 8.3); a move may wake the agent, a nudge
        if (self::isRound($actor)) {
            if ($to->category->isClosed()) {
                self::refuse($actor);
            }
            ManagerRounds::brake($actor, [$item->id]);
        }

        $allowed = AgentStates::allowed($steps, $workflow->initial_state_id, $workflow->agentExtraStates());
        if (! in_array($to->id, $allowed, true)) {
            throw Problem::conflict('agent_state_not_allowed', [], __('problem.detail.agent_state_not_allowed', [
                'state' => $to->name, 'workflow' => $workflow->name,
                'allowed' => $workflow->states->whereIn('id', $allowed)->map(fn (WorkflowState $state) => "“{$state->name}”")->implode(', '),
            ]));
        }

        if ($to->category->isClosed()) {
            $open = WorkItemLink::query()->where('work_item_id', $item->id)->where('kind', WorkItemLink::PULL_REQUEST)
                ->where('state', WorkItemLink::OPEN)->whereNotNull('thread_id')->orderBy('number')->first();
            if ($open !== null) {
                throw Problem::conflict('agent_open_pull_request', [], __('problem.detail.agent_open_pull_request', ['key' => $item->key, 'number' => $open->number]));
            }
        }

        if ($item->type->is_epic && ($to->category === StateCategory::Completed || $to->id === $workflow->agentState(AgentStep::Review))) {
            $children = $item->children()->whereNull('closed_at')->whereNull('archived_at')->with('project')->get();
            if ($children->isNotEmpty()) {
                throw Problem::conflict('agent_open_children', [], __('problem.detail.agent_open_children', [
                    'key' => $item->key, 'state' => $to->name, 'keys' => $children->map(fn (WorkItem $child) => $child->key)->implode(', '),
                ]));
            }
        }
    }

    /**
     * Stopped means stopped (spec Agenten 4.4): an item whose strand holds for a person (`needs_person`) is 409
     * `agent_needs_person`. The caller decides for whom: an actor that wakes agents neither gives it to an agent nor
     * moves it to `ready`, `working` or `review`; only a person starts it again (RetryRun, WEBU-191). Only the round of
     * the manager that starts it again (`$restarts`: RetryRun, ResumeThread) passes, where it held for a cause the
     * manager may lift (Hold::restartable) and the item is still with the bot or its responsible person (spec Klaus 8.3).
     *
     * @throws Problem
     */
    public static function checkHeld(WorkItem $item, ?Actor $restarts = null): void
    {
        $thread = AgentThread::query()->where('work_item_id', $item->id)->orderByDesc('id')->first();
        if ($thread === null || $thread->status !== AgentThread::PAUSED || $thread->pause_reason !== PauseThread::REASON) {
            return;
        }
        if ($restarts !== null && self::isRound($restarts) && Hold::tryFrom((string) $thread->pause_cause)?->restartable() === true
            && in_array($item->assignee_id, [$thread->bot_id, User::query()->whereKey($thread->bot_id)->value('owner_id')], true)) {
            return;
        }

        throw Problem::conflict('agent_needs_person', [], __('problem.detail.agent_needs_person', ['key' => $item->key]));
    }
}
