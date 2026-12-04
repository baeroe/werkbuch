<?php

namespace App\Actions\AgentRuns;

use App\Domain\Agents\AgentCli;
use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\Agents\RunUsage;
use App\Events\EventRecorder;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Live\RunLog;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\Runner;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\RunAttempts;
use App\Support\RunnerProtocol;
use App\Support\RunQueue;
use App\Support\RunTokens;
use App\Support\Secrets;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The result of a run as its runner reports it (spec 6.4): `succeeded`, `failed`, `canceled` or `timed_out`, the session
 * of the CLI, and by kind the verdict and findings (`review`), the answer (`comment`), the pushed commit and a summary
 * (`task`, `correction`, `conflict`), the usage when the CLI tells it, the error of a failure. What werkbuch does with it
 * comes with the flow (WEBU-26). `end` is how every run ends, also for the reaper, a cancel and a revocation. A failure
 * the runner calls `transient` (rate limit, overload, 5xx, no connection) does not end the run while it has retries left
 * (`Protocol::MAX_RETRIES`, WEBU-96): it waits (`retry`) until `retry_at`, then runs again in its strand.
 */
final class FinishRun
{
    use AsAction;

    public const TEXT_MAX = 65_535;

    public const SUMMARY_MAX = 2000;

    public const ERROR_MAX = 500;

    /**
     * @param  array<array-key, mixed>  $input  `attempt`, `status`, `session_id`, `verdict`, `outcome`, `text`, `commit`, `summary`, `usage`, `error`, `error_kind`, `retry_after`
     *
     * @throws ValidationException
     * @throws Problem 404, 409 `run_replaced`
     */
    public function handle(Actor $actor, Runner $runner, string $runId, array $input): AgentRun
    {
        $valid = Validator::make($input, [
            'status' => ['required', Rule::in(RunStatus::REPORTED)],
            'session_id' => ['sometimes', 'nullable', 'string', 'max:200'],
            'verdict' => ['sometimes', 'nullable', Rule::in(['approve', 'changes'])],
            'outcome' => ['sometimes', 'nullable', Rule::in(['done', 'blocked', 'no_code'])],
            'text' => ['sometimes', 'nullable', 'string', 'max:'.self::TEXT_MAX],
            'commit' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-f]{7,64}\z/'],
            'summary' => ['sometimes', 'nullable', 'string', 'max:'.self::SUMMARY_MAX],
            'usage' => ['sometimes', 'nullable', 'array:'.implode(',', RunUsage::KEYS)],
            'usage.input' => ['required_with:usage', 'integer', 'min:0'],
            'usage.output' => ['required_with:usage', 'integer', 'min:0'],
            'usage.cache_read' => ['sometimes', 'integer', 'min:0'],
            'usage.cache_write' => ['sometimes', 'integer', 'min:0'],
            'error' => ['sometimes', 'nullable', 'string', 'max:'.self::ERROR_MAX],
            'error_kind' => ['sometimes', 'nullable', Rule::in(['transient', 'permanent'])],
            'retry_after' => ['sometimes', 'nullable', 'date'],
        ], [
            'status' => __('field.status.runner'),
            'session_id' => __('field.session_id.invalid'),
            'verdict' => __('field.verdict.invalid'),
            'outcome' => __('field.outcome.invalid'),
            'text' => __('field.text.max', ['max' => self::TEXT_MAX]),
            'commit' => __('field.commit.invalid'),
            'summary' => __('field.summary.max', ['max' => self::SUMMARY_MAX]),
            'usage' => __('field.usage.invalid'),
            'usage.*' => __('field.usage.invalid'),
            'error' => __('field.error.max', ['max' => self::ERROR_MAX]),
            'error_kind' => __('field.error_kind.invalid'),
            'retry_after' => __('field.retry_after.invalid'),
        ])->validate();
        RunnerProtocol::keep($runner, [], RunnerProtocol::version($input['version'] ?? null), RunnerProtocol::protocol($input['protocol'] ?? null));

        return DB::transaction(function () use ($runner, $runId, $input, $valid): AgentRun {
            $run = RunAttempts::lock($runner, $runId, $input['attempt'] ?? null);
            $status = RunStatus::from($valid['status']);

            $result = array_filter([
                'verdict' => $run->type === RunType::Review ? ($valid['verdict'] ?? null) : null,
                // the first line `Outcome:` of work that changes code; a conflict has none (spec Agenten 11: never a 422)
                'outcome' => $run->codes() && ! $run->wokeBy('pull_request', 'conflict') ? ($valid['outcome'] ?? null) : null,
                'text' => isset($valid['text']) ? Secrets::blank($valid['text']) : null,
                'commit' => $valid['commit'] ?? null,
                'summary' => isset($valid['summary']) ? Secrets::blank($valid['summary']) : null,
            ], fn (mixed $value) => $value !== null);

            if (isset($valid['session_id']) && $run->thread !== null && $run->type !== RunType::Review) {
                $run->thread->forceFill(['session_id' => $valid['session_id']])->save();
            }

            $error = isset($valid['error']) ? Secrets::blank($valid['error']) : null;
            if ($status === RunStatus::Failed && ($valid['error_kind'] ?? null) === 'transient' && $run->retries < Protocol::MAX_RETRIES) {
                self::retry($run, $error, isset($valid['retry_after']) ? CarbonImmutable::parse($valid['retry_after']) : null);

                return $run;
            }

            $usage = $valid['usage'] ?? null;
            if ($usage !== null && $run->cli === AgentCli::Codex && $run->thread_id !== null && isset($valid['session_id'])) {
                // Codex counts its whole thread: the earlier runs of a resumed session are in the total (WEBU-107, A810)
                $usage = RunUsage::since($usage, AgentRun::query()->where('thread_id', $run->thread_id)->where('session_id', $valid['session_id'])
                    ->whereKeyNot($run->id)->whereNotNull('usage')->pluck('usage')->all());
            }

            self::end($run, $status, [
                'result' => $result === [] ? null : $result,
                'session_id' => $valid['session_id'] ?? null,
                'usage' => $usage,
                'error' => $error,
            ]);

            return $run;
        }, 3);
    }

    /**
     * Puts a run that failed with a transient error back into the queue (WEBU-96): same attempt and strand, the session
     * kept, waiting (`retry`) after the backoff of its retry or until the reset the CLI named (at most
     * `RETRY_AFTER_MAX_MINUTES`); its time limit starts anew with the next start. A line in its log says why.
     */
    private static function retry(AgentRun $locked, ?string $error, ?CarbonImmutable $after): void
    {
        $until = $after !== null && $after->isFuture()
            ? $after->min(now()->addMinutes(Protocol::RETRY_AFTER_MAX_MINUTES))
            : now()->addMinutes(Protocol::RETRY_MINUTES[$locked->retries]);
        $retry = $locked->retries + 1;
        ReapLostRuns::requeue($locked, RunQueue::RETRY, false, $until);
        $locked->forceFill(['retries' => $retry, 'error' => $error])->save();

        $text = __('agents.log.retry', [
            'reason' => $error === null ? __('agents.log.retry_unknown', [], AgentFlow::locale()) : rtrim($error, '. '),
            'n' => $retry, 'max' => Protocol::MAX_RETRIES, 'minutes' => (int) ceil(now()->diffInSeconds($until) / 60),
        ], AgentFlow::locale());
        AgentRunEvent::query()->create(['run_id' => $locked->id, 'attempt' => $locked->attempt, 'kind' => 'system', 'text' => $text, 'bytes' => strlen($text), 'at' => now()]);
        RunLog::grew($locked);
    }

    /**
     * Ends a run in the transaction of the caller, the run locked: its final status and what came of it, no lease, the
     * time of the end, its token revoked (spec 11.2), and `agent_run.finished` with the status, recorded as the flow of
     * the agent (spec 7.2).
     *
     * @param  array<string, mixed>  $fields  more columns of the end (result, error, session, usage)
     */
    public static function end(AgentRun $locked, RunStatus $status, array $fields = []): void
    {
        $locked->forceFill([...$fields, 'status' => $status, 'lease_expires_at' => null, 'finished_at' => now(), 'waiting_reason' => null])->save();
        RunTokens::revoke($locked);

        EventRecorder::record(EventType::AgentRunFinished, Actor::agent($locked->bot), $locked, $locked->project, [
            'status' => ['old' => null, 'new' => $status->value],
        ], ['item_id' => $locked->work_item_id, 'attempt' => $locked->attempt]);
    }
}
