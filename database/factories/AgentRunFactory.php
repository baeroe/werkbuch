<?php

namespace Database\Factories;

use App\Domain\Agents\AgentCli;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Models\AgentConfig;
use App\Models\AgentRun;
use App\Models\Runner;
use App\Models\WorkItem;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * A queued `task` of a new item for the bot the caller names, with Claude Code and Sonnet. No events, no token.
 *
 * @extends Factory<AgentRun>
 */
class AgentRunFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bot_id' => fn () => AgentConfig::factory()->create()->bot_id,
            'type' => RunType::Work,
            'causes' => [['kind' => 'assigned']],
            // reviews run light, as StartReview queues them
            'light' => fn (array $attributes) => in_array($attributes['type'], [RunType::Review, 'review'], true),
            'status' => RunStatus::Queued,
            'cli' => AgentCli::Claude,
            'model' => 'sonnet',
            'model_source' => 'default',
            'work_item_id' => WorkItem::factory(),
            'project_id' => fn (array $attributes) => WorkItem::query()->whereKey((string) $attributes['work_item_id'])->firstOrFail()->project_id,
            'context' => [],
            'attempt' => 1,
        ];
    }

    /**
     * A run woken for what the tests call a step (`Tests\Support\AgentWorld::step()`: `task`, `correction`, `conflict`,
     * `comment`, `review`): its kind, causes and whether it runs light.
     */
    public function step(string $step): static
    {
        $pr = fn (string $reason) => [['kind' => 'pull_request', 'reason' => $reason, 'pr_number' => null, 'head_sha' => null]];

        return $this->state(match ($step) {
            'review' => ['type' => RunType::Review, 'causes' => [], 'light' => true],
            'comment' => ['type' => RunType::Work, 'causes' => [['kind' => 'comment', 'comment_ids' => []]], 'light' => true],
            'conflict' => ['type' => RunType::Work, 'causes' => $pr('conflict'), 'light' => false],
            'correction' => ['type' => RunType::Work, 'causes' => $pr('ci'), 'light' => false],
            default => ['type' => RunType::Work, 'causes' => [['kind' => 'assigned']], 'light' => false],
        });
    }

    /** Running on the runner since the moment given (now without one), its lease a minute from then. */
    public function running(Runner $runner, ?DateTimeInterface $since = null): static
    {
        return $this->state(fn () => [
            'status' => RunStatus::Running,
            'runner_id' => $runner->id,
            'started_at' => $since ?? now(),
            'lease_expires_at' => Carbon::instance($since ?? now())->addMinute(),
        ]);
    }
}
