<?php

namespace App\Domain\Agents;

/**
 * The kinds of run (spec Agenten 6.1): `work` (with a place to write or `light`, spec Agenten 6.3), `review` and the round
 * of the manager `manage` (spec Klaus 8.2: no project, no item, always `light`). Why a run woke says its field `causes`,
 * whether it runs without a place to write its field `light`.
 */
enum RunType: string
{
    case Work = 'work';
    case Review = 'review';
    case Manage = 'manage';

    /** The kinds with their own working rules, models and effort, in the order of the spec; a round takes those of its bot. */
    public const VALUES = ['work', 'review'];

    /** Every kind of run. */
    public const ALL = [...self::VALUES, 'manage'];

    /** The fixed time limit in minutes (spec Agenten 6.3): not a setting. */
    public function timeoutMinutes(bool $light): int
    {
        return match (true) {
            $this === self::Review => 20,
            $this === self::Manage => 15,
            $light => 30,
            default => 120,
        };
    }
}
