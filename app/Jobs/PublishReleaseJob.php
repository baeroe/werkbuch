<?php

namespace App\Jobs;

use App\Actions\Releases\PublishRelease;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Releases what a person approved in a question (WEBU-264, WEBU-265), after the commit of the answer, with only the IDs
 * and the tag. It waits as MergeAgentPullRequest does: while GitHub computes the release PR it comes back after
 * `PENDING_DELAY` seconds, while a CI decides after `CI_DELAY`, GitHub without an answer with the backoff. A failure, and
 * waiting still at the last attempt, is a question to the lead (PublishRelease), whose „Erneut versuchen“ starts anew.
 */
final class PublishReleaseJob implements ShouldQueue
{
    use Queueable;

    public int $tries = MergeAgentPullRequest::TRIES;

    /** @var list<int> */
    public array $backoff = MergeAgentPullRequest::BACKOFF;

    public function __construct(public readonly string $questionId, public readonly string $tag) {}

    public function handle(): void
    {
        $outcome = PublishRelease::run(Actor::automation(PublishRelease::REASON), $this->questionId, $this->tag, $this->attempts() >= $this->tries);

        if ($outcome === 'pending') {
            $this->release(MergeAgentPullRequest::PENDING_DELAY);
        } elseif ($outcome === 'ci') {
            $this->release(MergeAgentPullRequest::CI_DELAY);
        }
    }
}
