<?php

namespace App\Domain\Agents;

/** Who woke an agent (WakeAgent): a person (a template too), an agent in a run at another ticket, werkbuch itself. */
enum WokeBy: string
{
    case Person = 'person';
    case Agent = 'agent';
    case Werkbuch = 'werkbuch';
}
