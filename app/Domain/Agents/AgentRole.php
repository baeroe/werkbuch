<?php

namespace App\Domain\Agents;

/**
 * The role of an agent (spec Klaus 8.1): a developer works on tickets, the manager (at most one per organization) keeps
 * the agents going and the backlog empty; the manager always wakes agents (`users.wakes_agents`).
 */
enum AgentRole: string
{
    case Developer = 'developer';
    case Manager = 'manager';

    public const VALUES = ['developer', 'manager'];
}
