<?php

namespace App\Actions\AgentRuns;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Actions\Agents\PauseThread;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ItemLock;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Cancels a run (spec 6.4, item page or runner page): a run that still waits ends as `canceled` at once; one on a runner
 * becomes `canceling`, its next heartbeat tells the runner, which stops the CLI and reports `canceled` (the reaper ends
 * it when the runner went quiet). A run being canceled stays so (nothing recorded); one that ended is 409 `run_finished`.
 * `agent_run.canceled` names who canceled it. A run at the item of its strand holds the strand (spec Agenten 7.3: the item
 * goes to „Pending“ and stays with the agent; a comment or „Erneut starten“ goes on). Locks the item, the run, the strand.
 */
final class CancelRun
{
    use AsAction;

    /**
     * @throws Problem 404, 403, 409 `run_finished`
     */
    public function handle(Actor $actor, AgentRun $run): AgentRun
    {
        Authorize::check($actor, 'steer', $run);
        RunTokenGuard::refuse($actor); // a round of the manager starts runs again, it never cancels one (spec Klaus 8.3)

        return DB::transaction(function () use ($actor, $run): AgentRun {
            // the item before the run and the strand, as every action of the flow (A592)
            $item = $run->work_item_id === null ? null : WorkItem::query()->find($run->work_item_id);
            if ($item !== null) {
                ItemLock::take($item);
            }
            $locked = AgentRun::query()->lockForUpdate()->find($run->id) ?? throw Problem::notFound();

            if ($locked->status->finished()) {
                throw Problem::conflict('run_finished');
            }

            if ($locked->status === RunStatus::Canceling) {
                return $locked;
            }

            self::stop($actor, $locked);
            $thread = $locked->thread;
            if ($thread !== null && $thread->work_item_id === $item?->id) {
                PauseThread::run($actor, $thread, Pause::Stopped);
            }

            return $locked;
        }, 3);
    }

    /**
     * Stops a run read `for update` that is neither finished nor being canceled: a waiting one ends as `canceled`, one
     * on a runner becomes `canceling`; `agent_run.canceled` names the actor. Also for the actions that stop the runs of
     * a project at once (an unauthorized merge, GitHub disconnected).
     */
    public static function stop(Actor $actor, AgentRun $locked): void
    {
        $old = $locked->status;
        if ($old->pending()) {
            $locked->forceFill(['status' => RunStatus::Canceled, 'waiting_reason' => null, 'finished_at' => now(), 'canceled_by' => $actor->user->id])->save();
        } else {
            $locked->forceFill(['status' => RunStatus::Canceling, 'canceled_by' => $actor->user->id])->save();
        }

        EventRecorder::record(EventType::AgentRunCanceled, $actor, $locked, $locked->project, [
            'status' => ['old' => $old->value, 'new' => $locked->status->value],
        ], ['item_id' => $locked->work_item_id]);
    }
}
