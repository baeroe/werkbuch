<?php

namespace App\Domain\Releases;

/**
 * What comes before the tag of a release in the mode `tags` (WEBU-264, spec Zu tun 9): nothing (`tag`, the default),
 * or a release PR that the approval merges first (`pull_request`, for a version in the code and upgrade notes).
 */
enum ReleasePrepare: string
{
    case Tag = 'tag';
    case PullRequest = 'pull_request';

    public const VALUES = ['tag', 'pull_request'];
}
