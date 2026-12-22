<?php

namespace App\Actions\AgentRuns;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Actions\Agents\PauseThread;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStep;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\ItemLock;
use App\Support\ManagerRounds;
use App\Support\RunQueue;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Starts a run again („Erneut starten“, spec Agenten 7.3): a run that ended without success queues a new one of the same
 * kind, agent, project, item, strand and commit; the brakes of the strand stay as they are (the flow counts them). At a
 * strand held for a person (`needs_person`) it first undoes what the failure or the cancel changed: the strand goes on,
 * the item is the bot's again and goes to „In Review“ for a review, to „In Arbeit“ for work. A run that succeeded or
 * has not ended is 409 `run_not_retryable`, a review of a PR that is no longer open 409 `run_pull_request_closed` (WEBU-213); a bot that is no agent any more 409 `agent_off`; any bot, switched on or not,
 * 409 `agent_needs_person` at a held ticket (RunTokenGuard::checkHeld, WEBU-191), but the round of the manager where
 * it held for a passing or a GitHub reason (WEBU-257). A run that waits for the
 * retry of a transient error (`retry`, WEBU-96) waits no longer: it goes into the queue now. Locks the item, the run,
 * the runs of the strand, then the strand (A592). A round of the manager at its brake is 409 `manager_brake` (ManagerRounds).
 */
final class RetryRun
{
    use AsAction;

    /**
     * @throws Problem 404, 403, 409 `run_not_retryable`, `run_pull_request_closed`, `agent_off` or `agent_needs_person`
     */
    public function handle(Actor $actor, AgentRun $run): AgentRun
    {
        Authorize::check($actor, 'steer', $run);

        return DB::transaction(function () use ($actor, $run): AgentRun {
            $item = $run->work_item_id === null ? null : WorkItem::query()->find($run->work_item_id);
            if ($item !== null) {
                ItemLock::take($item);
                ManagerRounds::brake($actor, [$item->id]);
            }
            $locked = AgentRun::query()->lockForUpdate()->find($run->id) ?? throw Problem::notFound();

            if ($locked->status === RunStatus::Waiting && $locked->waiting_reason === RunQueue::RETRY) {
                $locked->forceFill(['status' => RunStatus::Queued, 'waiting_reason' => null, 'retry_at' => null])->save();

                return $locked;
            }

            if (! $locked->status->retryable()) {
                throw Problem::conflict('run_not_retryable');
            }
            // a review checks an open PR only (WEBU-213): its merge or close canceled it, nothing brings it back
            if ($locked->reviewsClosedPr()) {
                throw Problem::conflict('run_pull_request_closed');
            }
            if ($item !== null && ! $actor->user->isPerson()) {
                RunTokenGuard::checkHeld($item, $actor); // a held ticket only a person starts again, and the manager what it may lift (WEBU-191, WEBU-257)
            }

            $retry = EnqueueRun::run($actor, $locked->bot, $locked->project, $locked->workItem, $locked->type->value, $locked->thread, [
                ...$locked->context,
                'head_sha' => $locked->head_sha,
                'trigger_event_id' => $locked->trigger_event_id,
                'retry_of' => $locked->id,
            ], [...array_values(array_filter($locked->causes, fn (array $cause) => $cause['kind'] !== 'retry')), ['kind' => 'retry', 'run_id' => $locked->id]], $locked->light, $locked->flow);

            if ($item !== null && $locked->thread?->work_item_id === $item->id) {
                self::restore($locked->thread, $item, $locked->type);
            }

            return $retry;
        }, 3);
    }

    /** A strand held for a person goes on, its item back to the bot and to the step of the kind of the run. */
    public static function restore(AgentThread $thread, WorkItem $item, RunType $type): void
    {
        [, $strand] = AgentFlow::lockStrand($thread);
        if ($strand->status !== AgentThread::PAUSED || $strand->pause_reason !== PauseThread::REASON) {
            return;
        }

        $strand->forceFill(['status' => AgentThread::OPEN, 'pause_reason' => null])->save();
        $bot = User::query()->findOrFail($strand->bot_id);
        AgentFlow::assign($bot, $item, $bot->id);
        AgentFlow::move($bot, $item, $type === RunType::Review ? AgentStep::Review : AgentStep::Working);
    }
}
