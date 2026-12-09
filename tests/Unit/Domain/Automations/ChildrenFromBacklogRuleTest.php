<?php

use App\Domain\Automations\ChildrenFromBacklogRule;
use App\Domain\Workflow\State;
use App\Domain\Workflow\StateCategory as C;
use App\Domain\Workflow\StateIcon;
use App\Domain\Workflow\TransitionGraph;

$graph = function (array $categories, array $transitions, bool $free = false): TransitionGraph {
    $states = [];
    foreach ($categories as $id => $category) {
        $states[] = new State($id, $id, StateIcon::Circle, $category, count($states));
    }

    return new TransitionGraph($states, $transitions, $free, array_key_first($categories));
};

it('applies only when the epic leaves the backlog for an open state', function () {
    expect(ChildrenFromBacklogRule::applies(C::Backlog, C::Unstarted))->toBeTrue()
        ->and(ChildrenFromBacklogRule::applies(C::Backlog, C::Started))->toBeTrue()
        ->and(ChildrenFromBacklogRule::applies(C::Backlog, C::Completed))->toBeFalse()
        ->and(ChildrenFromBacklogRule::applies(C::Backlog, C::Canceled))->toBeFalse()
        ->and(ChildrenFromBacklogRule::applies(C::Backlog, C::Backlog))->toBeFalse()
        ->and(ChildrenFromBacklogRule::applies(C::Unstarted, C::Started))->toBeFalse();
});

it('takes the first unstarted state the workflow allows, or none', function () use ($graph) {
    $categories = ['backlog' => C::Backlog, 'todo' => C::Unstarted, 'reopened' => C::Unstarted, 'doing' => C::Started];

    expect(ChildrenFromBacklogRule::target($graph($categories, [], true), 'backlog'))->toBe('todo')
        ->and(ChildrenFromBacklogRule::target($graph($categories, [['backlog', 'reopened'], ['backlog', 'doing']]), 'backlog'))->toBe('reopened')
        ->and(ChildrenFromBacklogRule::target($graph($categories, [['backlog', 'doing']]), 'backlog'))->toBeNull();
});
