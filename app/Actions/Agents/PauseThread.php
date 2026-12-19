<?php

namespace App\Actions\Agents;

use App\Actions\AgentRuns\CancelRun;
use App\Domain\Agents\Hold;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\AgentStep;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Holds a strand until a person goes on (spec Agenten 4.4, 7.3, 7.4: `needs_person`): its PR, branch, worktree and
 * session stay, what of it waits or runs is canceled. How the item goes with it (`$how`, Pause):
 * - `person` (a brake, a failed run, twice `unfinished`, a merge GitHub refused): „Pending“, to the responsible person
 *   of the bot, with the comment `$said`; `$cause` says why (Hold), the manager starts some of them again (WEBU-257);
 * - `stopped` (a person canceled a run): „Pending“, it stays with the agent;
 * - `left` (a person gave the item to someone else or canceled it): the item stays as the person set it.
 * A workflow without the step `blocked` keeps the state, the rest holds. Nothing at a strand that is not open.
 */
final class PauseThread
{
    use AsAction;

    /** The one reason werkbuch holds a strand for a person; the others are the guard and GitHub disconnected. */
    public const REASON = 'needs_person';

    /** @param  string|null  $runId  the run the comment answers (A643) */
    public function handle(Actor $actor, AgentThread $thread, Pause $how, ?string $said = null, ?string $runId = null, ?Hold $cause = null): AgentThread
    {
        return DB::transaction(function () use ($actor, $thread, $how, $said, $runId, $cause): AgentThread {
            // the item before the runs and the strand, as every action of the flow locks them
            ItemLock::take(WorkItem::query()->findOrFail($thread->work_item_id));

            foreach (AgentFlow::openRuns($thread)->reject(fn (AgentRun $run) => $run->status === RunStatus::Canceling) as $run) {
                CancelRun::stop($actor, $run);
            }

            $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);
            if ($locked->status !== AgentThread::OPEN) {
                return $locked;
            }

            $locked->forceFill(['status' => AgentThread::PAUSED, 'pause_reason' => self::REASON, 'pause_kind' => $how->value, 'pause_cause' => $cause?->value, 'paused_at' => now()])->save();
            if ($how === Pause::Left) {
                return $locked;
            }

            $bot = User::query()->findOrFail($locked->bot_id);
            $item = WorkItem::query()->findOrFail($locked->work_item_id);
            AgentFlow::move($bot, $item, AgentStep::Blocked);
            if ($how === Pause::Person && $bot->owner_id !== null) {
                AgentFlow::assign($bot, $item, $bot->owner_id);
            }
            if ($said !== null) {
                AgentFlow::comment($bot, $item, $said, $runId);
            }

            return $locked;
        }, 3);
    }
}
