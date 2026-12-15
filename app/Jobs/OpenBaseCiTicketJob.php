<?php

namespace App\Jobs;

use App\Actions\Agents\OpenBaseCiTicket;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks at the CI of a commit of the base branch after a check suite of it completed (WEBU-221): red becomes a ticket
 * (OpenBaseCiTicket). One waiting per commit; a suite that completes while one runs queues the next look.
 */
final class OpenBaseCiTicketJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 300];

    public function __construct(public readonly int $repositoryGithubId, public readonly string $sha) {}

    public function uniqueId(): string
    {
        return "{$this->repositoryGithubId}:{$this->sha}";
    }

    public function handle(): void
    {
        OpenBaseCiTicket::run(Actor::system(User::defaultBot(), 'agents'), $this->repositoryGithubId, $this->sha);
    }
}
