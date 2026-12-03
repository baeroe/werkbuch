<?php

use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\TagPatterns;

it('knows the modes of release tickets', function () {
    expect(array_map(fn (ReleaseMode $mode) => $mode->value, ReleaseMode::cases()))->toBe(ReleaseMode::VALUES);
});

it('takes patterns with a placeholder and refuses the rest', function () {
    foreach ([...TagPatterns::DEFAULT, 'v{year}.{month}.{day}', 'v{year}.{month}.{day}.{n}', 'release-{n}', '{major}', 'app/v{major}.{minor}'] as $pattern) {
        expect(TagPatterns::valid($pattern))->toBeTrue($pattern);
    }
    foreach (['', 'v1.0.0', 'v{version}', 'v{major}.{x}', 'v{major}}', '{{major}', 'v {major}', "v{major}\n", 'v{major}~', 'v{major}:', 'v{major}*', 'v{major}\\', '{major}'.str_repeat('a', 94)] as $pattern) {
        expect(TagPatterns::valid($pattern))->toBeFalse($pattern);
    }
    expect(TagPatterns::valid('{major}'.str_repeat('a', 93)))->toBeTrue();
});

it('reads the version of a tag from the first placeholder of its pattern on', function () {
    expect(TagPatterns::version('v{major}.{minor}.{patch}', 'v0.5.0'))->toBe('0.5.0')
        ->and(TagPatterns::version('v{major}.{minor}.{patch}-rc.{n}', 'v0.5.0-rc.1'))->toBe('0.5.0-rc.1')
        ->and(TagPatterns::version('v{year}.{month}.{day}', 'v2026.12.01'))->toBe('2026.12.01')
        // a tag counts only as a whole, `{year}` takes four digits, the dot is no wildcard
        ->and(TagPatterns::version('v{major}.{minor}.{patch}', 'v0.5.0-rc.1'))->toBeNull()
        ->and(TagPatterns::version('v{major}.{minor}.{patch}', 'xv0.5.0'))->toBeNull()
        ->and(TagPatterns::version('v{major}.{minor}.{patch}', 'v0x5x0'))->toBeNull()
        ->and(TagPatterns::version('v{year}.{month}', 'v26.12'))->toBeNull()
        ->and(TagPatterns::version('v{major}', 'va'))->toBeNull();
});

it('finds the highest tag: a pre-release before its release, a date before its next number', function () {
    expect(TagPatterns::highest(TagPatterns::DEFAULT, ['v0.4.2', 'v0.5.0-rc.1', 'v0.5.0', 'v0.4.10']))->toBe('v0.5.0')
        ->and(TagPatterns::highest(TagPatterns::DEFAULT, ['v0.4.2', 'v0.5.0-rc.2', 'v0.5.0-rc.10', 'v0.4.10']))->toBe('v0.5.0-rc.10')
        ->and(TagPatterns::highest(['v{year}.{month}.{day}', 'v{year}.{month}.{day}.{n}'], ['v2026.12.01.2', 'v2026.12.01', 'v2026.11.30.9']))->toBe('v2026.12.01.2')
        ->and(TagPatterns::highest(['v{year}.{month}.{day}', 'v{year}.{month}.{day}.{n}'], ['v2026.12.01', 'v2026.11.30.9']))->toBe('v2026.12.01');
});

it('counts no tag without a matching pattern and breaks a tie by name', function () {
    // without the rc pattern the rc does not count
    expect(TagPatterns::highest(['v{major}.{minor}.{patch}'], ['v0.4.0', 'v0.5.0-rc.1', 'latest', 'v9']))->toBe('v0.4.0')
        ->and(TagPatterns::highest(TagPatterns::DEFAULT, ['latest', 'nightly']))->toBeNull()
        ->and(TagPatterns::highest(TagPatterns::DEFAULT, []))->toBeNull()
        ->and(TagPatterns::highest(['v{major}.{minor}.{patch}', '{major}.{minor}.{patch}'], ['v1.0.0', '1.0.0']))->toBe('v1.0.0')
        ->and(TagPatterns::highest(['v{major}.{minor}.{patch}', '{major}.{minor}.{patch}'], ['1.0.0', 'v1.0.0']))->toBe('v1.0.0');
});
