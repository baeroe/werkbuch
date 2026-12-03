<?php

namespace App\Domain\Releases;

/**
 * The PR a commit message names (release tickets, spec `2026-12-03-release-tickets-design.md` 5.3): `(#141)` at the end
 * of its first line (a squash or rebase merge of GitHub) or `Merge pull request #9` at its start (a merge commit).
 */
final class CommitMessages
{
    public static function pullNumber(string $message): ?int
    {
        $first = strtok($message, "\n") ?: '';
        if (preg_match('/^Merge pull request #(\d{1,9})\b/', $first, $match) === 1 || preg_match('/\(#(\d{1,9})\)\s*$/', $first, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }
}
