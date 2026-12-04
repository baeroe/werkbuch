<?php

use App\Domain\Workflow\AgentStates;

/*
 * Which states of a workflow an agent may set (spec 5.3): the states of the steps, the start state and the ticked ones.
 */

$steps = ['working' => 'st_progress', 'review' => 'st_review', 'correction' => 'st_reopened', 'merged' => 'st_done', 'ready' => 'st_todo', 'blocked' => 'st_pending'];

it('always allows the states of the steps and the start state, never the one of the correction alone', function () use ($steps) {
    expect(AgentStates::allowed($steps, 'st_backlog', []))->toBe(['st_todo', 'st_progress', 'st_review', 'st_pending', 'st_done', 'st_backlog'])
        ->and(AgentStates::allows($steps, 'st_backlog', [], 'st_reopened'))->toBeFalse()
        ->and(AgentStates::allows($steps, 'st_backlog', [], 'st_cancelled'))->toBeFalse()
        ->and(AgentStates::allows($steps, 'st_backlog', [], 'st_pending'))->toBeTrue()
        ->and(AgentStates::allows($steps, 'st_backlog', [], 'st_backlog'))->toBeTrue();
});

it('allows the ticked states on top, each once', function () use ($steps) {
    expect(AgentStates::allowed($steps, 'st_todo', ['st_cancelled', 'st_done', 'st_cancelled']))->toBe(['st_todo', 'st_progress', 'st_review', 'st_pending', 'st_done', 'st_cancelled'])
        ->and(AgentStates::allows($steps, 'st_todo', ['st_cancelled'], 'st_cancelled'))->toBeTrue();
});

it('allows only the start state and the ticked ones of a workflow without steps', function () {
    expect(AgentStates::allowed([], 'st_backlog', ['st_todo']))->toBe(['st_backlog', 'st_todo'])
        ->and(AgentStates::allowed([], null, []))->toBe([])
        ->and(AgentStates::allows([], null, [], 'st_backlog'))->toBeFalse();
});

it('reads stored ticks leniently: texts of a list, each once', function () {
    expect(AgentStates::readExtra(null))->toBe([])
        ->and(AgentStates::readExtra('st_a'))->toBe([])
        ->and(AgentStates::readExtra(['st_a', 3, 'st_b', 'st_a', null]))->toBe(['st_a', 'st_b']);
});
