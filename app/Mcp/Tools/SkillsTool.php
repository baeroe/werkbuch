<?php

namespace App\Mcp\Tools;

use App\Actions\Skills\GetSkill;
use App\Actions\Skills\GetSkillVersion;
use App\Actions\Skills\ListSkills;
use App\Actions\Skills\ListSkillVersions;
use App\Http\Resources\SkillResource;
use App\Http\Resources\SkillVersionResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ReadTool;
use App\Mcp\Support\ToolSchema;
use App\Models\Skill;
use App\Models\SkillVersion;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `skills` (WEBU-166, spec Skills 8): org admins read the skills of the organization and their versions.
 */
#[IsReadOnly]
#[IsOpenWorld(false)]
final class SkillsTool extends ReadTool
{
    protected string $name = 'skills';

    protected string $title = 'Skills';

    protected string $description = 'Reads the skills of the organization (procedures for agents) and their versions. Org admins only.';

    protected function actions(): array
    {
        $list = ToolSchema::list(ListSkills::spec());
        $versions = ToolSchema::list(ListSkillVersions::spec());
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
        ];
    }

    public static function skill(McpArguments $args): Skill
    {
        return References::ulid(Skill::class, $args->reference('skill'));
    }

    public static function version(McpArguments $args): SkillVersion
    {
        return References::ulid(SkillVersion::class, $args->reference('skill_version'));
    }
}
