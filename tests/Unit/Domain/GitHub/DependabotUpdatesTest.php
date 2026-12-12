<?php

use App\Domain\GitHub\DependabotUpdates;

/*
 * WEBU-215: werkbuch merges a Dependabot PR on its own only when its commits name patch and minor updates and nothing
 * else; Dependabot writes them as `update-type` in the YAML block of each commit message, a grouped PR lists several.
 */

$own = DependabotUpdates::mergeMessage('main', 'dependabot/npm_and_yarn/pkg-0');

$message = fn (string ...$types) => 'Bump the npm group with '.count($types)." updates\n\n---\nupdated-dependencies:\n"
    .implode('', array_map(fn (string $type, int $i) => "- dependency-name: pkg-{$i}\n  dependency-version: 2.0.0\n  dependency-type: direct:production\n  update-type: version-update:semver-{$type}\n", $types, array_keys($types)))
    ."...\n\nSigned-off-by: dependabot[bot] <support@github.com>";

it('merges patch and minor updates, alone or grouped, also next to a merge commit of the base', function () use ($message, $own) {
    expect(DependabotUpdates::refusal([$message('patch')], $own))->toBeNull()
        ->and(DependabotUpdates::refusal([$message('minor', 'patch', 'minor')], $own))->toBeNull()
        ->and(DependabotUpdates::refusal([$message('patch'), 'Merge main into dependabot/npm_and_yarn/pkg-0 [dependabot skip]'], $own))->toBeNull();
});

it('refuses a major update, also in a group, and a PR with a commit that names no or an unknown update type', function () use ($message, $own) {
    expect(DependabotUpdates::refusal([$message('major')], $own))->toBe('major')
        ->and(DependabotUpdates::refusal([$message('patch', 'major', 'minor')], $own))->toBe('major')
        ->and(DependabotUpdates::refusal(['Bump pkg from 1.0.0 to 1.0.1'], $own))->toBe('unknown')
        ->and(DependabotUpdates::refusal([], $own))->toBe('unknown')
        ->and(DependabotUpdates::refusal([$own], $own))->toBe('unknown')
        // a commit somebody pushed onto the branch of Dependabot names no update: nothing merges unseen
        ->and(DependabotUpdates::refusal([$message('patch'), 'Fix the build'], $own))->toBe('unknown')
        ->and(DependabotUpdates::refusal([$message('patch'), 'Merge main into dependabot/npm_and_yarn/pkg-0 [dependabot skip] and more'], $own))->toBe('unknown')
        ->and(DependabotUpdates::refusal([str_replace('version-update:semver-patch', 'security-update', $message('patch'))], $own))->toBe('unknown');
});

it('knows Dependabot by its login in any case', function () {
    expect(DependabotUpdates::isAuthor('dependabot[bot]'))->toBeTrue()
        ->and(DependabotUpdates::isAuthor('Dependabot[bot]'))->toBeTrue()
        ->and(DependabotUpdates::isAuthor('dependabot'))->toBeFalse()
        ->and(DependabotUpdates::isAuthor('renovate[bot]'))->toBeFalse();
});
