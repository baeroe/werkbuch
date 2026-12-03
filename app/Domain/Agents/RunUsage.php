<?php

namespace App\Domain\Agents;

/**
 * The tokens of a run (WEBU-107): `input` is all input, cache reads and writes included; `cache_read` and `cache_write`
 * are its parts from and into the prompt cache, when the CLI reports them. Codex reports the total of its thread, earlier
 * runs of a resumed session included (`usage.total` of `codex exec`): `since` subtracts those.
 */
final class RunUsage
{
    public const KEYS = ['input', 'output', 'cache_read', 'cache_write'];

    /**
     * The usage of this run alone: the total less the usage the earlier runs of the session stored, never below 0 (a run
     * stored before WEBU-107 counted the cache twice). A key the total lacks stays out.
     *
     * @param  array<string, int>  $total
     * @param  iterable<array<string, mixed>>  $earlier
     * @return array<string, int>
     */
    public static function since(array $total, iterable $earlier): array
    {
        foreach ($earlier as $usage) {
            foreach ($total as $key => $value) {
                $total[$key] = $value - (int) ($usage[$key] ?? 0);
            }
        }

        return array_map(fn (int $value): int => max(0, $value), $total);
    }
}
