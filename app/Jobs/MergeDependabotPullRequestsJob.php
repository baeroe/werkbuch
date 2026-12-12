<?php

namespace App\Jobs;

use App\Actions\Links\MergeDependabotPullRequests;
use App\Actions\Links\SyncPullRequest;
use App\Support\Actor;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Merges the Dependabot PRs of a repo whose turn it is (WEBU-215), after the CI of one of them or the close of one: one
 * run per repo at a time (WithoutOverlapping, a second waits) and at most one more waiting. While GitHub still computes
 * whether the PR merges it comes back after `PENDING_DELAY` seconds; GitHub without an answer is tried again with the
 * backoff. Every run that merges nothing is logged with its reason.
 */
final class MergeDependabotPullRequestsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const PENDING_DELAY = 15;

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly int $repositoryGithubId) {}

    /** Waiting behind another run of the repo counts as an attempt: a time, not a number, ends the retries. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function uniqueId(): string
    {
        return (string) $this->repositoryGithubId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("dependabot:{$this->repositoryGithubId}"))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(): void
    {
        $outcome = MergeDependabotPullRequests::run(Actor::automation(SyncPullRequest::REASON), $this->repositoryGithubId);
        if ($outcome !== 'idle') {
            Log::info("Dependabot PRs of repo {$this->repositoryGithubId}: {$outcome}.");
        }
        if ($outcome === 'pending') {
            $this->release(self::PENDING_DELAY);
        }
    }
}
