<?php

namespace App\Models;

use App\Access\Visibility;
use App\Domain\Agents\AgentCli;
use App\Domain\Agents\Protocol;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use Carbon\CarbonImmutable;
use Database\Factories\AgentRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A run of an agent (spec 5, 7.5): its kind, status (with a reason while it waits), the bot, CLI and model (and where the
 * model came from), the runner it runs on, its project (always), item (mostly) and strand, its attempt and lease while it
 * runs, and what came of it. The ULID is its age: the order of the queue after kind and priority (spec 9).
 *
 * @property string $id
 * @property RunType $type
 * @property list<array<string, mixed>> $causes
 * @property bool $light
 * @property RunStatus $status
 * @property string|null $waiting_reason
 * @property string $bot_id
 * @property AgentCli $cli
 * @property string $model
 * @property string $model_source
 * @property string|null $model_label_id
 * @property string|null $effort
 * @property string|null $effort_source
 * @property string|null $runner_id
 * @property string $project_id
 * @property string|null $work_item_id
 * @property string|null $thread_id
 * @property string|null $head_sha
 * @property int|null $repository_github_id
 * @property int|null $pr_number
 * @property string|null $trigger_event_id
 * @property array<string, mixed> $context
 * @property int $attempt
 * @property int $retries
 * @property CarbonImmutable|null $lease_expires_at
 * @property CarbonImmutable|null $retry_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property array<string, mixed>|null $result
 * @property string|null $session_id
 * @property array<string, mixed>|null $usage
 * @property string|null $error
 * @property string|null $canceled_by
 * @property int $events_dropped
 * @property int $paused_seconds
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $bot
 * @property-read Runner|null $runner
 * @property-read Project $project
 * @property-read WorkItem|null $workItem
 * @property-read AgentThread|null $thread
 */
#[Fillable([
    'type', 'causes', 'light', 'status', 'waiting_reason', 'bot_id', 'cli', 'model', 'model_source', 'model_label_id', 'effort', 'effort_source', 'runner_id', 'project_id',
    'work_item_id', 'thread_id', 'head_sha', 'repository_github_id', 'pr_number', 'trigger_event_id', 'context', 'attempt', 'retries', 'lease_expires_at', 'retry_at', 'started_at',
    'finished_at', 'result', 'session_id', 'usage', 'error', 'canceled_by', 'events_dropped',
])]
final class AgentRun extends Model
{
    /** @use HasFactory<AgentRunFactory> */
    use HasFactory, HasUlids;

    /** With microseconds (`created_at`, `updated_at` are timestamp(6)): the activity orders runs among events by moment. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public const TYPES = RunType::VALUES;

    public const STATUSES = RunStatus::VALUES;

    /**
     * Why a run was woken (spec Agenten 4.1, 6.2), the `kind` of each entry of `causes`; its other keys are the facts
     * (`pull_request`: `reason`, `pr_number`, `head_sha`; `comment`: `comment_ids`; `retry`: `run_id`).
     */
    public const CAUSES = ['assigned', 'pull_request', 'unblocked', 'comment', 'epic', 'unfinished', 'retry'];

    /** Where the model of a run came from (spec 7.7): a model label, the project, the bot per kind, the bot's default. */
    public const MODEL_SOURCES = ['label', 'project', 'bot', 'default'];

    /** Why a run waits (A486): no runner of the pool has the CLI, or the runner of its strand is offline. */
    public const WAITING_REASONS = ['agent_off', 'no_cli', 'runner_offline', 'usage_limit', 'retry'];

    /** What werkbuch writes into `error` itself; a runner's failure has its own sentence. */
    public const LOST = 'lost';

    /** @var array<string, mixed> the columns' defaults, also on a new instance before it is read again */
    protected $attributes = ['paused_seconds' => 0, 'retries' => 0, 'causes' => '[]', 'light' => false];

    protected function casts(): array
    {
        return [
            'type' => RunType::class,
            'causes' => 'array',
            'light' => 'boolean',
            'status' => RunStatus::class,
            'cli' => AgentCli::class,
            'context' => 'array',
            'repository_github_id' => 'integer',
            'pr_number' => 'integer',
            'attempt' => 'integer',
            'retries' => 'integer',
            'lease_expires_at' => 'immutable_datetime',
            'retry_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'result' => 'array',
            'usage' => 'array',
            'events_dropped' => 'integer',
            'paused_seconds' => 'integer',
        ];
    }

    /**
     * The runs the account sees: those of the projects it sees (never of a project being deleted).
     *
     * @param  Builder<AgentRun>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('agent_runs.project_id', Visibility::projectIds($user));
    }

    /** When the run has to end at the latest: its start, the fixed limit of its kind (spec 6.4) and the time werkbuch was down meanwhile (WEBU-97). */
    public function deadline(): ?CarbonImmutable
    {
        return $this->started_at?->addMinutes($this->type->timeoutMinutes($this->light))->addSeconds($this->paused_seconds);
    }

    /** Whether it changes code: work with a place to write (spec Agenten 6.3); while one waits or runs, CI and review of its strand decide nothing. */
    public function codes(): bool
    {
        return $this->type === RunType::Work && ! $this->light;
    }

    /**
     * The old kind of the run by its causes (WEBU-116): a review, the answer to a `comment`, a `conflict` or a
     * `correction` of its pull request, else a `task`. Contract and job no longer differ by it (spec Agenten 9); the
     * flow tests name runs by it until the start actions go (spec Agenten 4.2).
     */
    public function step(): string
    {
        return match (true) {
            $this->type === RunType::Review => 'review',
            $this->wokeBy('comment') => 'comment',
            $this->wokeBy('pull_request', 'conflict') => 'conflict',
            $this->wokeBy('pull_request') => 'correction',
            default => 'task',
        };
    }

    /**
     * Whether one of its causes is of the kind and, with reasons, of one of them (a `pull_request` from `ci`, `review` or
     * `conflict`): until the prompt of spec Agenten 7 tells the situation, the start actions tell work apart by it (WEBU-116).
     */
    public function wokeBy(string $kind, string ...$reasons): bool
    {
        foreach ($this->causes as $cause) {
            if ($cause['kind'] === $kind && ($reasons === [] || in_array($cause['reason'] ?? null, $reasons, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The runs that change code (`codes()`).
     *
     * @param  Builder<AgentRun>  $query
     */
    public function scopeCoding(Builder $query): void
    {
        $query->where('agent_runs.type', RunType::Work->value)->where('agent_runs.light', false);
    }

    /**
     * The runs `wokeBy()` the kind (and one of the reasons).
     *
     * @param  Builder<AgentRun>  $query
     */
    public function scopeWokeBy(Builder $query, string $kind, string ...$reasons): void
    {
        $query->where(function (Builder $query) use ($kind, $reasons): void {
            foreach ($reasons === [] ? [null] : $reasons as $reason) {
                $query->orWhereJsonContains('agent_runs.causes', $reason === null ? ['kind' => $kind] : ['kind' => $kind, 'reason' => $reason]);
            }
        });
    }

    /** Whether werkbuch gives up on it: past its limit and one more lease without a result. */
    public function pastLimit(): bool
    {
        $deadline = $this->deadline();

        return $deadline !== null && $deadline->addSeconds(Protocol::LEASE_SECONDS)->isPast();
    }

    /** @return BelongsTo<User, $this> */
    public function bot(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bot_id');
    }

    /** @return BelongsTo<Runner, $this> */
    public function runner(): BelongsTo
    {
        return $this->belongsTo(Runner::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<WorkItem, $this> */
    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    /** @return BelongsTo<AgentThread, $this> */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(AgentThread::class, 'thread_id');
    }

    /** @return HasMany<AgentRunEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AgentRunEvent::class, 'run_id');
    }
}
