<?php

namespace App\OpenApi;

use App\Actions\Agents\SaveAgentRule;
use App\Actions\Agents\SaveProjectAgents;
use App\Actions\Agents\SetProjectVariables;
use App\Actions\Runners\UpdateRunner;
use App\Domain\Agents\AgentCli;
use App\Domain\Agents\AgentModel;
use App\Domain\Agents\AgentRole;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\McpServer;
use App\Models\Runner;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Support\CatalogInput;
use App\Support\McpServerInput;

/**
 * The hand-written bodies and answers of runners, the agent configuration of bots and the runs of agents (WEBU-20), and
 * the parts of their resources Scramble cannot read (`Components`). Plain JSON Schema (OpenAPI 3.1). The bodies are
 * open (`x-werkbuch-open`): the actions pass over keys they do not know (K2), the keys of an answer sent back too.
 */
final class AgentSchemas
{
    private const ULID = PathParameters::ULID;

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function object(string $description, array $properties, array $required = [], bool $open = true): array
    {
        return array_filter([
            'type' => 'object',
            'description' => $description,
            'x-werkbuch-open' => $open ?: null,
            'properties' => $properties,
            'required' => $required ?: null,
        ], fn (mixed $value) => $value !== null && $value !== '');
    }

    /** @return array<string, mixed> */
    private static function places(string $description): array
    {
        $slot = ['type' => 'integer', 'minimum' => 0, 'maximum' => Runner::MAX_SLOTS];

        return self::object($description, ['total' => $slot, 'per_repo' => $slot, 'light' => $slot], ['total', 'per_repo', 'light'], false);
    }

    /** @return array<string, mixed> */
    private static function models(): array
    {
        $all = array_values(array_unique(array_merge(...array_map(fn (AgentCli $cli) => $cli->models(), AgentCli::cases()))));

        return ['type' => 'string', 'enum' => $all, 'description' => 'A model of the list of the CLI: '.implode('; ', array_map(fn (AgentCli $cli) => "`{$cli->value}`: ".implode(', ', $cli->models()), AgentCli::cases())).'.'];
    }

    /**
     * `PATCH /runners/{runner}`.
     *
     * @return array<string, mixed>
     */
    public static function runner(): array
    {
        $slot = ['type' => 'integer', 'minimum' => 1, 'maximum' => Runner::MAX_SLOTS];

        return self::object('Only the keys sent change (`'.implode('`, `', UpdateRunner::FIELDS).'`); every error in one 422.', [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Runner::NAME_MAX, 'description' => 'Trimmed; no other active runner may have it (in any case).'],
            'slots' => self::object('The places as a whole: code runs in all and per repo (at most all), light runs (`review`, `comment`) apart.', [
                'total' => $slot, 'per_repo' => $slot, 'light' => $slot,
            ], ['total', 'per_repo', 'light'], false),
            'usage_limit' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 100, 'description' => 'From this percent of the Claude subscription (session or week) no new `claude` runs; `null` none.'],
        ]);
    }

    /**
     * `POST /mcp-servers`, `PUT /mcp-servers/{mcpServer}` (WEBU-129, spec MCP-Server 4).
     *
     * @return array<string, mixed>
     */
    public static function mcpServer(): array
    {
        $values = fn (string $what) => ['type' => 'array', 'maxItems' => McpServerInput::MAX_VALUES, 'description' => "The {$what}, names unique.",
            'items' => self::object('', ['name' => ['type' => 'string', 'maxLength' => 100], 'value' => ['type' => ['string', 'null'], 'maxLength' => McpServerInput::VALUE_MAX]], ['name'], false)];

        return self::object('The server as a whole: `name`, `slug`, `kind`, `active` and the keys of its kind (`http`: `url`, `headers`; `local`: `command`, `args`, `env`); a key of the other kind is refused. A value left empty (`null`, `\'\'`) keeps the stored one of its name while `url` or `command` stays. Every error in one 422.', [
            'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => CatalogInput::NAME_MAX],
            'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]{1,'.McpServerInput::SLUG_MAX.'}$', 'description' => 'Unique; the name of the server for the agent. Not `werkbuch` or `werkbuch-…`.'],
            'kind' => ['type' => 'string', 'enum' => [McpServer::HTTP, McpServer::LOCAL], 'description' => 'Fixed once created.'],
            'active' => ['type' => 'boolean'],
            'url' => ['type' => ['string', 'null'], 'maxLength' => McpServerInput::URL_MAX, 'description' => 'An `http` or `https` address without user or password, not this instance.'],
            'headers' => [...$values('headers (RFC 9110 names, in any case)'), 'type' => ['array', 'null']],
            'command' => ['type' => ['string', 'null'], 'maxLength' => McpServerInput::COMMAND_MAX, 'description' => 'A program in the PATH of the runner or a path, no blanks.'],
            'args' => ['type' => ['array', 'null'], 'maxItems' => McpServerInput::MAX_ARGS, 'items' => ['type' => 'string', 'maxLength' => McpServerInput::ARG_MAX], 'description' => 'Each passed as it is, no shell.'],
            'env' => [...$values('environment variables (POSIX names)'), 'type' => ['array', 'null']],
        ], ['name', 'slug', 'kind', 'active']);
    }

    /**
     * `POST /skills` (WEBU-166, spec Skills 4).
     *
     * @return array<string, mixed>
     */
    public static function skill(): array
    {
        return self::object('A new skill, its version 1. Every error in one 422.', [
            'name' => ['type' => 'string', 'pattern' => '^[a-z0-9-]{1,'.Skill::NAME_MAX.'}$', 'description' => 'Unique; how a prompt names it. Fixed once created.'],
            ...self::skillFields(),
        ], ['name', 'description', 'body']);
    }

    /**
     * `PATCH /skills/{skill}` (WEBU-166).
     *
     * @return array<string, mixed>
     */
    public static function skillPatch(): array
    {
        return self::object('Only the keys sent change; a new `description` or `body` is the next version, `active` alone none. Every error in one 422.', [
            'name' => ['type' => 'string', 'description' => 'Fixed: only the name it has.'],
            ...self::skillFields(),
        ]);
    }

    /**
     * `POST /skill-proposals` (WEBU-168, spec Skills 5): an agent in a run of the kind work, or an org admin.
     *
     * @return array<string, mixed>
     */
    public static function skillProposal(): array
    {
        $fields = self::skillFields();

        return self::object('A new skill (`name`) or a new description and text of one switched on in the project of the run (`skill_id`), with the reason. Every error in one 422.', [
            'skill_id' => ['type' => 'string', 'pattern' => self::ULID, 'description' => 'The skill it changes; not together with `name`.'],
            'name' => ['type' => 'string', 'pattern' => '^[a-z0-9-]{1,'.Skill::NAME_MAX.'}$', 'description' => 'The name of a new skill; not together with `skill_id`.'],
            'description' => $fields['description'],
            'body' => $fields['body'],
            'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => SkillProposal::REASON_MAX, 'description' => 'Why, in one or two sentences.'],
        ], ['description', 'body', 'reason']);
    }

    /**
     * `POST /skill-proposals/{skillProposal}/approve` (WEBU-168).
     *
     * @return array<string, mixed>
     */
    public static function skillProposalApproval(): array
    {
        $fields = self::skillFields();

        return self::object('Without a key the proposal becomes the version as it is; `description` or `body` take it over with changes of the admin.', [
            'description' => $fields['description'],
            'body' => $fields['body'],
        ]);
    }

    /**
     * `POST /skill-proposals/{skillProposal}/reject` (WEBU-168).
     *
     * @return array<string, mixed>
     */
    public static function skillProposalRejection(): array
    {
        return self::object('The reason, which goes as a comment to the item the proposal came from.', [
            'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => SkillProposal::REASON_MAX, 'description' => 'Why not.'],
        ], ['reason']);
    }

    /** @return array<string, array<string, mixed>> */
    private static function skillFields(): array
    {
        return [
            'description' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::DESCRIPTION_MAX, 'description' => 'When an agent needs it.'],
            'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Skill::BODY_MAX, 'description' => 'The text in Markdown.'],
            'active' => ['type' => 'boolean', 'description' => 'By default `true`; counts from the next run.'],
        ];
    }

    /**
     * `GET`, `PUT /projects/{project}/mcp-servers` (the answer, WEBU-130).
     *
     * @return array<string, mixed>
     */
    public static function projectMcpServers(): array
    {
        return self::object('Every active MCP server and every one switched on in the project, by name.', ['data' => ['type' => 'array', 'items' => self::object('An MCP server as the admins of a project see it.', [
            'id' => ['type' => 'string', 'pattern' => self::ULID],
            'name' => ['type' => 'string'],
            'slug' => ['type' => 'string', 'description' => 'The name of the server for the agent.'],
            'kind' => ['type' => 'string', 'enum' => [McpServer::HTTP, McpServer::LOCAL]],
            'host' => ['type' => ['string', 'null'], 'description' => 'The host of the address (`http`).'],
            'command' => ['type' => ['string', 'null'], 'description' => 'The command (`local`).'],
            'active' => ['type' => 'boolean', 'description' => 'Switched on in the organization; runs get only active servers.'],
            'enabled' => ['type' => 'boolean', 'description' => 'Switched on in this project.'],
        ], ['id', 'name', 'slug', 'kind', 'host', 'command', 'active', 'enabled'], false)]], ['data'], false);
    }

    /**
     * `PUT /projects/{project}/mcp-servers` (the body, WEBU-130).
     *
     * @return array<string, mixed>
     */
    public static function projectMcpServersBody(): array
    {
        return self::object('The servers the project switches on, as a whole; org admins only.', [
            'mcp_server_ids' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => self::ULID], 'description' => 'Every server switched on, each once; empty for none.'],
        ], ['mcp_server_ids']);
    }

    /**
     * `GET`, `PUT /projects/{project}/skills` (the answer, WEBU-167).
     *
     * @return array<string, mixed>
     */
    public static function projectSkills(): array
    {
        return self::object('Every active skill and every one switched on in the project, by name, without the text.', ['data' => ['type' => 'array', 'items' => self::object('A skill as the admins of a project see it.', [
            'id' => ['type' => 'string', 'pattern' => self::ULID],
            'name' => ['type' => 'string', 'description' => 'How a prompt names it.'],
            'description' => ['type' => 'string', 'description' => 'When an agent needs it; every run of the project reads it.'],
            'version' => ['type' => 'integer', 'description' => 'The valid version.'],
            'active' => ['type' => 'boolean', 'description' => 'Switched on in the organization; runs get only active skills.'],
            'enabled' => ['type' => 'boolean', 'description' => 'Switched on in this project.'],
        ], ['id', 'name', 'description', 'version', 'active', 'enabled'], false)]], ['data'], false);
    }

    /**
     * `PUT /projects/{project}/skills` (the body, WEBU-167).
     *
     * @return array<string, mixed>
     */
    public static function projectSkillsBody(): array
    {
        return self::object('The skills the project switches on, as a whole; org admins and the admins of the project.', [
            'skill_ids' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => self::ULID], 'description' => 'Every skill switched on, each once; empty for none.'],
        ], ['skill_ids']);
    }

    /**
     * The variables of a project by name (`GET|PUT /projects/{project}/variables`, WEBU-176): never a value.
     *
     * @return array<string, mixed>
     */
    public static function projectVariables(): array
    {
        return self::object('The variables of the project by name; never a value.', ['data' => ['type' => 'array', 'items' => self::object('A variable of the project.', [
            'name' => ['type' => 'string'],
        ], ['name'], false)]], ['data'], false);
    }

    /**
     * `PUT /projects/{project}/variables` (the body, WEBU-176).
     *
     * @return array<string, mixed>
     */
    public static function projectVariablesBody(): array
    {
        return self::object('The variables of the project as a whole; the setup and stop commands of a worktree get them. A value left empty (`null`, `\'\'`) keeps the stored one of its name; a name without a stored value needs one. Every error in one 422.', [
            'variables' => ['type' => 'array', 'maxItems' => SetProjectVariables::MAX, 'description' => 'Every variable, names unique; empty for none.',
                'items' => self::object('', [
                    'name' => ['type' => 'string', 'pattern' => '^[A-Za-z_][A-Za-z0-9_]*$', 'maxLength' => SetProjectVariables::NAME_MAX, 'description' => 'Not `WERKBUCH_…` or `GIT_…`.'],
                    'value' => ['type' => ['string', 'null'], 'maxLength' => SetProjectVariables::VALUE_MAX],
                ], ['name'], false)],
        ], ['variables']);
    }

    /**
     * The answer of resuming the strand of an item (`POST /work-items/{item}/agent/resume`, WEBU-28).
     *
     * @return array<string, mixed>
     */
    public static function resumed(): array
    {
        return self::object('The strand goes on.', ['data' => self::object('', [
            'run' => ['anyOf' => [['$ref' => '#/components/schemas/AgentRunResource'], ['type' => 'null']], 'description' => 'The correction it queued; `null` when the strand stopped at its brake.'],
            'braked' => ['type' => 'boolean', 'description' => 'The brakes keep counting: the strand reached its brake and paused again.'],
        ], ['run', 'braked'], false)], ['data'], false);
    }

    /**
     * The answer of revoking a runner.
     *
     * @return array<string, mixed>
     */
    public static function revoked(): array
    {
        return self::object('The runner is revoked.', ['canceled' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many of its runs ended as canceled.']], ['canceled'], false);
    }

    /**
     * The efforts of Claude Code per kind of run (WEBU-66), in the bodies of a bot and a project.
     *
     * @return array<string, mixed>
     */
    public static function efforts(): array
    {
        return ['type' => ['object', 'array', 'null'], 'maxItems' => 0, 'propertyNames' => ['enum' => RunType::VALUES], 'additionalProperties' => ['enum' => AgentCli::Claude->efforts()], 'description' => 'Effort of `claude` per kind of run; left out it stays.'];
    }

    /**
     * `PUT /bots/{user}/agent`.
     *
     * @return array<string, mixed>
     */
    public static function agentConfig(): array
    {
        return self::object('The configuration as a whole; every error comes in one 422.', [
            'enabled' => ['type' => 'boolean', 'description' => 'Whether the bot works as an agent; on needs an active bot with a responsible person, not the default bot.'],
            'role' => ['type' => 'string', 'enum' => AgentRole::VALUES, 'description' => 'One `manager` at most.'],
            'runner_ids' => ['type' => 'array', 'items' => ['type' => 'string', 'pattern' => self::ULID], 'description' => 'The runner pool: active runners; empty: all.'],
            'cli' => ['type' => 'string', 'enum' => AgentCli::VALUES],
            'model' => [...self::models(), 'description' => 'The default model, one of the CLI.'],
            'models' => ['type' => ['object', 'array'], 'maxItems' => 0, 'propertyNames' => ['enum' => RunType::VALUES], 'additionalProperties' => [...self::models(), 'description' => 'As `model`.'], 'description' => 'A model per kind of run; a kind left out takes `model`. An empty map may come as `[]`.'],
            'effort' => ['type' => ['string', 'null'], 'enum' => [...AgentCli::Claude->efforts(), null], 'description' => 'Effort of `claude`; `null`: the CLI\'s. Left out it stays.'],
            'efforts' => ['$ref' => '#/components/schemas/Efforts'],
            'instructions' => ['type' => ['string', 'null'], 'maxLength' => SaveAgentRule::BODY_MAX, 'description' => 'Markdown; empty: none. Left out it stays.'],
            'bot_id' => ['type' => 'string', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'updated_at' => ['type' => ['string', 'null'], 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
        ], ['enabled', 'runner_ids', 'cli', 'model', 'models']);
    }

    /**
     * One working rule (spec 7.3, 10.5) as it is answered.
     *
     * @return array<string, mixed>
     */
    private static function ruleOut(): array
    {
        return self::object('The working rules of the organization for a kind of run.', [
            'type' => ['type' => 'string', 'enum' => RunType::VALUES],
            'body' => ['type' => 'string', 'description' => 'Markdown; the standard of werkbuch in the language of the organization while nobody changed it.'],
            'standard' => ['type' => 'boolean', 'description' => 'Whether the text is the standard (a new standard of a release reaches it).'],
            'contract' => ['type' => 'string', 'description' => 'The contract of the kind, fixed in code and first in every prompt; read only.'],
            'standard_body' => ['type' => 'string', 'description' => 'The standard of werkbuch for the kind in the language of the organization; what `null` restores.'],
        ], ['type', 'body', 'standard', 'contract', 'standard_body'], false);
    }

    /**
     * `GET /agent-rules`.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return self::object('The rules of every kind of run, in the order of the kinds.', ['data' => ['type' => 'array', 'items' => self::ruleOut()]], ['data'], false);
    }

    /**
     * `PUT /agent-rules/{kind}` (the answer).
     *
     * @return array<string, mixed>
     */
    public static function rule(): array
    {
        return self::object('The rules of the kind after the change.', ['data' => self::ruleOut()], ['data'], false);
    }

    /**
     * `PUT /agent-rules/{kind}` (the body).
     *
     * @return array<string, mixed>
     */
    public static function ruleBody(): array
    {
        return self::object('The rules of the kind; org admins write.', [
            'body' => ['type' => ['string', 'null'], 'maxLength' => SaveAgentRule::BODY_MAX, 'description' => 'Markdown; `null` or empty restores the standard.'],
            'type' => ['type' => 'string', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'standard' => ['type' => 'boolean', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'contract' => ['type' => 'string', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'standard_body' => ['type' => 'string', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
        ], SaveAgentRule::FIELDS);
    }

    /**
     * `PUT /projects/{project}/agents`.
     *
     * @return array<string, mixed>
     */
    public static function projectAgents(): array
    {
        $text = fn (int $max, string $what) => ['type' => ['string', 'null'], 'maxLength' => $max, 'description' => $what];
        $brake = fn (string $what) => ['type' => 'integer', 'minimum' => 1, 'maximum' => Brakes::MAX, 'description' => $what];
        $model = ['type' => 'string', 'enum' => AgentModel::values()];

        return self::object('The agent settings of the project as a whole; its admins write.', [
            'review_bot_id' => ['type' => ['string', 'null'], 'pattern' => self::ULID, 'description' => 'The review agent, a bot with a responsible person that may edit items; `null`: the bot of the strand, PRs of persons get none.'],
            'instructions' => $text(SaveProjectAgents::TEXT_MAX, 'Markdown for every run of the project, after the rules and the type guidance.'),
            'models' => ['type' => ['object', 'array'], 'maxItems' => 0, 'propertyNames' => ['enum' => RunType::VALUES], 'additionalProperties' => $model, 'description' => 'A model per kind of run, `cli:model`, used only by agents with that CLI; may be `[]`.'],
            'efforts' => ['$ref' => '#/components/schemas/Efforts'],
            'max_corrections' => $brake('Corrections per strand before it pauses.'),
            'max_conflicts' => $brake('Conflicts per strand before it pauses.'),
            'fresh_correction_session' => ['type' => 'boolean', 'description' => 'Corrections start a new session; left out it stays.'],
            'review_person_prs' => ['type' => 'boolean', 'description' => 'Whether PRs of persons get a review.'],
            'comment_on_pr' => ['type' => 'boolean', 'description' => 'Whether the app comments linked items at a PR.'],
            'merge_method' => ['type' => 'string', 'enum' => AgentProjectSettings::MERGE_METHODS],
            'merge_up_to_date' => ['type' => 'boolean', 'description' => 'Merge only up-to-date PRs.'],
            'setup_command' => $text(SaveProjectAgents::COMMAND_MAX, 'Run after the worktree is made.'),
            'stop_command' => $text(SaveProjectAgents::COMMAND_MAX, 'Run after every code run, e.g. `ddev stop`.'),
            'teardown_command' => $text(SaveProjectAgents::COMMAND_MAX, 'Run before the worktree is removed.'),
            'project_id' => ['type' => 'string', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'steps_complete' => ['type' => 'boolean', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'bots' => ['type' => 'array', 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
            'updated_at' => ['type' => ['string', 'null'], 'readOnly' => true, 'description' => 'Part of the answer; sent back, ignored.'],
        ], array_values(array_diff(SaveProjectAgents::FIELDS, ['efforts', 'fresh_correction_session', 'merge_up_to_date', 'merge_dependabot', 'ticket_base_ci'])));
    }

    /**
     * What Scramble cannot read of the resources, resource → property → schema.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function patches(): array
    {
        $time = ['type' => 'string', 'format' => 'date-time'];
        $nullTime = ['type' => ['string', 'null'], 'format' => 'date-time'];
        $names = ['type' => 'array', 'items' => ['type' => 'string']];
        $window = ['anyOf' => [self::object('A window: used in percent and when it resets.', [
            'percent' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100], 'resets_at' => $nullTime,
        ], ['percent', 'resets_at'], false), ['type' => 'null']]];

        return [
            'RunnerResource' => [
                'os' => ['type' => 'string', 'enum' => ['darwin', 'linux']],
                'arch' => ['type' => 'string', 'enum' => ['arm64', 'amd64']],
                'online' => ['type' => 'boolean', 'description' => 'A contact within the last minute.'],
                'last_seen_at' => $nullTime,
                'slots' => self::places('The places as set in werkbuch.'),
                'slots_used' => self::places('What runs now: code runs in all, of the busiest repo, light runs.'),
                'load' => ['anyOf' => [self::object('The last load the runner sent: percent, sizes in GB.', [
                    'cpu' => ['type' => 'number'], 'gpu' => ['type' => ['number', 'null'], 'description' => '`null` where the system gives no GPU load without root.'],
                    'ram_used' => ['type' => 'number'], 'ram_total' => ['type' => 'number'], 'disk_free' => ['type' => 'number'], 'disk_total' => ['type' => 'number'],
                    'measured_at' => $nullTime,
                ], ['cpu', 'gpu', 'ram_used', 'ram_total', 'disk_free', 'disk_total', 'measured_at'], false), ['type' => 'null']]],
                'clis' => ['type' => 'array', 'description' => 'The CLIs the runner found; a run goes only to a runner with its CLI installed and signed in.', 'items' => self::object('A CLI of the machine.', [
                    'cli' => ['type' => 'string', 'enum' => AgentCli::VALUES], 'installed' => ['type' => 'boolean'], 'version' => ['type' => ['string', 'null']],
                    'logged_in' => ['type' => 'boolean'], 'path' => ['type' => ['string', 'null']],
                ], ['cli', 'installed', 'version', 'logged_in', 'path'], false)],
                'equipment' => ['anyOf' => [self::object('What the harness of the machine offers an agent, as the runner reports it.', [
                    'mcp_servers' => $names, 'skills' => $names, 'plugins' => $names,
                    'werkbuch_access' => [...$names, 'description' => 'MCP servers of the machine that reach werkbuch with a token of their own: a way past the run token.'],
                ], ['mcp_servers', 'skills', 'plugins', 'werkbuch_access'], false), ['type' => 'null']]],
                'usage' => ['anyOf' => [self::object('The used share of the Claude subscription, as the runner last read it from the sign-in of Claude Code.', [
                    'session' => $window, 'week' => $window,
                ], ['session', 'week'], false), ['type' => 'null']], 'description' => '`null` before a runner that reads it reported.'],
                'usage_limit' => ['type' => ['integer', 'null'], 'description' => 'The percent from which it takes no new runs of `claude`; `null` for none.'],
                'over_usage_limit' => ['type' => 'boolean', 'description' => 'The limit holds back new runs of `claude` now.'],
                'created_at' => $nullTime, 'updated_at' => $nullTime,
            ],
            'McpServerResource' => [
                'kind' => ['type' => 'string', 'enum' => [McpServer::HTTP, McpServer::LOCAL]],
                'host' => ['type' => ['string', 'null'], 'description' => 'The host of the address (`http`).'],
                'url' => ['type' => ['string', 'null'], 'description' => 'The whole address (`http`), only in the session of the interface; `null` for every token.'],
                'command' => ['type' => ['string', 'null'], 'description' => 'The command (`local`).'],
                'args' => ['type' => ['array', 'null'], 'items' => ['type' => 'string'], 'description' => 'The arguments (`local`), only in the session of the interface; `null` for every token.'],
                'value_names' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The names of the headers or variables; their values never leave werkbuch but with a run.'],
                'created_at' => $nullTime, 'updated_at' => $nullTime,
            ],
            'RunnerPairingResource' => [
                'code' => ['type' => 'string', 'description' => 'Shown once, in the answer of making it.'],
                'command' => ['type' => 'string', 'description' => 'The command that installs a runner with the code; shown once.'],
                'expires_at' => $time,
                'redeemed_at' => $nullTime,
            ],
            'AgentRunResource' => [
                'type' => ['type' => 'string', 'enum' => RunType::ALL],
                'causes' => ['type' => 'array', 'description' => 'Why it was woken, in the order they came: `assigned`, `pull_request` (`reason` `ci`, `review`, `conflict` and others, `pr_number`, `head_sha`, for a conflict `base_sha` when GitHub named it, for red CI `checks`, its red checks as `<kind>:<id>`), `unblocked`, `comment` (`comment_ids`), `epic`, `unfinished`, `retry` (`run_id` of the run started again), `round` (a round of the manager). Empty for a review.',
                    'items' => ['type' => 'object', 'required' => ['kind'], 'properties' => ['kind' => ['type' => 'string', 'enum' => AgentRun::CAUSES]], 'additionalProperties' => true]],
                'light' => ['type' => 'boolean', 'description' => 'Runs without a place to write: its own pot of places on the runner, no setup or stop command, a throwaway checkout, a reading git token.'],
                'status' => ['type' => 'string', 'enum' => RunStatus::VALUES],
                'waiting_reason' => ['type' => ['string', 'null'], 'enum' => [...AgentRun::WAITING_REASONS, null], 'description' => '`agent_off`: the agent is switched off; `merge_guard`: the guard against an unauthorized merge holds its project; `no_cli`: no runner of the pool has the CLI; `runner_offline`: the runner of its strand is offline (30 minutes, then another takes over); `usage_limit`: the runner it waits for reached its usage limit of the Claude subscription; `retry`: it failed with a transient error and runs again at `retry_at`; `github_unavailable`: GitHub gave no token and it runs again at `retry_at`.'],
                'retries' => ['type' => 'integer', 'description' => 'How often it went back into the queue after a transient error (rate limit, overload, 5xx, no connection), at most 3.'],
                'retry_at' => [...$nullTime, 'description' => 'When a waiting run may start again at the earliest (`retry`, `github_unavailable`).'],
                'cli' => ['type' => 'string', 'enum' => AgentCli::VALUES],
                'model_source' => ['type' => 'string', 'enum' => AgentRun::MODEL_SOURCES],
                'effort' => ['type' => ['string', 'null'], 'enum' => [...AgentCli::Claude->efforts(), null], 'description' => 'The effort the CLI gets; `null`: its own default.'],
                'effort_source' => ['type' => ['string', 'null'], 'enum' => [...AgentRun::MODEL_SOURCES, null]],
                'runner_last_seen_at' => [...$nullTime, 'description' => 'The last contact of the runner: how long a run waits for a runner that is offline.'],
                'lease_expires_at' => $nullTime, 'started_at' => $nullTime, 'deadline_at' => $nullTime, 'finished_at' => $nullTime,
                'result' => ['anyOf' => [self::object('What came of it, as the runner reported it.', [
                    'verdict' => ['type' => 'string', 'enum' => ['approve', 'changes']],
                    'text' => ['type' => 'string', 'description' => 'Findings (`review`) or the answer (`comment`) as Markdown.'],
                    'commit' => ['type' => 'string'],
                    'summary' => ['type' => 'string'],
                ], [], false), ['type' => 'null']]],
                'usage' => ['anyOf' => [self::object('Tokens, when the CLI reports them. `input` is all input, cache reads and writes included; `cache_read` and `cache_write` are its parts from and into the prompt cache, when the CLI reports them.', [
                    'input' => ['type' => 'integer'], 'output' => ['type' => 'integer'], 'cache_read' => ['type' => 'integer'], 'cache_write' => ['type' => 'integer'],
                ], ['input', 'output'], false), ['type' => 'null']]],
                'created_at' => $nullTime, 'updated_at' => $nullTime,
            ],
            'AgentRunEventResource' => [
                'kind' => ['type' => 'string', 'enum' => AgentRunEvent::KINDS],
                'at' => $time,
            ],
            'AgentProjectSettingsResource' => [
                'models' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => AgentModel::values()], 'description' => 'A model per kind of run, `cli:model`.'],
                'efforts' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => AgentCli::Claude->efforts()], 'description' => 'The effort of `claude` per kind of run.'],
                'merge_method' => ['type' => 'string', 'enum' => AgentProjectSettings::MERGE_METHODS],
                'steps_complete' => ['type' => 'boolean', 'description' => 'Whether the workflow of the project names every step of the agents; without them no run starts.'],
                'bots' => ['type' => 'array', 'description' => 'The active bots of the project and the active org admin bots (not the default bot) and the saved review agent, by name, with their agent (A621).', 'items' => self::object('A bot of the project.', [
                    'bot_id' => ['type' => 'string'],
                    'enabled' => ['type' => 'boolean', 'description' => 'Whether it works as an agent.'],
                    'member' => ['type' => 'boolean', 'description' => 'Whether it is a member of the project: only a member takes items; an org admin bot may review without.'],
                    'reviews' => ['type' => 'boolean', 'description' => 'Whether it may be the review agent here: a responsible person, active, may edit items.'],
                    'cli' => ['type' => 'string', 'enum' => AgentCli::VALUES],
                    'model' => ['type' => 'string', 'description' => 'Its default model.'],
                    'models' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Its model per kind of run.'],
                ], ['bot_id', 'enabled', 'member', 'reviews', 'cli', 'model', 'models'], false)],
                'updated_at' => $nullTime,
            ],
            'AgentConfigResource' => [
                'cli' => ['type' => 'string', 'enum' => AgentCli::VALUES],
                'models' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'A model per kind of run.'],
                'effort' => ['type' => ['string', 'null'], 'enum' => [...AgentCli::Claude->efforts(), null], 'description' => 'The default effort; `null`: the CLI\'s own.'],
                'efforts' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'enum' => AgentCli::Claude->efforts()], 'description' => 'An effort per kind of run.'],
                'instructions' => ['type' => ['string', 'null'], 'description' => 'The description of the bot in Markdown; `null`: none.'],
                'updated_at' => $nullTime,
            ],
        ];
    }
}
