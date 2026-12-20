<?php

namespace App\Jobs;

use App\Actions\Releases\PublishRelease;
use App\Models\Question;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/**
 * Releases what a person approved in a question (WEBU-264, WEBU-265), after the commit of the answer, with only the IDs
 * and the tag. It waits as MergeAgentPullRequest does: while GitHub computes the release PR it comes back after
 * `PENDING_DELAY` seconds, while a CI decides after `CI_DELAY`, GitHub without an answer with the backoff. A failure, and
 * waiting still at the last attempt, is a question to the lead (PublishRelease), whose „Erneut versuchen“ starts anew;
 * so is a job that dies (`failed`). One release of a ticket at a time.
 */
final class PublishReleaseJob implements ShouldQueue
{
    use Queueable;

    public int $tries = MergeAgentPullRequest::TRIES;

    /** @var list<int> */
    public array $backoff = MergeAgentPullRequest::BACKOFF;

    public function __construct(public readonly string $questionId, public readonly string $tag) {}

    /** @return list<object> */
    public function middleware(): array
    {
        $ticket = Question::query()->whereKey($this->questionId)->value('work_item_id') ?? $this->questionId;

        // a worker that died holding the lock frees it after ten minutes, as the merge of a strand
        return [(new WithoutOverlapping("release:{$ticket}"))->releaseAfter(30)->expireAfter(600)];
    }

    /** Every attempt died or the last one threw: the lead is asked, nothing happens silently. */
    public function failed(Throwable $e): void
    {
        PublishRelease::abandon(Actor::automation(PublishRelease::REASON), $this->questionId, $this->tag, $e->getMessage());
    }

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
