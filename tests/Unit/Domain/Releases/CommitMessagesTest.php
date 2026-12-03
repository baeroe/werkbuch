<?php

use App\Domain\Releases\CommitMessages;

it('reads the PR of a squash merge and of a merge commit, nothing else', function (string $message, ?int $number) {
    expect(CommitMessages::pullNumber($message))->toBe($number);
})->with([
    'squash' => ["feat: Aufträge ohne Code (#141)\n\nWEBU-94", 141],
    'merge commit' => ["Merge pull request #9 from feldwerk/feature\n\nLogin", 9],
    'number in the body only' => ["fix: login\n\nsee (#12)", null],
    'not at the end' => ['fix (#12): login', null],
    'none' => ['chore: tidy up', null],
    'empty' => ['', null],
]);
