<?php

namespace App\Mcp\Tools;

use App\Actions\Skills\GetSkill;
use App\Actions\Skills\GetSkillProposal;
use App\Actions\Skills\GetSkillVersion;
use App\Actions\Skills\ListProjectSkills;
use App\Actions\Skills\ListSkillProposals;
use App\Actions\Skills\ListSkills;
use App\Actions\Skills\ListSkillVersions;
use App\Actions\Skills\ReadProjectSkill;
use App\Http\Resources\ProjectSkillResource;
use App\Http\Resources\SkillProposalResource;
use App\Http\Resources\SkillResource;
use App\Http\Resources\SkillVersionResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ReadTool;
use App\Mcp\Support\ToolSchema;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\SkillVersion;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `skills` (WEBU-166, spec Skills 8): org admins read the skills of the organization and their versions; the admins of a
 * project which it switched on (WEBU-167); whoever sees a project, an agent in its run too, the text of one switched on there; org admins the proposals of agents (WEBU-168).
 * An agent in its run lists the skills without text and the proposals by name (WEBU-310).
 */
#[IsReadOnly]
#[IsOpenWorld(false)]
final class SkillsTool extends ReadTool
{
    protected string $name = 'skills';

    protected string $title = 'Skills';

    protected string $description = 'Reads the skills of the organization (procedures for agents) and their versions (org admins), the skills of a project (its admins), the text of one switched on in a project (whoever sees it, an agent in its run too) and the proposals of agents (org admins). An agent in its run lists the skills and the proposals, without text.';

    protected function actions(): array
    {
        $list = ToolSchema::list(ListSkills::spec());
        $versions = ToolSchema::list(ListSkillVersions::spec());
        $proposals = ToolSchema::list(ListSkillProposals::spec());
        $skill = ['skill' => ToolSchema::reference('skill')];

        return [
            new McpAction(
                name: 'list',
                summary: 'A page of the skills, by name, without text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListSkills::run($actor, $args->query(array_keys($list))), SkillResource::class),
                parameters: $list,
                twin: 'GET skills',
            ),
            new McpAction(
                name: 'get',
                summary: 'One skill with its valid text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(GetSkill::run($actor, self::skill($args)))),
                parameters: $skill,
                required: ['skill'],
                twin: 'GET skills/{skill}',
            ),
            new McpAction(
                name: 'versions',
                summary: 'The versions of a skill, newest first, without text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListSkillVersions::run($actor, self::skill($args), $args->query(array_keys($versions))), SkillVersionResource::class),
                parameters: [...$skill, ...$versions],
                required: ['skill'],
                twin: 'GET skills/{skill}/versions',
            ),
            new McpAction(
                name: 'version',
                summary: 'One version of a skill with its text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillVersionResource(GetSkillVersion::run($actor, self::skill($args), self::version($args)))),
                parameters: [...$skill, 'skill_version' => ToolSchema::reference('skillVersion')],
                required: ['skill', 'skill_version'],
                twin: 'GET skills/{skill}/versions/{skillVersion}',
            ),
            new McpAction(
                name: 'project',
                summary: 'The skills of a project with `enabled`, without text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => self::projectSkills(ListProjectSkills::run($actor, References::project($args->reference('project')))),
                parameters: ['project' => ToolSchema::reference('project')],
                required: ['project'],
                twin: 'GET projects/{project}/skills',
            ),
            new McpAction(
                name: 'read',
                summary: 'The valid text of a skill switched on in a project.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(ReadProjectSkill::run($actor, References::project($args->reference('project')), self::skill($args)))),
                parameters: ['project' => ToolSchema::reference('project'), ...$skill],
                required: ['project', 'skill'],
                twin: 'GET projects/{project}/skills/{skill}',
            ),
            new McpAction(
                name: 'proposals',
                summary: 'A page of the proposals of agents, newest first, without text; to an agent only name, skill and status.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::list(ListSkillProposals::run($actor, $args->query(array_keys($proposals))), SkillProposalResource::class),
                parameters: $proposals,
                twin: 'GET skill-proposals',
            ),
            new McpAction(
                name: 'proposal',
                summary: 'One proposal with its text.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillProposalResource(GetSkillProposal::run($actor, self::proposal($args)))),
                parameters: ['skill_proposal' => ToolSchema::reference('skillProposal')],
                required: ['skill_proposal'],
                twin: 'GET skill-proposals/{skillProposal}',
            ),
        ];
    }

    /**
     * The skills of a project as REST answers them: `{data}` with `enabled`.
     *
     * @param  iterable<Skill>  $skills
     */
    public static function projectSkills(iterable $skills): McpResult
    {
        return McpResult::body(['data' => ProjectSkillResource::collection($skills)->resolve(request())]);
    }

    public static function skill(McpArguments $args): Skill
    {
        return References::ulid(Skill::class, $args->reference('skill'));
    }

    public static function proposal(McpArguments $args): SkillProposal
    {
        return References::ulid(SkillProposal::class, $args->reference('skill_proposal'));
    }

    public static function version(McpArguments $args): SkillVersion
    {
        return References::ulid(SkillVersion::class, $args->reference('skill_version'));
    }
}
