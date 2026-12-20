<?php

namespace App\Jobs;

use App\Actions\Releases\PublishRelease;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Tags the release a person approved in a question (WEBU-264), after the commit of the answer, with only the IDs and the
 * tag. One attempt: a failure is a question to the lead (PublishRelease), whose „Erneut versuchen“ is the next attempt.
 */
final class PublishReleaseJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $questionId, public readonly string $tag) {}

    public function handle(): void
    {
        PublishRelease::run(Actor::automation(PublishRelease::REASON), $this->questionId, $this->tag);
    }
}
