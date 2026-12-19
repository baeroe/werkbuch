<?php

namespace App\Actions\Manager;

use App\Actions\AgentRuns\EnqueueRun;
use App\Domain\Agents\RunType;
use App\Models\AgentConfig;
use App\Models\AgentRun;
use App\Support\Actor;
use App\Support\CatalogLock;
use App\Support\ManagerRounds;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Queues the round of the manager when it is due (spec Klaus 8.2, every minute from the scheduler): there is an active
 * manager, no round waits or runs, and the last one is at least the interval of the organization old. A round has no
 * project, item or strand, runs without a place to write (`light`) and wakes with the cause `round`. Under the lock of
 * the organization, so two schedulers never queue two. Null when none is due.
 */
final class QueueManagerRound
{
    use AsAction;

    public function handle(Actor $actor): ?AgentRun
    {
        return DB::transaction(function () use ($actor): ?AgentRun {
            CatalogLock::take();
            $manager = AgentConfig::manager();
            $next = ManagerRounds::nextAt();
            if ($manager === null || $next === null || $next->isFuture()) {
                return null;
            }

            return EnqueueRun::run($actor, $manager->bot, null, null, RunType::Manage->value, null, [], [['kind' => 'round']], true);
        }, 3);
    }
}
