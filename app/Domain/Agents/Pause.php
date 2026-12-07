<?php

namespace App\Domain\Agents;

/**
 * How the item goes with a strand that holds for a person (PauseThread): `Person` to the responsible person of the bot,
 * `Stopped` on „Pending“ with the agent, `Left` as a person set it.
 */
enum Pause: string
{
    case Person = 'person';
    case Stopped = 'stopped';
    case Left = 'left';
}
