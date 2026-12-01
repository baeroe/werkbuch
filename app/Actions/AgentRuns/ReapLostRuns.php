<?php

namespace App\Actions\AgentRuns;

use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\PersonalAccessToken;
use App\Support\Actor;
use App\Support\RunQueue;
use App\Support\RunTokens;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The reaper (every minute, spec 6.4, A475, A486). A busy run past its time limit and one more lease without a result
 * is `timed_out`. A busy run whose lease ran out (the machine slept, lost the net, the runner crashed) is lost: the first
 * time it goes back to the queue as a new attempt (the runner of the old one gets 409 `run_replaced`), the second time
 * it ends as `lost`; one being canceled ends as `canceled`. Waiting runs get their reason anew (`RunQueue::refreshReasons`): `agent_off` while the
 * agent is off, `no_cli` while no runner of the pool has the CLI, `runner_offline` while the runner of their strand is
 * offline, none once a runner could take them.
 *
 * werkbuch down (WEBU-97): the reaper notes when it ran (cache, `ALIVE_KEY`). Lies its last run further back than
 * `Protocol::OUTAGE_SECONDS`, werkbuch was down (an update, a crash) and no heartbeat could arrive: every busy run gets a
 * fresh lease instead of being lost, and its time limit and run token move by the pause (`paused_seconds`). A runner
 * lost while werkbuch ran is reaped as before.
 */
final class ReapLostRuns
{
    use AsAction;

    /** The shortest time limit of a kind, after which a busy run may be past its own. */
    private const SHORTEST_LIMIT = 10;

    /** When the reaper ran last (a Unix time in the cache). */
    public const ALIVE_KEY = 'agent_runs.reaped_at';

    /**
     * @return array{timed_out: int, canceled: int, requeued: int, lost: int, waiting: int, resumed: int}
     */
    public function handle(Actor $actor): array
    {
        $counts = ['timed_out' => 0, 'canceled' => 0, 'requeued' => 0, 'lost' => 0, 'waiting' => 0, 'resumed' => self::resume()];

        $suspects = AgentRun::query()->whereIn('status', [RunStatus::Running->value, RunStatus::Canceling->value])
            ->where(fn ($query) => $query->where('lease_expires_at', '<', now())->orWhere('started_at', '<', now()->subMinutes(self::SHORTEST_LIMIT)))
            ->pluck('id')->map(fn (mixed $id) => (string) $id);

        foreach ($suspects as $id) {
            $outcome = DB::transaction(function () use ($id): ?string {
                $run = AgentRun::query()->lockForUpdate()->whereKey($id)->first();
                if ($run === null || ! $run->status->busy()) {
                    return null;
                }

                if ($run->pastLimit()) {
                    FinishRun::end($run, RunStatus::TimedOut, ['error' => 'timed_out']);

                    return 'timed_out';
                }

                if ($run->lease_expires_at !== null && $run->lease_expires_at->isFuture()) {
                    return null;
                }

                // a run being canceled whose runner went quiet: nobody needs it any more
                if ($run->status === RunStatus::Canceling) {
                    FinishRun::end($run, RunStatus::Canceled);

                    return 'canceled';
                }

                if ($run->attempt >= Protocol::MAX_ATTEMPTS) {
                    FinishRun::end($run, RunStatus::Lost, ['error' => AgentRun::LOST]);

                    return 'lost';
                }

                self::requeue($run, AgentRun::LOST);

                return 'requeued';
            }, 3);

            if ($outcome !== null) {
                $counts[$outcome]++;
            }
        }

        $counts['waiting'] = RunQueue::refreshReasons();

        return $counts;
    }

    /**
     * After werkbuch was down: the busy runs get a fresh lease, their time limit and run token the pause; the number of
     * runs. Notes the run of the reaper either way.
     */
    private static function resume(): int
    {
        $last = Cache::get(self::ALIVE_KEY);
        Cache::forever(self::ALIVE_KEY, now()->getTimestamp());
        $pause = is_int($last) ? now()->getTimestamp() - $last : 0;
        if ($pause <= Protocol::OUTAGE_SECONDS) {
            return 0;
        }

        return DB::transaction(function () use ($pause): int {
            $busy = fn () => AgentRun::query()->whereIn('status', [RunStatus::Running->value, RunStatus::Canceling->value]);
            $lease = now()->addSeconds(Protocol::LEASE_SECONDS);
            foreach (PersonalAccessToken::query()->whereIn('agent_run_id', $busy()->select('id'))->get() as $token) {
                $token->forceFill(['expires_at' => $token->expires_at?->addSeconds($pause)])->save();
            }
            $busy()->where('lease_expires_at', '<', $lease)->update(['lease_expires_at' => $lease]);

            return $busy()->increment('paused_seconds', $pause);
        }, 3);
    }

    /**
     * Puts a busy run read `for update` back into the queue as a new attempt (the runner of the old one gets 409
     * `run_replaced`), its run token revoked: a lost run (A475) or one GitHub gave no token for (A511); a run GitHub did
     * not answer for keeps its attempt and waits until `waitUntil` (`waiting` with the reason, `retry_at`), and its
     * `agent_run.queued` says `waiting` as the status.
     */
    public static function requeue(AgentRun $run, string $reason, bool $newAttempt = true, ?CarbonInterface $waitUntil = null): void
    {
        $status = $waitUntil === null ? RunStatus::Queued : RunStatus::Waiting;
        $run->forceFill([
            'status' => $status, 'waiting_reason' => $waitUntil === null ? null : $reason, 'retry_at' => $waitUntil,
            'attempt' => $run->attempt + ($newAttempt ? 1 : 0), 'runner_id' => null, 'lease_expires_at' => null, 'paused_seconds' => 0, 'started_at' => null, 'error' => $reason,
        ])->save();
        RunTokens::revoke($run);
        EventRecorder::record(EventType::AgentRunQueued, Actor::agent($run->bot)->withReason($reason), $run, $run->project, [
            'status' => ['old' => RunStatus::Running->value, 'new' => $status->value],
        ], ['item_id' => $run->work_item_id, 'type' => $run->type->value, 'attempt' => $run->attempt]);
    }
}
