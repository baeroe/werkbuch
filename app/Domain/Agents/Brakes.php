<?php

namespace App\Domain\Agents;

/**
 * The brakes of a strand (spec 7.2): at most so many corrections and conflicts (set per project); conflicts do not
 * count against corrections. A strand at its brake pauses.
 */
final class Brakes
{
    public const MAX = 10;

    /** How many comments of bots switched on to wake agents (`wakes_agents`) wake agents at an item without a comment of a person in between (WEBU-188). */
    public const BOT_COMMENTS = 5;

    /** How often the manager nudges one item a day (start again, resume, CI again); the next one is refused (spec Klaus 8.3). */
    public const MANAGER_NUDGES = 3;

    /** Whether one more run for the reason of its pull request (`ci`, `review` or `conflict`) may start at a strand that had so many. */
    public static function allows(string $reason, int $corrections, int $conflicts, int $maxCorrections, int $maxConflicts): bool
    {
        return $reason === 'conflict' ? $conflicts < $maxConflicts : $corrections < $maxCorrections;
    }
}
