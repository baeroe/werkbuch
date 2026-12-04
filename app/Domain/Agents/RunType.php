<?php

namespace App\Domain\Agents;

/**
 * The kinds of run (spec 7.1): `task`, `correction` and `conflict` change code, `review` and `comment` only read.
 * Whether a run counts in the runner's pot of light runs says its own field `light` (spec Agenten 6.3), not its kind.
 */
enum RunType: string
{
    case Task = 'task';
    case Correction = 'correction';
    case Conflict = 'conflict';
    case Review = 'review';
    case Comment = 'comment';

    /** The values in the order of the spec. */
    public const VALUES = ['task', 'correction', 'conflict', 'review', 'comment'];

    /** The fixed time limit in minutes (spec 6.4): not a setting. */
    public function timeoutMinutes(): int
    {
        return match ($this) {
            self::Task, self::Correction => 120,
            self::Conflict => 30,
            self::Review => 20,
            self::Comment => 10,
        };
    }

    /** Conflicts, corrections and reviews go before tasks and comments (spec 9). */
    public function urgent(): bool
    {
        return $this === self::Conflict || $this === self::Correction || $this === self::Review;
    }
}
