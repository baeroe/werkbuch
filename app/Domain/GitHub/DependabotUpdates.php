<?php

namespace App\Domain\GitHub;

/**
 * What a Dependabot PR updates (WEBU-215): Dependabot names every dependency of a commit in the YAML block of its message
 * with an `update-type` (`version-update:semver-major|minor|patch`; a grouped PR lists several). werkbuch merges only
 * PRs whose commits name patch and minor updates and nothing else.
 */
final class DependabotUpdates
{
    /** The GitHub account of Dependabot (logins compare without case). */
    public const AUTHOR = 'dependabot[bot]';

    /** The update types werkbuch merges on its own. */
    public const MERGEABLE = ['version-update:semver-patch', 'version-update:semver-minor'];

    public static function isAuthor(string $login): bool
    {
        return strcasecmp($login, self::AUTHOR) === 0;
    }

    /**
     * Why the PR with these commit messages is no update to merge on its own: `major` for one major update or more,
     * `unknown` when no commit names an update type or one is of a type werkbuch does not know; null to merge.
     *
     * @param  list<string>  $messages
     */
    public static function refusal(array $messages): ?string
    {
        preg_match_all('/^\s*update-type:\s*(\S+)\s*$/m', implode("\n", $messages), $found);
        $types = array_unique($found[1]);

        return match (true) {
            in_array('version-update:semver-major', $types, true) => 'major',
            $types === [] || array_diff($types, self::MERGEABLE) !== [] => 'unknown',
            default => null,
        };
    }
}
