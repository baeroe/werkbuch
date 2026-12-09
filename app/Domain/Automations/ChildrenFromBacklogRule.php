<?php

namespace App\Domain\Automations;

use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\TransitionGraph;

/**
 * "Kinder mit dem Epic aus dem Backlog holen" (WEBU-199): an epic that leaves the backlog for an open state takes its
 * children from the backlog to Todo.
 */
final class ChildrenFromBacklogRule
{
    /** Whether a move of the epic takes its children along: from the backlog to Unstarted or Started. */
    public static function applies(StateCategory $from, StateCategory $to): bool
    {
        return $from === StateCategory::Backlog && ($to === StateCategory::Unstarted || $to === StateCategory::Started);
    }

    /** The first unstarted state in the order of the workflow that a child in the backlog may move to, or null. */
    public static function target(TransitionGraph $graph, string $fromId): ?string
    {
        foreach ($graph->allowedTargets($fromId) as $state) {
            if ($state->category === StateCategory::Unstarted) {
                return $state->id;
            }
        }

        return null;
    }
}
