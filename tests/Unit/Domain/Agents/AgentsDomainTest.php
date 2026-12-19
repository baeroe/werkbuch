<?php

use App\Domain\Agents\AgentCli;
use App\Domain\Agents\Contract;
use App\Domain\Agents\Places;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;

it('knows the kinds of run with their fixed limits', function () {
    expect(array_map(fn (RunType $type) => $type->value, RunType::cases()))->toBe(RunType::ALL)->toBe(['work', 'review', 'manage'])
        ->and(RunType::VALUES)->toBe(['work', 'review'])
        ->and([RunType::Work->timeoutMinutes(false), RunType::Work->timeoutMinutes(true), RunType::Review->timeoutMinutes(true), RunType::Manage->timeoutMinutes(true)])->toBe([120, 30, 20, 15]);
});

it('knows the life of a run', function () {
    expect(array_map(fn (RunStatus $status) => $status->value, RunStatus::cases()))->toBe(RunStatus::VALUES)
        ->and(array_values(array_filter(RunStatus::VALUES, fn (string $value) => RunStatus::from($value)->pending())))->toBe(['queued', 'waiting'])
        ->and(array_values(array_filter(RunStatus::VALUES, fn (string $value) => RunStatus::from($value)->busy())))->toBe(['running', 'canceling'])
        ->and(array_values(array_filter(RunStatus::VALUES, fn (string $value) => RunStatus::from($value)->finished())))->toBe(['succeeded', 'failed', 'canceled', 'timed_out', 'lost'])
        ->and(array_values(array_filter(RunStatus::VALUES, fn (string $value) => RunStatus::from($value)->retryable())))->toBe(['failed', 'canceled', 'timed_out', 'lost']);
});

it('knows the models of each CLI from a fixed list', function () {
    expect(array_map(fn (AgentCli $cli) => $cli->value, AgentCli::cases()))->toBe(AgentCli::VALUES)
        ->and(AgentCli::Claude->knows('opus'))->toBeTrue()
        ->and(AgentCli::Claude->knows('gpt-5-codex'))->toBeFalse()
        ->and(AgentCli::Codex->knows(AgentCli::Codex->defaultModel()))->toBeTrue()
        ->and(AgentCli::Claude->knows(AgentCli::Claude->defaultModel()))->toBeTrue();
});

it('fits code runs in all and per repo, and light runs only in their own pot', function () {
    $places = new Places(total: 2, perRepo: 1, light: 2);
    $task = fn (string $repo) => ['light' => false, 'repo' => $repo];
    $review = fn (string $repo) => ['light' => true, 'repo' => $repo];

    expect($places->fits(false, 'a', []))->toBeTrue()
        ->and($places->fits(false, 'a', [$task('a')]))->toBeFalse()
        ->and($places->fits(false, 'b', [$task('a')]))->toBeTrue()
        ->and($places->fits(false, 'c', [$task('a'), $task('b')]))->toBeFalse()
        // light runs never count against code places, and code runs never against the light pot
        ->and($places->fits(false, 'b', [$task('a'), $review('b'), $review('b')]))->toBeTrue()
        ->and($places->fits(true, 'a', [$task('a'), $task('b'), $review('a')]))->toBeTrue()
        ->and($places->fits(true, 'a', [$review('a'), $review('b')]))->toBeFalse()
        ->and(Places::used([$task('a'), $task('a'), $task('b'), $review('b')]))->toBe(['total' => 3, 'per_repo' => 2, 'light' => 1])
        ->and(Places::used([]))->toBe(['total' => 0, 'per_repo' => 0, 'light' => 0]);
});

it('takes the line `Verdict:` werkbuch reads off the first line of an answer, never further down and no `Outcome:` (WEBU-99, spec Agenten 7.2)', function () {
    expect(Contract::forPeople("Verdict: changes\n\n## Important\n\nfoo"))->toBe("## Important\n\nfoo")
        ->and(Contract::forPeople("\n**Verdict:** `approve`\nGeprüft, alles gut."))->toBe('Geprüft, alles gut.')
        ->and(Contract::forPeople("Verdict: approve\n"))->toBe('')
        ->and(Contract::forPeople('Verdict: changes. Proof is thin.'))->toBe('Proof is thin.')
        ->and(Contract::forPeople("Verdict: approve\n\n    code"))->toBe('    code')
        ->and(Contract::forPeople("Fertig.\n\nVerdict: changes"))->toBe("Fertig.\n\nVerdict: changes")
        ->and(Contract::forPeople("Outcome: blocked\n\nIch brauche den Zugang."))->toBe("Outcome: blocked\n\nIch brauche den Zugang.")
        ->and(Contract::forPeople('Verdict of the check: fine'))->toBe('Verdict of the check: fine');
});
