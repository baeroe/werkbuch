<?php

namespace App\Domain\Releases;

/**
 * How a project releases (release tickets, spec `2026-12-03-release-tickets-design.md` 5.1): not at all for werkbuch
 * (the default), by tags that match a pattern, or by merging the base branch into a release branch.
 */
enum ReleaseMode: string
{
    case Off = 'off';
    case Tags = 'tags';
    case Branches = 'branches';

    public const VALUES = ['off', 'tags', 'branches'];
}
