<?php

namespace App\Domain\Workflow;

/**
 * Which states of a workflow an agent may set (spec 5.3, WEBU-112): always the states of the steps `ready`, `working`,
 * `review`, `blocked` and `merged` and the start state, so no workflow keeps an agent from working; beyond them the
 * states a person ticked (`workflows.agent_extra_states`). The step `correction` gives no right: it goes (spec 7.1).
 * The transitions of the workflow hold on top, as for everyone; people are not bound by this.
 */
final class AgentStates
{
    /** The steps whose states an agent may always set. */
    public const ALWAYS = ['ready', 'working', 'review', 'blocked', 'merged'];

    /**
     * The states an agent may set, each once: those of the steps, the start state, then the ticked ones.
     *
     * @param  array<string, ?string>  $steps  the steps of the workflow (`AgentStep::read`)
     * @param  list<string>  $extra  the ticked states
     * @return list<string>
     */
    public static function allowed(array $steps, ?string $initial, array $extra): array
    {
        $read = AgentStep::read($steps);
        $states = [...array_map(fn (string $step) => $read[$step], self::ALWAYS), $initial, ...$extra];

        return array_values(array_unique(array_filter($states, fn (?string $state) => $state !== null)));
    }

    /**
     * Whether an agent may set the state.
     *
     * @param  array<string, ?string>  $steps
     * @param  list<string>  $extra
     */
    public static function allows(array $steps, ?string $initial, array $extra, string $state): bool
    {
        return in_array($state, self::allowed($steps, $initial, $extra), true);
    }

    /**
     * The ticked states as stored: the texts of a list, each once (anything else falls away).
     *
     * @return list<string>
     */
    public static function readExtra(mixed $stored): array
    {
        return is_array($stored) ? array_values(array_unique(array_filter($stored, 'is_string'))) : [];
    }
}
