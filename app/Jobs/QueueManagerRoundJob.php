<?php

namespace App\Jobs;

use App\Actions\Manager\QueueManagerRound;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Every minute (spec Klaus 8.2): the round of the manager when it is due (QueueManagerRound).
 */
final class QueueManagerRoundJob implements ShouldQueue
{
    use Queueable;

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('queue-manager-round'))->dontRelease()];
    }

    public function handle(): void
    {
        QueueManagerRound::run(Actor::system(User::defaultBot(), 'agents'));
    }
}
