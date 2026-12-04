<?php

namespace App\Domain\Agents;

/**
 * The kinds of run (spec Agenten 6.1): `work` (with a place to write or `light`, spec Agenten 6.3) and `review`. Why a
 * run woke says its field `causes`, whether it runs without a place to write its field `light`.
 */
enum RunType: string
{
    case Work = 'work';
    case Review = 'review';

    /** The values in the order of the spec. */
    public const VALUES = ['work', 'review'];

    /** The fixed time limit in minutes (spec Agenten 6.3): not a setting. */
    public function timeoutMinutes(bool $light): int
    {
        return match (true) {
            $this === self::Review => 20,
            $light => 30,
            default => 120,
        };
    }
}
