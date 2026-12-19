<?php

namespace App\Policies;

use App\Access\Permission;
use App\Access\Visibility;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what with a project (spec 4.3, 4.4). A project the account does not see is always a 404, never a 403
 * (`denyAsNotFound`); among those who see it, the role decides. An archived project stays manageable for its admins
 * (restore, settings), as in src/lib/permissions.ts.
 */
final class ProjectPolicy
{
    /** The list: everybody, it holds only what they see. */
    public function viewAny(User $user): Response
    {
        return Response::allow();
    }

    public function view(User $user, Project $project): Response
    {
        return Visibility::roleIn($user, $project) !== null ? Response::allow() : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return Visibility::can($user, Permission::ProjectCreate) ? Response::allow() : Response::deny();
    }

    public function update(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.project_settings_admins'));
    }

    /**
     * The repo of the project and the confirmation of an unauthorized merge (spec 10.3, 11.3): `project.manage`, the
     * admins of the project.
     */
    public function manageRepository(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.repository_admins_only'));
    }

    /**
     * Starting failed CI jobs of the repo of the project again (WEBU-256): who may change its items and org admins, as
     * starting a run again (AgentRunPolicy::steer). A separate ability, so a run token may not (RunTokenGuard).
     */
    public function rerunCi(User $user, Project $project): Response
    {
        return Visibility::can($user, Permission::OrgManage) && Visibility::roleIn($user, $project) !== null ? Response::allow()
            : self::inProject($user, $project, Permission::ItemEdit, __('problem.detail.ci_rerun_editors_only'));
    }

    /** The agent settings of the project (spec 10.3): `project.manage`, the admins of the project. */
    public function manageAgentSettings(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.project_agents_admins_only'));
    }

    /**
     * The names of the variables of the project (WEBU-176): whoever sees the project, as its agent settings. A separate
     * ability, so a run token reads them neither (RunTokenGuard); changing them is `manageAgentSettings`.
     */
    public function viewVariables(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    /**
     * Reading a skill switched on in the project (WEBU-167, spec Skills 4 and 7): whoever sees the project, a run token
     * too (RunTokenGuard), only in the project of its run (ReadProjectSkill).
     */
    public function viewSkills(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    /** The MCP servers of the project (WEBU-130, spec MCP-Server 5): its admins read which are switched on. */
    public function viewMcpServers(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.project_mcp_servers_admins_only'));
    }

    /**
     * Switching MCP servers on in the project (spec MCP-Server 5): org admins only (`org.manage`), never an admin of the
     * project alone. Every member may create projects and is their admin, and would reach any server through an agent.
     */
    public function manageMcpServers(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::OrgManage, __('problem.detail.project_mcp_servers_org_admins'));
    }

    /** Switching the workflow (with a mapping of the states): `project.manage`, the admins of the project. */
    public function changeWorkflow(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.project_workflow_admins'));
    }

    public function archive(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectArchive, __('problem.detail.project_archive_admins'));
    }

    public function delete(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectArchive, __('problem.detail.project_delete_admins'));
    }

    /** The member list: whoever sees the project. */
    public function viewMembers(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    /** Add members, change roles, remove members: `project.manage`, the admins of the project (spec 4.3). */
    public function manageMembers(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ProjectManage, __('problem.detail.members_admins_only'));
    }

    /**
     * Joining with one click: whoever sees the project. The right `project.join` belongs to every role of the
     * organization (Grants, GrantsTest), so there is no refusal besides the 404; a role without it would need one here.
     * The public projects are the ones an account sees without being a member; org admins see every project.
     */
    public function join(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    /**
     * New short ranks for the items of the project in their order (A448): whoever may change its items, `item.edit`
     * (members and admins of the project), the same as moving one item by hand.
     */
    public function redistributeRanks(User $user, Project $project): Response
    {
        return self::inProject($user, $project, Permission::ItemEdit, __('problem.detail.items_members_only'));
    }

    private static function inProject(User $user, Project $project, Permission $permission, string $refusal): Response
    {
        if (Visibility::roleIn($user, $project) === null) {
            return Response::denyAsNotFound();
        }

        return Visibility::can($user, $permission, $project) ? Response::allow() : Response::deny($refusal);
    }
}
