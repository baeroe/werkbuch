<?php

namespace App\Domain\GitHub;

/**
 * A job of GitHub Actions as werkbuch answers it (WEBU-256): the fields of `GET /actions/jobs/{id}` a reader needs to
 * tell a failure of GitHub from one of the code, and the end of its log. The ID of a job is the ID of its check run.
 */
final class CiJob
{
    /** An ID at GitHub as a path names it (a job, a workflow run): digits. */
    public const ID = '^[1-9][0-9]{0,17}$';

    /** The most bytes of a log werkbuch answers: its end, from the start of a line. */
    public const LOG_TAIL = 16_000;

    /**
     * @param  array<array-key, mixed>  $job
     * @return array{id: int, name: string, workflow_name: string|null, workflow_run_id: int, run_attempt: int, head_branch: string|null, head_sha: string, status: string, conclusion: string|null, html_url: string|null, started_at: string|null, completed_at: string|null, failed_steps: list<string>}
     */
    public static function of(array $job): array
    {
        $steps = is_array($job['steps'] ?? null) ? $job['steps'] : [];
        $failed = array_values(array_filter(array_map(
            fn (mixed $step) => is_array($step) && ($step['conclusion'] ?? null) === 'failure' && is_string($step['name'] ?? null) ? $step['name'] : null,
            $steps,
        ), 'is_string'));

        return [
            'id' => self::int($job['id'] ?? null),
            'name' => self::text($job['name'] ?? null) ?? '',
            'workflow_name' => self::text($job['workflow_name'] ?? null),
            'workflow_run_id' => self::int($job['run_id'] ?? null),
            'run_attempt' => max(1, self::int($job['run_attempt'] ?? null)),
            'head_branch' => self::text($job['head_branch'] ?? null),
            'head_sha' => self::text($job['head_sha'] ?? null) ?? '',
            'status' => self::text($job['status'] ?? null) ?? 'queued',
            'conclusion' => self::text($job['conclusion'] ?? null),
            'html_url' => self::text($job['html_url'] ?? null),
            'started_at' => self::text($job['started_at'] ?? null),
            'completed_at' => self::text($job['completed_at'] ?? null),
            'failed_steps' => $failed,
        ];
    }

    /**
     * The end of a log of at most `$max` bytes. A cut log starts at a whole line: the cut stays when the byte before it
     * is a line break, else the half line before the first break goes, unless nothing would be left (a last line
     * longer than `$max` keeps its end). Bytes that are no UTF-8 become `?`.
     *
     * @return array{text: string, truncated: bool}
     */
    public static function tail(string $log, int $max = self::LOG_TAIL): array
    {
        if (strlen($log) <= $max) {
            return ['text' => mb_scrub($log, 'UTF-8'), 'truncated' => false];
        }

        $end = substr($log, -$max);
        $break = strpos($end, "\n");
        $whole = $log[strlen($log) - $max - 1] === "\n" || $break === false || $break === $max - 1;

        return ['text' => mb_scrub($whole ? $end : substr($end, $break + 1), 'UTF-8'), 'truncated' => true];
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
