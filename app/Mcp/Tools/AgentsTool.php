<?php

namespace App\Mcp\Tools;

use App\Actions\AgentRuns\GetRun;
use App\Actions\AgentRuns\ListRunEvents;
use App\Actions\AgentRuns\ListRuns;
use App\Actions\Agents\GetAgentConfig;
use App\Actions\Agents\GetProjectAgents;
use App\Actions\Agents\ListAgentRules;
use App\Actions\Agents\ListProjectVariables;
use App\Actions\GitHub\GetCiJobLog;
use App\Actions\GitHub\GetGitHub;
use App\Actions\GitHub\GetProjectRepository;
use App\Actions\GitHub\ListCiJobHistory;
use App\Actions\GitHub\ListEnvironmentKeys;
use App\Actions\McpServers\ListMcpServers;
use App\Actions\McpServers\ListProjectMcpServers;
use App\Actions\Runners\GetRunner;
use App\Actions\Runners\ListRunners;
use App\Http\Resources\AgentConfigResource;
use App\Http\Resources\AgentProjectSettingsResource;
use App\Http\Resources\AgentRuleResource;
use App\Http\Resources\AgentRunEventResource;
use App\Http\Resources\AgentRunResource;
use App\Http\Resources\GitHubResource;
use App\Http\Resources\McpServerResource;
use App\Http\Resources\ProjectMcpServerResource;
use App\Http\Resources\ProjectRepositoryResource;
use App\Http\Resources\ProjectVariableResource;
use App\Http\Resources\RunnerResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ReadTool;
use App\Mcp\Support\ToolSchema;
use App\Models\AgentRun;
use App\Models\McpServer;
use App\Models\ProjectRepository;
use App\Models\ProjectVariable;
use App\Models\Runner;
use App\Models\User;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `agents` (WEBU-20, A482): one tool for runners, the agent configuration of bots, the runs of agents and the GitHub app
 * with the repos of projects (WEBU-24, A518), as `organization` is one for the catalogs. Runners and configurations are the org admins'; runs read who sees their
 * project. Never a token.
 */
#[IsReadOnly]
#[IsOpenWorld(false)]
final class AgentsTool extends ReadTool
{
    protected string $name = 'agents';

    protected string $title = 'Agents';

    protected string $description = 'Reads runners, agent configurations, MCP servers (org admins), runs with their logs (who sees the project), GitHub, repo, CI logs, MCP servers, variables and agent settings of a project, working rules.';

    protected function actions(): array
    {
        $runners = ToolSchema::list(ListRunners::spec());
        $runs = ToolSchema::list(ListRuns::spec());
        $events = ToolSchema::list(ListRunEvents::spec());
        $mcp = ToolSchema::list(ListMcpServers::spec());
        $runner = ['runner' => ToolSchema::reference('runner')];
        $run = ['run' => ToolSchema::reference('run')];

        return [
            new McpAction(
                name: 'list-runners',
                summary: 'A page of the runners.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListRunners::run($actor, $args->query(array_keys($runners))), RunnerResource::class),
                parameters: $runners,
                twin: 'GET runners',
            ),
            new McpAction(
                name: 'get-runner',
                summary: 'One runner with its places, load, CLIs and equipment.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new RunnerResource(GetRunner::run($actor, self::runner($args))->load('busyRuns'))),
                parameters: $runner,
                required: ['runner'],
                twin: 'GET runners/{runner}',
            ),
            new McpAction(
                name: 'list-runs',
                summary: 'A page of the runs, newest first; `filter.work_item_id` or `filter.runner_id` narrows them.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListRuns::run($actor, $args->query(array_keys($runs))), AgentRunResource::class),
                parameters: $runs,
                twin: 'GET runs',
            ),
            new McpAction(
                name: 'get-run',
                summary: 'One run.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new AgentRunResource(GetRun::run($actor, self::run($args)))),
                parameters: $run,
                required: ['run'],
                twin: 'GET runs/{run}',
            ),
            new McpAction(
                name: 'run-events',
                summary: 'The log of a run in the order it came.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListRunEvents::run($actor, self::run($args), $args->query(array_keys($events))), AgentRunEventResource::class),
                parameters: [...$run, ...$events],
                required: ['run'],
                twin: 'GET runs/{run}/events',
            ),
            new McpAction(
                name: 'get-config',
                summary: 'The agent configuration of a bot.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new AgentConfigResource(GetAgentConfig::run($actor, self::bot($args)))),
                parameters: ['bot' => ToolSchema::reference('user')],
                required: ['bot'],
                twin: 'GET bots/{user}/agent',
                path: ['user' => 'bot'],
            ),
            new McpAction(
                name: 'list-mcp-servers',
                summary: 'A page of the MCP servers, without address, arguments or values.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListMcpServers::run($actor, $args->query(array_keys($mcp))), McpServerResource::class),
                parameters: $mcp,
                twin: 'GET mcp-servers',
            ),
            new McpAction(
                name: 'list-project-mcp-servers',
                summary: 'The MCP servers of a project with `enabled`.',
                run: fn (Actor $actor, McpArguments $args): McpResult => self::projectMcpServers(ListProjectMcpServers::run($actor, References::project($args->reference('project')))),
                parameters: ['project' => ToolSchema::reference('project')],
                required: ['project'],
                twin: 'GET projects/{project}/mcp-servers',
            ),
            new McpAction(
                name: 'list-project-variables',
                summary: 'The names of the variables of a project; never a value.',
                run: fn (Actor $actor, McpArguments $args): McpResult => self::projectVariables(ListProjectVariables::run($actor, References::project($args->reference('project')))),
                parameters: ['project' => ToolSchema::reference('project')],
                required: ['project'],
                twin: 'GET projects/{project}/variables',
            ),
            new McpAction(
                name: 'get-github',
                summary: 'The GitHub apps (one per account), installations and repos with their project; never a key.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::body(['data' => (new GitHubResource(GetGitHub::run($actor)))->resolve(request())]),
                twin: 'GET github',
            ),
            new McpAction(
                name: 'get-repository',
                summary: 'The repo of a project with base branch, ruleset hint and merge guard; `data` null without one.',
                run: fn (Actor $actor, McpArguments $args): McpResult => self::repository(GetProjectRepository::run($actor, References::project($args->reference('project')))),
                parameters: ['project' => ToolSchema::reference('project')],
                required: ['project'],
                twin: 'GET projects/{project}/repository',
            ),
            new McpAction(
                name: 'ci-job-log',
                summary: 'A CI job of the repo of a project (`job`: its ID at GitHub, the one of its check run) with its failed steps and the end of its log.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::body(['data' => GetCiJobLog::run($actor, References::project($args->reference('project')), $args->reference('job'))]),
                parameters: ['project' => ToolSchema::reference('project'), 'job' => ToolSchema::reference('job')],
                required: ['project', 'job'],
                twin: 'GET projects/{project}/ci/jobs/{job}/log',
            ),
            new McpAction(
                name: 'ci-job-history',
                summary: 'A CI job in the newest runs of its workflow at its branch, every attempt a row: red and green at one commit is a flaky test.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::body(['data' => ListCiJobHistory::run($actor, References::project($args->reference('project')), $args->reference('job'))]),
                parameters: ['project' => ToolSchema::reference('project'), 'job' => ToolSchema::reference('job')],
                required: ['project', 'job'],
                twin: 'GET projects/{project}/ci/jobs/{job}/history',
            ),
            new McpAction(
                name: 'ci-environment',
                summary: 'The names of the secrets and variables of a GitHub environment of the repo of a project (`production`), never a value: which keys are missing.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::body(['data' => ListEnvironmentKeys::run($actor, References::project($args->reference('project')), $args->reference('environment'))]),
                parameters: ['project' => ToolSchema::reference('project'), 'environment' => ToolSchema::reference('environment')],
                required: ['project', 'environment'],
                twin: 'GET projects/{project}/ci/environments/{environment}',
            ),
            new McpAction(
                name: 'list-rules',
                summary: 'The working rules of the organization per kind of run, each with the contract of the kind.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::body(['data' => AgentRuleResource::collection(ListAgentRules::run($actor))->resolve(request())]),
                twin: 'GET agent-rules',
            ),
            new McpAction(
                name: 'get-project-agents',
                summary: 'The agent settings of a project: review agent, text for agents, models, brakes, switches.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new AgentProjectSettingsResource(GetProjectAgents::run($actor, References::project($args->reference('project'))))),
                parameters: ['project' => ToolSchema::reference('project')],
                required: ['project'],
                twin: 'GET projects/{project}/agents',
            ),
        ];
    }

    /** The repo of a project as REST answers it: `{data}`, null without one. */
    public static function repository(?ProjectRepository $link): McpResult
    {
        return McpResult::body(['data' => $link === null ? null : (new ProjectRepositoryResource($link))->resolve(request())]);
    }

    /**
     * The MCP servers of a project as REST answers them: `{data}`.
     *
     * @param  iterable<McpServer>  $servers
     */
    public static function projectMcpServers(iterable $servers): McpResult
    {
        return McpResult::body(['data' => ProjectMcpServerResource::collection($servers)->resolve(request())]);
    }

    /**
     * The variables of a project as REST answers them: `{data}` with the names.
     *
     * @param  iterable<ProjectVariable>  $variables
     */
    public static function projectVariables(iterable $variables): McpResult
    {
        return McpResult::body(['data' => ProjectVariableResource::collection($variables)->resolve(request())]);
    }

    public static function mcpServer(McpArguments $args): McpServer
    {
        return References::ulid(McpServer::class, $args->reference('mcp_server'));
    }

    /**
     * The answer of resuming a strand as REST gives it: `{data: {run, braked}}`.
     *
     * @param  array{run: AgentRun|null, braked: bool}  $resumed
     */
    public static function resumed(array $resumed): McpResult
    {
        return McpResult::body(['data' => [
            'run' => $resumed['run'] === null ? null : (new AgentRunResource($resumed['run']->load('runner')))->resolve(request()),
            'braked' => $resumed['braked'],
        ]]);
    }

    public static function runner(McpArguments $args): Runner
    {
        return References::ulid(Runner::class, $args->reference('runner'));
    }

    public static function run(McpArguments $args): AgentRun
    {
        return References::ulid(AgentRun::class, $args->reference('run'));
    }

    public static function bot(McpArguments $args): User
    {
        return References::ulid(User::class, $args->reference('bot'));
    }
}
