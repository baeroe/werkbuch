<?php

namespace App\Actions\AgentRuns;

use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Exceptions\Problem;
use App\Live\RunLog;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\Comment;
use App\Models\PersonalAccessToken;
use App\Models\Runner;
use App\RichText\Document;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\RunAttempts;
use App\Support\RunnerProtocol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The heartbeat of a running run (spec 6.4): it extends the lease and keeps the report of the runner; the answer says
 * whether the run was canceled (the runner then stops the CLI and reports `canceled`), when the lease ends and when the
 * time limit does. The report is kept before the run is locked (Review Focus: a revocation holds runner, then runs).
 *
 * Steering (WEBU-95, A808): a runner whose CLI takes messages while it runs sends `steer: true` and gets the comments
 * handed to the run that it has not confirmed yet (`steer`: id, author, the text as Markdown read for the bot); it
 * confirms the ones it wrote into the session with `steered` of its next heartbeat, each gets a line in the log of the
 * run. A runner without `steer` gets none: they become a correction after the run.
 */
final class RecordHeartbeat
{
    use AsAction;

    /** How many comments a heartbeat confirms at most. */
    public const STEERED_MAX = 100;

    /**
     * @param  array<array-key, mixed>  $input  `attempt`, the report, `steer`, `steered`, `version` and `protocol` of the headers
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws Problem 404, 409 `run_replaced`
     */
    public function handle(Actor $actor, Runner $runner, string $runId, array $input): array
    {
        $report = RunnerProtocol::report($input);
        $steering = Validator::make($input, [
            'steer' => ['sometimes', 'boolean:strict'],
            'steered' => ['sometimes', 'array', 'list', 'max:'.self::STEERED_MAX],
            'steered.*' => ['string', 'max:26'],
        ])->validate();
        RunnerProtocol::keep($runner, $report, RunnerProtocol::version($input['version'] ?? null), RunnerProtocol::protocol($input['protocol'] ?? null));

        return DB::transaction(function () use ($runner, $runId, $input, $steering): array {
            $run = RunAttempts::lock($runner, $runId, $input['attempt'] ?? null);
            self::credit($run);
            $run->forceFill(['lease_expires_at' => now()->addSeconds(Protocol::LEASE_SECONDS)])->save();
            self::confirm($run, array_values(array_map('strtolower', $steering['steered'] ?? [])));

            return [
                'cancel' => $run->status === RunStatus::Canceling,
                'lease_expires_at' => $run->lease_expires_at?->toJSON(),
                'deadline_at' => $run->deadline()?->toJSON(),
                'steer' => ($steering['steer'] ?? false) && $run->status === RunStatus::Running ? self::open($run) : [],
                ...RunnerProtocol::answer($runner),
            ];
        }, 3);
    }

    /**
     * A heartbeat after the lease ran out (werkbuch was down, or the net of the runner, WEBU-97): time limit and run token
     * move by the time without a heartbeat (since the last one, a lease before the lease ran out), all together at most
     * `Protocol::PAUSE_MAX_SECONDS`, so a runner on a shaky net does not push its limit away for good.
     */
    private static function credit(AgentRun $run): void
    {
        if ($run->lease_expires_at === null || $run->lease_expires_at->isFuture()) {
            return;
        }

        $seconds = min((int) $run->lease_expires_at->diffInSeconds(now()) + Protocol::LEASE_SECONDS, Protocol::PAUSE_MAX_SECONDS - $run->paused_seconds);
        $run->forceFill(['paused_seconds' => $run->paused_seconds + $seconds])->save();
        foreach (PersonalAccessToken::query()->where('agent_run_id', $run->id)->get() as $token) {
            $token->forceFill(['expires_at' => $token->expires_at?->addSeconds($seconds)])->save();
        }
    }

    /**
     * The comments of the run the runner wrote into the session: marked once, each with a line in the log.
     *
     * @param  list<string>  $ids
     */
    private static function confirm(AgentRun $run, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $comments = Comment::query()->with('author')->where('steer_run_id', $run->id)->whereNull('steered_at')->whereIn('id', $ids)->orderBy('id')->get();
        foreach ($comments as $comment) {
            Comment::query()->whereKey($comment->id)->toBase()->update(['steered_at' => now()]);
            $text = (string) __('agents.run.steered', ['name' => $comment->author->name], AgentFlow::locale());
            AgentRunEvent::query()->create(['run_id' => $run->id, 'attempt' => $run->attempt, 'kind' => 'system', 'text' => $text, 'bytes' => strlen($text), 'at' => now()]);
        }

        if ($comments->isNotEmpty()) {
            RunLog::grew($run);
        }
    }

    /**
     * The comments handed to the run and not confirmed yet, oldest first.
     *
     * @return list<array{id: string, author: string, body: string}>
     */
    private static function open(AgentRun $run): array
    {
        $comments = Comment::query()->with('author')->where('steer_run_id', $run->id)->whereNull('steered_at')->orderBy('id')->get();
        if ($comments->isEmpty()) {
            return [];
        }

        Comment::loadForResource($comments, $run->bot);

        return array_values($comments->map(fn (Comment $comment) => [
            'id' => $comment->id, 'author' => $comment->author->name, 'body' => Document::fromJson($comment->body)->toMarkdown($comment->rich_names),
        ])->all());
    }
}
