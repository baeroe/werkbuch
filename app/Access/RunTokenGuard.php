<?php

namespace App\Access;

use App\Domain\Workflow\AgentStates;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Exceptions\Problem;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Project;
use App\Models\Template;
use App\Models\View;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;

/**
 * The rights of run tokens (spec Agenten 5.2, 5.3, A477, A821): an agent working through the token of its run may read,
 * create items (with a start state and an assignee), write the description and values of an item, move it within the
 * states its workflow allows agents (`checkMove`), assign it, set its parent, comment, react, upload, add and remove
 * relations, watch (bots watch nothing: the policy refuses) and write wiki pages; everything else (type, archive,
 * restore, delete, bulk edits, projects, catalogs, people, tokens, webhooks, automations, templates, views, deleting
 * pages and attachments, steering runs) is a 403 `agent_forbidden`. `Authorize` asks first for every policy (an
 * allow-list of abilities per subject); the actions whose ability allows more than a run token may do call `refuse`
 * themselves.
 */
final class RunTokenGuard
{
    /** Ability → the subjects it is allowed on for a run token (`*`: any). */
    public const ALLOWED = [
        'view' => '*',
        'viewAny' => [View::class, Template::class, Project::class, Page::class],
        'viewMembers' => [Project::class],
        'update' => [WorkItem::class, Page::class, Comment::class],
        'create' => [Comment::class, Page::class, WorkItem::class],
        'watch' => [WorkItem::class],
        'react' => [Comment::class],
        'uploadInline' => [Attachment::class],
    ];

    /** Whether the actor acts through the token of a run. */
    public static function isRunToken(Actor $actor): bool
    {
        return $actor->token?->agent_run_id !== null;
    }

    /**
     * @throws Problem 403 `agent_forbidden` through a run token
     */
    public static function refuse(Actor $actor): void
    {
        if (self::isRunToken($actor)) {
            throw Problem::forbidden(__('problem.detail.agent_forbidden'), 'agent_forbidden');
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

        $allowed = self::ALLOWED[$ability] ?? [];
        $subject = $arguments[0] ?? null;
        $class = is_object($subject) ? $subject::class : $subject;

        return $allowed === '*' || in_array($class, $allowed, true);
    }

    /**
     * The rules of a move an agent makes through the token of its run (spec 5.3); people and every other token pass.
     * Only states its workflow allows agents (409 `agent_state_not_allowed`, AgentStates), nothing closed while a PR of
     * an agent is open at the item, a draft too (409 `agent_open_pull_request`: done comes from the merge), and an epic
     * goes to the step `review` or to a completed state only without open children (409 `agent_open_children`).
     *
     * @param  Workflow  $workflow  the workflow of the item, with its states
     *
     * @throws Problem
     */
    public static function checkMove(Actor $actor, WorkItem $item, Workflow $workflow, WorkflowState $to): void
    {
        if (! self::isRunToken($actor)) {
            return;
        }

        $allowed = AgentStates::allowed($workflow->agentStates(), $workflow->initial_state_id, $workflow->agentExtraStates());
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
}
