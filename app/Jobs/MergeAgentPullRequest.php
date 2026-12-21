<?php

namespace App\Jobs;

use App\Actions\Agents\AdvanceMergeQueue;
use App\Actions\Agents\GiveUpOnThread;
use App\Actions\Agents\MergeThread;
use App\Models\AgentThread;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Merges the PR of a strand at the head commit werkbuch decided on (spec 7.2, ApproveAndMerge), with only the IDs. While
 * GitHub still computes whether the PR merges it comes back after `PENDING_DELAY` seconds, while GitHub still runs or has
 * red a CI werkbuch has green after `CI_DELAY` (WEBU-184, WEBU-190); GitHub without an answer is tried again with the backoff; after the
 * last attempt werkbuch gives up on that head (GiveUpOnThread, for the CI with its own comment). Every attempt that does
 * not merge is logged with its reason. One merge of a strand at a time. An attempt after which the strand is no longer at
 * the turn of its merge queue (merged, held, a conflict, given up) lets the next one come (AdvanceMergeQueue, WEBU-225).
 */
final class MergeAgentPullRequest implements ShouldQueue
{
    use Queueable;

    public const PENDING_DELAY = 15;

    public const CI_DELAY = 300;

    public const TRIES = 10;

    /** @var list<int> */
    public const BACKOFF = [30, 120, 300, 900];

    public int $tries = self::TRIES;

    /** @var list<int> */
    public array $backoff = self::BACKOFF;

    public function __construct(public readonly string $threadId, public readonly string $sha) {}

    /** @return list<object> */
    public function middleware(): array
    {
        // a worker that died holding the lock frees it after ten minutes
        return [(new WithoutOverlapping("agent-merge:{$this->threadId}"))->releaseAfter(30)->expireAfter(600)];
    }

    /** Every attempt failed: the decision goes and the strand holds for a person with a comment (A601, spec Agenten 7.3). */
    public function failed(): void
    {
        $actor = Actor::system(User::defaultBot(), 'agents');
        GiveUpOnThread::run($actor, $this->threadId, 'merge', $this->sha);
        $this->advance($actor);
    }

    public function handle(): void
    {
        $actor = Actor::system(User::defaultBot(), 'agents');
        $outcome = MergeThread::run($actor, $this->threadId, $this->sha);
        if ($outcome !== 'merged') {
            Log::info("Strand {$this->threadId}: no merge at {$this->sha} ({$outcome}).");
        }

        if ($outcome === 'pending') {
            $this->release(self::PENDING_DELAY);
        } elseif (in_array($outcome, ['ci_pending', 'ci_failure', 'ci_cancelled'], true) && $this->attempts() < $this->tries) {
            $this->release(self::CI_DELAY);
        } elseif (in_array($outcome, ['ci_pending', 'ci_failure', 'ci_cancelled'], true)) {
            GiveUpOnThread::run($actor, $this->threadId, $outcome === 'ci_pending' ? 'ci' : $outcome, $this->sha);
            $this->advance($actor);
        } elseif (! in_array($outcome, ['updated', 'queued', 'guarded'], true)) {
            $this->advance($actor);
        }
    }

    /** The strand is no longer at the turn of its merge queue: the next one comes (WEBU-225). */
    private function advance(Actor $actor): void
    {
        $thread = AgentThread::query()->find($this->threadId);
        if ($thread !== null) {
            AdvanceMergeQueue::run($actor, $thread);
        }
    }
}
