<?php

namespace App\Domain\GitHub;

/**
 * The CI of a commit on the base branch as a ticket sees it (WEBU-221), apart from the CI of a PR (CiState): a workflow
 * run of GitHub Actions counts only when a push to that branch or its schedule started it (WEBU-338: a daily audit
 * finds a new advisory without a push; no tag, release, start by hand or Dependabot's own `dynamic` runs), and only the
 * newest run of each workflow; a check run of GitHub Actions only when it belongs to such a run; check runs of other
 * apps always count (their trigger is unknown). Only the newest attempt of each check counts. Red is `failure`,
 * `timed_out` or `startup_failure`; a cancelled run alone is not red.
 */
final class BaseCi
{
    /** The conclusions that make the base branch red. */
    public const RED = ['failure', 'timed_out', 'startup_failure'];

    /** The events of the workflow runs that count. */
    public const EVENTS = ['push', 'schedule'];

    /** The app of GitHub Actions, whose check runs belong to workflow runs. */
    public const ACTIONS = 'github-actions';

    /**
     * What failed at the commit, `[]` when nothing did, null while a counted check or workflow run still runs or waits.
     * A workflow run that failed without a red check run of its own (an invalid workflow file) is named itself.
     * `ended` is when GitHub says it ended (`completed_at` of a check run, `updated_at` of a workflow run), if it says.
     *
     * @param  list<array<string, mixed>>  $workflows  the workflow runs of the commit as GitHub lists them
     * @param  list<array<string, mixed>>  $checks  the check runs of the commit as GitHub lists them
     * @return list<array{name: string, conclusion: string, url: ?string, ended: ?string}>|null
     */
    public static function failed(string $branch, array $workflows, array $checks): ?array
    {
        $newest = [];
        foreach ($workflows as $run) {
            $key = $run['workflow_id'] ?? $run['name'] ?? '';
            if (in_array($run['event'] ?? null, self::EVENTS, true) && ($run['head_branch'] ?? null) === $branch && ($newest[$key]['id'] ?? -1) < ($run['id'] ?? 0)) {
                $newest[$key] = $run;
            }
        }
        $started = array_values($newest);
        $suites = array_map(fn (array $run) => $run['check_suite_id'] ?? null, $started);

        $rows = CiState::latest(array_map(fn (array $run) => [
            'kind' => 'check',
            'app' => is_array($run['app'] ?? null) && is_string($run['app']['slug'] ?? null) ? $run['app']['slug'] : null,
            'name' => is_string($run['name'] ?? null) ? $run['name'] : '',
            'id' => is_int($run['id'] ?? null) ? $run['id'] : 0,
            'suite' => is_array($run['check_suite'] ?? null) ? ($run['check_suite']['id'] ?? null) : null,
            'status' => is_string($run['status'] ?? null) ? $run['status'] : 'queued',
            'conclusion' => is_string($run['conclusion'] ?? null) ? $run['conclusion'] : null,
            'url' => is_string($run['html_url'] ?? null) ? $run['html_url'] : null,
            'ended' => is_string($run['completed_at'] ?? null) ? $run['completed_at'] : null,
        ], $checks));
        $counted = array_filter($rows, fn (array $row) => $row['app'] !== self::ACTIONS || in_array($row['suite'], $suites, true));

        // a workflow run that waits (concurrency, an environment to approve) has no check run yet
        if (array_filter($counted, fn (array $row) => $row['status'] !== 'completed') !== [] || array_filter($started, fn (array $run) => ($run['status'] ?? null) !== 'completed') !== []) {
            return null;
        }

        $red = array_values(array_filter($counted, fn (array $row) => in_array($row['conclusion'], self::RED, true)));
        $redSuites = array_column($red, 'suite');
        $runs = array_filter($started, fn (array $run) => in_array($run['conclusion'] ?? null, self::RED, true) && ! in_array($run['check_suite_id'] ?? null, $redSuites, true));

        return [
            ...array_map(fn (array $row) => ['name' => $row['name'], 'conclusion' => (string) $row['conclusion'], 'url' => $row['url'], 'ended' => $row['ended']], $red),
            ...array_values(array_map(fn (array $run) => ['name' => is_string($run['name'] ?? null) ? $run['name'] : '', 'conclusion' => (string) $run['conclusion'],
                'url' => is_string($run['html_url'] ?? null) ? $run['html_url'] : null, 'ended' => is_string($run['updated_at'] ?? null) ? $run['updated_at'] : null], $runs)),
        ];
    }
}
