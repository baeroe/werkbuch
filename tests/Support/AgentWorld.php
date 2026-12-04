<?php

namespace Tests\Support;

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\Agents\StartTask;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\Agents\Protocol;
use App\Domain\Workflow\AgentStep;
use App\Models\AgentConfig;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\Runner;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\RunTokens;

/**
 * Agents, runners and runs for the tests of WEBU-20: an agent is a bot of a person with an agent configuration that is
 * switched on, a member of the projects named; a runner with a known token; a run with the token of its run.
 */
final class AgentWorld
{
    /**
     * A bot with an agent configuration switched on, member of the projects.
     *
     * @param  array<string, mixed>  $config  attributes of the configuration
     */
    public static function agent(array $projects = [], array $config = [], string $name = 'Kira'): User
    {
        $bot = User::factory()->bot(User::factory()->create())->create(['name' => $name]);
        AgentConfig::factory()->create(['bot_id' => $bot->id, ...$config]);

        foreach ($projects as $project) {
            app(RoleAssignments::class)->setProjectRole($bot, $project, ProjectRole::Member);
        }

        return $bot;
    }

    /**
     * A runner whose token is the one answered with it.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: Runner, 1: string}
     */
    public static function runner(array $attributes = []): array
    {
        $token = Runner::newToken();

        return [Runner::factory()->withToken($token)->create($attributes), $token];
    }

    /**
     * A queued run of the agent for the step (`AgentRunFactory::step()`) at a new item of the project (or the item given).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function run(User $agent, Project|WorkItem $at, string $step = 'task', array $attributes = []): AgentRun
    {
        $item = $at instanceof WorkItem ? $at : WorkItem::factory()->create(['project_id' => $at->id]);

        return AgentRun::factory()->step($step)->create(['bot_id' => $agent->id, 'work_item_id' => $item->id, 'project_id' => $item->project_id, ...$attributes]);
    }

    /**
     * An epic the bot works through by rule A, as a strand of before WEBU-71 began it (one strand, one branch, one PR
     * for all children; such strands run to their end): the epic is the bot's, the strand at it, the task of its first
     * child queued. Without events: the assignment was long ago.
     */
    public static function ruleAEpic(User $bot, WorkItem $epic): AgentThread
    {
        $epic->forceFill(['assignee_id' => $bot->id])->save();
        $repo = AgentFlow::repositoryOf($epic->project_id);
        $thread = AgentThread::factory()->create([
            'bot_id' => $bot->id, 'work_item_id' => $epic->id, 'repository_github_id' => $repo?->repository->github_id,
            'base_branch' => $repo?->base_branch, 'branch' => AgentThread::branchFor($epic),
        ]);
        $first = StartTask::nextChild($thread, $epic, $bot);
        if ($first !== null) {
            StartTask::enqueue(Actor::system($bot, 'test'), $bot, $thread, $first, null);
        }

        return $thread;
    }

    /**
     * The agent sets the state of an item in its session, as through the token of its run (spec Agenten 7.1): the event
     * names the run. The run as claimed (the array of the protocol), as a model or by its ID.
     *
     * @param  array<string, mixed>|AgentRun|string  $run
     */
    public static function sets(array|AgentRun|string $run, WorkItem $item, string $stateId): void
    {
        $run = $run instanceof AgentRun ? $run : AgentRun::query()->findOrFail(is_array($run) ? $run['id'] : $run);
        $token = PersonalAccessToken::query()->where('agent_run_id', $run->id)->latest('id')->first();
        UpdateWorkItem::run(new Actor($run->bot, Actor::VIA_API, token: $token), $item->fresh() ?? $item, ['state_id' => $stateId]);
    }

    /**
     * The agent begins as its contract says (spec Agenten 9.2): work with a place to write sets its ticket to `working`;
     * werkbuch moves nothing at the start (7.1). Answers the run as claimed.
     *
     * @param  array<string, mixed>|null  $run
     * @return array<string, mixed>|null
     */
    public static function begins(?array $run): ?array
    {
        $item = $run !== null && $run['type'] === 'work' && ! $run['light'] && $run['item'] !== null ? WorkItem::query()->find($run['item']['id']) : null;
        $working = $item === null ? null : Workflow::query()->find($item->project->workflow_id)?->agentState(AgentStep::Working);
        if ($item !== null && $working !== null && $item->state_id !== $working) {
            self::sets($run, $item, $working);
        }

        return $run;
    }

    /** The plain text of a new token of the run. */
    public static function token(AgentRun $run): string
    {
        return RunTokens::issue($run);
    }

    /**
     * The headers of the runner protocol with the token of the runner.
     *
     * @return array<string, string>
     */
    public static function headers(string $token, int $protocol = Protocol::VERSION, string $version = '0.3.2'): array
    {
        return ['Authorization' => "Bearer {$token}", 'X-Werkbuch-Protocol' => (string) $protocol, 'X-Werkbuch-Runner-Version' => $version];
    }
}
