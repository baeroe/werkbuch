<?php

use App\Domain\Agents\Protocol;
use Tests\Support\RepoFiles;

// the false runner of e2e and the Go runner name the protocol as a number of their own; e2e does not run on the pull
// requests of an epic's children, so a raised Protocol::VERSION broke it unnoticed twice (WEBU-157)
it('speaks the protocol of the server in the e2e runner and the Go runner', function (string $file, string $pattern) {
    expect(preg_match($pattern, RepoFiles::text($file), $match))->toBe(1, "{$file} names no protocol version")
        ->and((int) $match[1])->toBe(Protocol::VERSION, "{$file} speaks protocol {$match[1]}, the server ".Protocol::VERSION);
})->with([
    'e2e' => ['e2e/helpers.ts', '/^const RUNNER_PROTOCOL = (\d+);$/m'],
    'runner' => ['runner/internal/protocol/protocol.go', '/^const Version = (\d+)$/m'],
]);
