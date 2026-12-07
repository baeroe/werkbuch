<?php

namespace App\Mcp\Tools;

use App\Actions\Skills\ApproveSkillProposal;
use App\Actions\Skills\DeleteSkill;
use App\Actions\Skills\ProposeSkill;
use App\Actions\Skills\RejectSkillProposal;
use App\Actions\Skills\RestoreSkillVersion;
use App\Actions\Skills\SaveSkill;
use App\Actions\Skills\SetProjectSkills;
use App\Http\Resources\SkillProposalResource;
use App\Http\Resources\SkillResource;
use App\Mcp\Support\McpAction;
use App\Mcp\Support\McpArguments;
use App\Mcp\Support\McpResult;
use App\Mcp\Support\ToolSchema;
use App\Mcp\Support\WriteTool;
use App\OpenApi\AgentSchemas;
use App\Support\Actor;
use App\Support\References;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * `manage-skills` (WEBU-166, spec Skills 8), the pair of `skills`: org admins create, change, delete and restore skills;
 * the admins of a project switch skills on there (WEBU-167); an agent proposes, org admins approve or reject (WEBU-168).
 */
#[IsDestructive]
#[IsReadOnly(false)]
#[IsOpenWorld(false)]
final class ManageSkillsTool extends WriteTool
{
    protected string $name = 'manage-skills';

    protected string $title = 'Manage skills';

    protected string $description = 'Writes the skills of the organization (org admins). A new description or text is the next version; `restore` makes an old version the next one. `set-project` switches skills on in a project (its admins). An agent in a run of the kind work `propose`s; nothing applies until an org admin approves.';

    protected function actions(): array
    {
        $skill = ['skill' => ToolSchema::reference('skill')];
        $proposal = ['skill_proposal' => ToolSchema::reference('skillProposal')];

        return [
            new McpAction(
                name: 'create',
                summary: 'Creates a skill, its version 1.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(SaveSkill::run($actor, $args->input()))),
                input: AgentSchemas::skill(),
                required: ['input'],
                twin: 'POST skills',
            ),
            new McpAction(
                name: 'update',
                summary: 'Changes the keys sent of a skill.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(SaveSkill::run($actor, $args->input(), SkillsTool::skill($args)))),
                parameters: $skill,
                input: AgentSchemas::skillPatch(),
                required: ['skill', 'input'],
                twin: 'PATCH skills/{skill}',
            ),
            new McpAction(
                name: 'delete',
                summary: 'Deletes a skill with its versions.',
                run: function (Actor $actor, McpArguments $args): McpResult {
                    DeleteSkill::run($actor, SkillsTool::skill($args));

                    return McpResult::done();
                },
                parameters: $skill,
                required: ['skill'],
                twin: 'DELETE skills/{skill}',
            ),
            new McpAction(
                name: 'restore',
                summary: 'Makes a version of a skill its next one.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(RestoreSkillVersion::run($actor, SkillsTool::skill($args), SkillsTool::version($args)))),
                parameters: [...$skill, 'skill_version' => ToolSchema::reference('skillVersion')],
                required: ['skill', 'skill_version'],
                twin: 'POST skills/{skill}/versions/{skillVersion}/restore',
            ),
            new McpAction(
                name: 'set-project',
                summary: 'Sets the skills a project switches on, as a whole.',
                run: fn (Actor $actor, McpArguments $args): McpResult => SkillsTool::projectSkills(SetProjectSkills::run($actor, References::project($args->reference('project')), $args->input())),
                parameters: ['project' => ToolSchema::reference('project')],
                input: AgentSchemas::projectSkillsBody(),
                required: ['project', 'input'],
                twin: 'PUT projects/{project}/skills',
            ),
            new McpAction(
                name: 'propose',
                summary: 'Proposes a skill or a new version of one (an agent in a run of the kind work).',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillProposalResource(ProposeSkill::run($actor, $args->input()))),
                input: AgentSchemas::skillProposal(),
                required: ['input'],
                twin: 'POST skill-proposals',
            ),
            new McpAction(
                name: 'approve',
                summary: 'Approves a proposal, with changes in `input`.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillResource(ApproveSkillProposal::run($actor, SkillsTool::proposal($args), $args->input()))),
                parameters: $proposal,
                input: AgentSchemas::skillProposalApproval(),
                required: ['skill_proposal'],
                twin: 'POST skill-proposals/{skillProposal}/approve',
            ),
            new McpAction(
                name: 'reject',
                summary: 'Rejects a proposal; the reason goes to its item.',
                run: fn (Actor $actor, McpArguments $args): McpResult => McpResult::resource(new SkillProposalResource(RejectSkillProposal::run($actor, SkillsTool::proposal($args), $args->input()))),
                parameters: $proposal,
                input: AgentSchemas::skillProposalRejection(),
                required: ['skill_proposal', 'input'],
                twin: 'POST skill-proposals/{skillProposal}/reject',
            ),
        ];
    }
}
