<?php

namespace App\Actions\Agents;

use App\Actions\AgentRuns\EnqueueRun;
use App\Actions\GitHub\DetectUnauthorizedPush;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Workflow\AgentStep;
use App\Exceptions\Problem;
use App\Models\AgentProjectSettings;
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
 * A correction at a strand (spec 7.1, 7.2): CI red or a review with findings at the PR of the agent, a person setting
 * the item back, a person assigning the bot again (the brakes start again, `$resetBrakes`), or the guard lifted. The
 * item goes to „Korrektur“; the correction continues the session of the strand. Once per head commit of the PR (CI and
 * review of one commit make one correction: findings of a correction that waits still join it; findings of CI and
 * review while a run of the strand changes code wait at the strand, A607). A correction ends the verdict of the review
 * before it (A606). At the brake (spec 7.2: at most so many corrections per strand) the strand pauses instead. Nothing
 * at a strand that ended.
 */
final class StartCorrection
{
    use AsAction;

    /** Where the findings come from: CI, the review, people, a merge GitHub refused, the guard, a run that failed. */
    public const SOURCES = ['ci', 'review', 'comments', 'merge', 'guard', 'failure'];

    /** Why a strand pauses that only the admins open again: the guard against an unauthorized merge, GitHub gone. */
    public const HELD = ['guard', 'github'];

    public function handle(Actor $actor, AgentThread $thread, string $source, string $findings, ?string $headSha = null, bool $resetBrakes = false): ?AgentRun
    {
        return DB::transaction(function () use ($actor, $thread, $source, $findings, $headSha, $resetBrakes): ?AgentRun {
            $item = WorkItem::query()->findOrFail($thread->work_item_id);
            ItemLock::take($item);
            $runs = AgentFlow::openRuns($thread);
            $locked = AgentThread::query()->lockForUpdate()->findOrFail($thread->id);

            // a strand the guard or a disconnect of GitHub paused waits for the admins (spec 11.3), never for a correction
            if ($locked->status === AgentThread::MERGED || $locked->status === AgentThread::CLOSED || in_array($locked->pause_reason, self::HELD, true)) {
                return null;
            }

            // a person assigns the bot again: the brakes start again; while the guard holds the project the strand stays
            // paused for it, and the correction waits with the runs of the project (A597)
            $guarded = $resetBrakes && AgentFlow::guarded($locked->project_id);
            if ($resetBrakes) {
                $locked->forceFill(['corrections' => 0, 'conflicts' => 0, 'status' => $guarded ? AgentThread::PAUSED : AgentThread::OPEN,
                    'pause_reason' => $guarded ? DetectUnauthorizedPush::REASON : null])->save();
            }

            if ($locked->status === AgentThread::PAUSED && ! $guarded) {
                return null;
            }

            $waiting = $runs->first(fn (AgentRun $run) => $run->wokeBy('pull_request', ...self::SOURCES) && $run->status->pending());
            if ($waiting !== null) {
                $waiting->forceFill(['context' => [...$waiting->context, 'findings' => $waiting->context['findings']."\n\n".$findings],
                    'causes' => [...$waiting->causes, self::cause($locked, $source, $headSha)]])->save();

                return $waiting;
            }

            // CI and review of a strand whose run is at work judge a push in between (A593): the findings wait at the
            // strand, the end of the run takes them when it pushed nothing and drops them when it pushed (A607)
            if (in_array($source, ['ci', 'review'], true) && $runs->contains(fn (AgentRun $run) => $run->codes())) {
                $pending = $locked->pending_findings;
                $pending = $pending !== null && $pending['head'] === $headSha ? $pending : null;
                if ($headSha !== null && ($pending === null || ! str_contains($pending['text'], $findings))) {
                    $locked->forceFill(['pending_findings' => ['source' => $pending['source'] ?? $source, 'head' => $headSha, 'text' => $pending === null ? $findings : $pending['text']."\n\n".$findings]])->save();
                }

                return null;
            }

            // a correction a move back to `review` superseded counts no more (HandleCheckResult::recheck)
            if ($headSha !== null && AgentRun::query()->where('thread_id', $locked->id)->wokeBy('pull_request', ...self::SOURCES)->where('head_sha', $headSha)
                ->whereNot('status', RunStatus::Canceled->value)->get()->contains(fn (AgentRun $run) => ! ($run->context['superseded'] ?? false))) {
                return null;
            }

            $settings = AgentProjectSettings::of($locked->project_id);
            if (! Brakes::allows($source, $locked->corrections, $locked->conflicts, $settings->max_corrections, $settings->max_conflicts)) {
                PauseThread::run($actor, $locked, 'person', __('agents.comment.brake', [], AgentFlow::locale())."\n\n".$findings);

                return null;
            }

            $bot = User::query()->findOrFail($locked->bot_id);
            try {
                $run = EnqueueRun::run($actor, $bot, $item->project, $item, RunType::Work->value, $locked, ['head_sha' => $headSha, 'source' => $source, 'findings' => $findings],
                    [self::cause($locked, $source, $headSha)]);
            } catch (Problem) {
                return null;
            }

            // every correction ends what a review decided before it (A606): an approve of the commit it starts on merges nothing
            $locked->forceFill(['corrections' => $locked->corrections + 1, 'merge_sha' => null, 'review_sha' => null, 'review_verdict' => null])->save();
            AgentFlow::move($bot, $item, AgentStep::Correction);

            return $run;
        }, 3);
    }

    /**
     * The cause of a correction (spec Agenten 6.2): it came from the pull request, `reason` names the source.
     *
     * @return array{kind: 'pull_request', reason: string, pr_number: int|null, head_sha: string|null}
     */
    private static function cause(AgentThread $thread, string $source, ?string $headSha): array
    {
        return ['kind' => 'pull_request', 'reason' => $source, 'pr_number' => $thread->pr_number, 'head_sha' => $headSha];
    }
}
