<?php

namespace App\Domain\Releases;

/**
 * The tag patterns of release tickets (spec `2026-12-03-release-tickets-design.md` 5.1, 5.2): fixed text with at least
 * one of the placeholders `{major}`, `{minor}`, `{patch}`, `{year}`, `{month}`, `{day}`, `{n}`; each stands for digits,
 * `{year}` for four. A tag counts when it matches a pattern as a whole. Tags compare by `version_compare` from the first
 * placeholder of their pattern on, so `v0.5.0-rc.1` comes before `v0.5.0` and `v2026.12.01` before `v2026.12.01.2`;
 * equal versions (`v1.0.0` and `1.0.0` under two patterns) by their name, byte for byte (A810).
 */
final class TagPatterns
{
    public const PLACEHOLDERS = ['major', 'minor', 'patch', 'year', 'month', 'day', 'n'];

    public const DEFAULT = ['v{major}.{minor}.{patch}', 'v{major}.{minor}.{patch}-rc.{n}'];

    public const MAX = 10;

    public const LENGTH = 100;

    private const PLACEHOLDER = '/\{(major|minor|patch|year|month|day|n)\}/';

    /** Whether a pattern is one: at most 100 characters, a placeholder, no other brace, nothing git refuses in a tag. */
    public static function valid(string $pattern): bool
    {
        $text = (string) preg_replace(self::PLACEHOLDER, '', $pattern);

        return mb_strlen($pattern) <= self::LENGTH && $text !== $pattern
            && preg_match('/[{}\x00-\x20~^:?*\[\\\\\x7f]/', $text) !== 1;
    }

    /** The version of a tag under a pattern (the tag from the first placeholder on), or null when it does not match. */
    public static function version(string $pattern, string $tag): ?string
    {
        $parts = preg_split(self::PLACEHOLDER, $pattern, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $regex = '';
        foreach ($parts as $index => $part) {
            $regex .= $index % 2 === 0 ? preg_quote($part, '/') : ($part === 'year' ? '(\d{4})' : '(\d+)');
        }

        return preg_match('/^'.$regex.'$/', $tag) === 1 ? substr($tag, strlen($parts[0])) : null;
    }

    /**
     * The highest tag that matches one of the patterns, or null when none does.
     *
     * @param  list<string>  $patterns
     * @param  iterable<string>  $tags
     */
    public static function highest(array $patterns, iterable $tags): ?string
    {
        $best = null;
        $bestVersion = '';
        foreach ($tags as $tag) {
            $version = self::versionOf($patterns, $tag);
            if ($version === null) {
                continue;
            }
            $order = $best === null ? 1 : version_compare($version, $bestVersion);
            if ($order > 0 || ($order === 0 && strcmp($tag, $best) > 0)) {
                [$best, $bestVersion] = [$tag, $version];
            }
        }

        return $best;
    }

    /**
     * The version of a tag under the first pattern it matches.
     *
     * @param  list<string>  $patterns
     */
    private static function versionOf(array $patterns, string $tag): ?string
    {
        foreach ($patterns as $pattern) {
            $version = self::version($pattern, $tag);
            if ($version !== null) {
                return $version;
            }
        }

        return null;
    }
}
