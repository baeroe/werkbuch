<?php

namespace App\Policies;

use App\Access\Permission;
use App\Access\Visibility;
use App\Enums\Catalog;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may change the organization (spec 4.1): org admins (`org.manage`). Every account sees it. The catalogs change with
 * `org.manage_catalog`, again org admins, and each refusal names its own catalog. The system page (A287) is for org
 * admins who are people: the default bot is an org admin too, but it has no inbox for a test mail (K6).
 */
final class OrganizationPolicy
{
    public function update(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.organization_admins_only'));
    }

    public function manageCatalog(User $user, Catalog $catalog): Response
    {
        return Visibility::can($user, Permission::OrgManageCatalog)
            ? Response::allow()
            : Response::deny($catalog->deniedDetail());
    }

    public function manageWebhooks(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.webhooks_admins_only'));
    }

    /** The automations of the organisation (spec 4.13, WEBU-73): accounts with `org.manage`. */
    public function manageAutomations(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.automations_admins_only'));
    }

    /** The runners of the organization (spec 10.1): like webhooks, accounts with `org.manage`. */
    public function manageRunners(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.runners_admins_only'));
    }

    /** The MCP servers of the organization (WEBU-128, spec MCP-Server 4): like runners, accounts with `org.manage`. */
    public function manageMcpServers(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.mcp_servers_admins_only'));
    }

    /** The skills of the organization (WEBU-166, spec Skills 4): like MCP servers, accounts with `org.manage`. */
    public function manageSkills(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.skills_admins_only'));
    }

    /** The working rules of the agents per kind of run (spec 7.3, 10.5): accounts with `org.manage_catalog`. */
    public function manageAgentRules(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManageCatalog)
            ? Response::allow()
            : Response::deny(__('problem.detail.agent_rules_admins_only'));
    }

    /** The agent configuration of bots (spec 10.4): accounts with `org.manage`. */
    public function manageAgents(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.agents_admins_only'));
    }

    /** The one GitHub app of the instance (spec 10.2): connect, sync, disconnect, accounts with `org.manage`. */
    public function manageGitHub(User $user): Response
    {
        return Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.github_admins_only'));
    }

    public function viewSystem(User $user): Response
    {
        return $user->isPerson() && Visibility::can($user, Permission::OrgManage)
            ? Response::allow()
            : Response::deny(__('problem.detail.system_admins_only'));
    }
}
