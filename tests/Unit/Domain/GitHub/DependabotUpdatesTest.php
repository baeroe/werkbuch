<?php

use App\Domain\GitHub\DependabotUpdates;

/*
 * WEBU-215: werkbuch merges a Dependabot PR on its own only when its commits name patch and minor updates and nothing
 * else; Dependabot writes them as `update-type` in the YAML block of each commit message, a grouped PR lists several.
 */

$message = fn (string ...$types) => 'Bump the npm group with '.count($types)." updates\n\n---\nupdated-dependencies:\n"
    .implode('', array_map(fn (string $type, int $i) => "- dependency-name: pkg-{$i}\n  dependency-version: 2.0.0\n  dependency-type: direct:production\n  update-type: version-update:semver-{$type}\n", $types, array_keys($types)))
    ."...\n\nSigned-off-by: dependabot[bot] <support@github.com>";

it('merges patch and minor updates, alone or grouped, also next to a merge commit of the base', function () use ($message) {
    expect(DependabotUpdates::refusal([$message('patch')]))->toBeNull()
        ->and(DependabotUpdates::refusal([$message('minor', 'patch', 'minor')]))->toBeNull()
        ->and(DependabotUpdates::refusal([$message('patch'), 'Merge main into dependabot/npm_and_yarn/pkg-0 [dependabot skip]']))->toBeNull();
});

it('refuses a major update, also in a group, and a PR whose commits name no or an unknown update type', function () use ($message) {
    expect(DependabotUpdates::refusal([$message('major')]))->toBe('major')
        ->and(DependabotUpdates::refusal([$message('patch', 'major', 'minor')]))->toBe('major')
        ->and(DependabotUpdates::refusal(['Bump pkg from 1.0.0 to 1.0.1']))->toBe('unknown')
        ->and(DependabotUpdates::refusal([]))->toBe('unknown')
        ->and(DependabotUpdates::refusal([str_replace('version-update:semver-patch', 'security-update', $message('patch'))]))->toBe('unknown');
});

it('knows Dependabot by its login in any case', function () {
    expect(DependabotUpdates::isAuthor('dependabot[bot]'))->toBeTrue()
        ->and(DependabotUpdates::isAuthor('Dependabot[bot]'))->toBeTrue()
        ->and(DependabotUpdates::isAuthor('dependabot'))->toBeFalse()
        ->and(DependabotUpdates::isAuthor('renovate[bot]'))->toBeFalse();
});
