<?php

namespace App\Jobs;

use App\Actions\Releases\SyncReleaseTickets;
use App\Support\Actor;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Brings the release tickets of a project in line with GitHub (A816) after a push that counts and after the setting was
 * saved: one at a time per project (WithoutOverlapping, a second waits), quiet, as the default bot with the reason
 * `release`. GitHub refusing or not answering throws: the job tries again with the backoff, the error stays on the repo.
 */
final class SyncReleaseTicketsJob implements ShouldQueue
{
    use Queueable;

    /** Waiting behind another sync of the project counts as an attempt: a time, not a number, ends the retries. */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    /** @var list<int> */
    public array $backoff = [30, 120, 300, 900];

    public function __construct(public readonly string $projectId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->projectId))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(): void
    {
        SyncReleaseTickets::run(Actor::automation(SyncReleaseTickets::REASON)->quietly(), $this->projectId);
    }
}
