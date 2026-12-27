<?php

namespace App\Domain\GitHub;

/**
 * What an installation token of a run may do in its one repo (spec 11.3, A511): a run that changes code pushes, opens
 * and updates its PR, reads checks and the logs of CI (`actions: read`, ticket WEBU-24); a review or an answer to a
 * comment only reads, hard (an overpowered agent cannot push or comment). `metadata: read` comes with every token.
 * A code run may change workflow files (`workflows: write`, WEBU-142) only when the owner accepted that permission for the
 * installation: GitHub refuses a token that asks for more than the installation has, and every claim would fail. Merges,
 * reviews, comments at the PR and status checks werkbuch makes with tokens of its own (`OWN`; the merge adds `WORKFLOWS`
 * under the same condition, GitHub refuses to merge a PR that changes workflow files without it).
 */
final class RepoPermissions
{
    /** What werkbuch's own short-lived tokens may (merge, review, comment, read checks and logs). */
    public const OWN = ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'actions' => 'read', 'statuses' => 'read', 'metadata' => 'read'];

    /** What a token may that only reads code: the repos of a round of the manager and the other repos a run may read (WEBU-301). */
    public const READ = ['contents' => 'read', 'metadata' => 'read'];

    /** What a token adds to change workflow files, only with an installation that has it. */
    public const WORKFLOWS = ['workflows' => 'write'];

    /** The levels of a permission at GitHub, the higher grants the lower. */
    private const LEVELS = ['read' => 1, 'write' => 2, 'admin' => 3];

    /**
     * The permissions of `$wanted` an installation has not accepted (none, or a lower level), in the order of `$wanted`.
     *
     * @param  array<string, string>  $wanted
     * @param  array<string, string>  $granted
     * @return array<string, string>
     */
    public static function missing(array $wanted, array $granted): array
    {
        return array_filter($wanted, fn (string $level, string $name) => (self::LEVELS[$granted[$name] ?? ''] ?? 0) < (self::LEVELS[$level] ?? 0), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  bool  $light  whether the run has no place to write (`agent_runs.light`): it only reads
     * @param  bool  $workflows  whether the installation has `workflows: write`
     * @return array<string, string>
     */
    public static function forRun(bool $light, bool $workflows = false): array
    {
        return $light
            ? ['contents' => 'read', 'pull_requests' => 'read', 'metadata' => 'read']
            : ['contents' => 'write', 'pull_requests' => 'write', 'checks' => 'read', 'actions' => 'read', 'metadata' => 'read', ...($workflows ? self::WORKFLOWS : [])];
    }
}
