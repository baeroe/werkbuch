<?php

namespace App\Domain\GitHub;

/**
 * What a Dependabot PR updates (WEBU-215): Dependabot names every dependency of a commit in the YAML block of its message
 * with an `update-type` (`version-update:semver-major|minor|patch`; a grouped PR lists several). werkbuch merges only
 * PRs whose every commit names patch and minor updates and nothing else.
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

    /** The message of werkbuch's merge of the base into the branch of a PR: Dependabot rebases over a commit with the skip mark. */
    public static function mergeMessage(string $base, string $branch): string
    {
        return "Merge {$base} into {$branch} [dependabot skip]";
    }

    /**
     * Why the PR with these commit messages is no update to merge on its own: `major` for one major update or more,
     * `unknown` when a commit names no update type (one somebody else pushed) or one werkbuch does not know; null to merge.
     * werkbuch's own merge of the base (`$own`) names none and counts not.
     *
     * @param  list<string>  $messages
     */
    public static function refusal(array $messages, string $own): ?string
    {
        $types = [];
        foreach (array_diff($messages, [$own]) as $message) {
            preg_match_all('/^\s*update-type:\s*(\S+)\s*$/m', $message, $found);
            $types = [...$types, ...($found[1] === [] ? ['none'] : $found[1])];
        }

        return match (true) {
            in_array('version-update:semver-major', $types, true) => 'major',
            $types === [] || array_diff($types, self::MERGEABLE) !== [] => 'unknown',
            default => null,
        };
    }
}
