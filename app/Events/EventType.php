<?php

namespace App\Events;

/**
 * Every kind of domain event. The values are the names of the webhook catalog (Spec 6.3, P11); events without a webhook
 * (`webhook()` false) feed history, notifications and search only.
 */
enum EventType: string
{
    case ProjectCreated = 'project.created';
    case ProjectUpdated = 'project.updated';
    case ProjectArchived = 'project.archived';
    case ProjectRestored = 'project.restored';
    case ProjectDeleted = 'project.deleted';
    case ProjectMemberAdded = 'project.member_added';
    case ProjectMemberRemoved = 'project.member_removed';
    case ProjectMemberRoleChanged = 'project.member_role_changed';
    // the ranks of the items of a project got shorter in their order (A448): no webhook, no history of an item
    case ProjectRanksRedistributed = 'project.ranks_redistributed';

    case WorkItemCreated = 'work_item.created';
    case WorkItemUpdated = 'work_item.updated';
    case WorkItemStateChanged = 'work_item.state_changed';
    case WorkItemAssigned = 'work_item.assigned';
    case WorkItemArchived = 'work_item.archived';
    case WorkItemRestored = 'work_item.restored';
    case WorkItemDeleted = 'work_item.deleted';
    case WorkItemRelationAdded = 'work_item.relation_added';
    case WorkItemRelationRemoved = 'work_item.relation_removed';
    // a PR linked to the item, merged, or unlinked by `skip` (spec 12, WEBU-25): no webhook (A541)
    case WorkItemLinkAdded = 'work_item.link_added';
    case WorkItemLinkMerged = 'work_item.link_merged';
    case WorkItemLinkRemoved = 'work_item.link_removed';
    case WorkItemSubscribed = 'work_item.subscribed';
    case WorkItemUnsubscribed = 'work_item.unsubscribed';

    case CommentCreated = 'comment.created';
    case CommentUpdated = 'comment.updated';
    case CommentDeleted = 'comment.deleted';
    case CommentReactionAdded = 'comment.reaction_added';
    case CommentReactionRemoved = 'comment.reaction_removed';

    // questions at an item (WEBU-244, spec Zu tun 6.4): subject the item, `meta.question_id`, never the value of an answer
    case QuestionAsked = 'question.asked';
    case QuestionAnswered = 'question.answered';
    case QuestionWithdrawn = 'question.withdrawn';

    case PageCreated = 'page.created';
    case PageUpdated = 'page.updated';
    case PageMoved = 'page.moved';
    case PageDeleted = 'page.deleted';

    case BotMentioned = 'bot.mentioned';
    case BotAssigned = 'bot.assigned';
    case BotCreated = 'bot.created';

    case TemplateCreated = 'template.created';
    case TemplateUpdated = 'template.updated';
    case TemplateDeleted = 'template.deleted';
    case TemplateRunFailed = 'template.run_failed';

    case AutomationUpdated = 'automation.updated';

    case OrganizationUpdated = 'organization.updated';

    case WorkflowCreated = 'workflow.created';
    case WorkflowUpdated = 'workflow.updated';
    case WorkflowDeleted = 'workflow.deleted';

    case WorkItemTypeCreated = 'work_item_type.created';
    case WorkItemTypeUpdated = 'work_item_type.updated';
    case WorkItemTypeDeleted = 'work_item_type.deleted';

    case PropertyCreated = 'property.created';
    case PropertyUpdated = 'property.updated';
    case PropertyDeleted = 'property.deleted';

    case LabelCreated = 'label.created';
    case LabelUpdated = 'label.updated';
    case LabelDeleted = 'label.deleted';

    case RelationTypeCreated = 'relation_type.created';
    case RelationTypeUpdated = 'relation_type.updated';
    case RelationTypeDeleted = 'relation_type.deleted';

    case ResolutionCreated = 'resolution.created';
    case ResolutionUpdated = 'resolution.updated';
    case ResolutionDeleted = 'resolution.deleted';

    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserRoleChanged = 'user.role_changed';
    case UserDeactivated = 'user.deactivated';
    case UserReactivated = 'user.reactivated';
    case UserInvited = 'user.invited';
    case UserPasswordChanged = 'user.password_changed';
    case UserTwoFactorSetupStarted = 'user.two_factor_setup_started';
    case UserTwoFactorSetupCancelled = 'user.two_factor_setup_cancelled';
    case UserTwoFactorEnabled = 'user.two_factor_enabled';
    case UserTwoFactorDisabled = 'user.two_factor_disabled';
    case UserRecoveryCodesRegenerated = 'user.recovery_codes_regenerated';
    case UserRecoveryCodeUsed = 'user.recovery_code_used';

    case TokenCreated = 'token.created';
    case TokenRevoked = 'token.revoked';

    case ViewCreated = 'view.created';
    case ViewUpdated = 'view.updated';
    case ViewDeleted = 'view.deleted';

    case FavoriteAdded = 'favorite.added';
    case FavoriteRemoved = 'favorite.removed';

    // the webhooks of the organization (spec 6.3): none is itself in the catalog (A62); `disabled` is the system
    // switching a webhook off after 24 hours without success (A366)
    case WebhookCreated = 'webhook.created';
    case WebhookUpdated = 'webhook.updated';
    case WebhookDeleted = 'webhook.deleted';
    case WebhookSecretRotated = 'webhook.secret_rotated';
    case WebhookDisabled = 'webhook.disabled';

    // the system page put failed jobs back into their queues (A287)
    case SystemFailedJobsRetried = 'system.failed_jobs_retried';

    // runners, agents and their runs (WEBU-20, spec 7.5): no webhook (A478)
    case RunnerPaired = 'runner.paired';
    case RunnerUpdated = 'runner.updated';
    case RunnerRevoked = 'runner.revoked';
    case AgentConfigUpdated = 'agent_config.updated';
    case AgentRunQueued = 'agent_run.queued';
    case AgentRunStarted = 'agent_run.started';
    case AgentRunCanceled = 'agent_run.canceled';
    case AgentRunFinished = 'agent_run.finished';

    // the one GitHub app (WEBU-24, spec 10.2, 11.3): connected and disconnected (subject the organization), the repo of a
    // project and the guard against an unauthorized merge (subject the project); no webhook (A514), never a secret
    case GitHubConnected = 'github.connected';
    case GitHubDisconnected = 'github.disconnected';
    case ProjectRepositoryChanged = 'project.repository_changed';
    case ProjectMergeGuardDetected = 'project.merge_guard_detected';
    case ProjectMergeGuardConfirmed = 'project.merge_guard_confirmed';
    // failed CI jobs started again (WEBU-256): subject the project, `meta` names the repo, the workflow run, its new
    // attempt, branch, commit and the items whose PR has that commit as head (`item_ids`); no webhook
    case GitHubCiRerun = 'github.ci_rerun';

    // the flow of the agents (WEBU-26, spec 7.3, 10.3): the working rules of the organization (subject the organization,
    // the old and the new text) and the agent settings of a project; no webhook
    case AgentRulesUpdated = 'agent_rules.updated';
    case ProjectAgentSettingsUpdated = 'project.agent_settings_updated';

    // the MCP servers of the organization (WEBU-128, spec MCP-Server 7): never a value, only host or command and the names
    // of the headers or variables; no webhook
    case McpServerCreated = 'mcp_server.created';
    case McpServerUpdated = 'mcp_server.updated';
    case McpServerDeleted = 'mcp_server.deleted';
    // a server switched on or off in a project (WEBU-130, spec MCP-Server 5): subject the project, `meta` names the server
    // (`mcp_server_id`, name, short name, kind, host or command), never a value; no webhook
    case ProjectMcpServerEnabled = 'project.mcp_server_enabled';
    case ProjectMcpServerDisabled = 'project.mcp_server_disabled';
    // the skills of the organization (WEBU-166, spec Skills 8): `meta` names the skill and its version (`name`, `version`,
    // `restored_version` for a restored one), `changes` only `active` and `version`, never description or text; no webhook
    case SkillCreated = 'skill.created';
    case SkillUpdated = 'skill.updated';
    case SkillDeleted = 'skill.deleted';
    // a skill proposed by an agent and the rejection of a proposal (WEBU-168, spec Skills 5): subject the proposal, `meta`
    // `name`, `skill_id` (null for a new one) and for a proposal the IDs it `replaced`, never description, text or reason;
    // an approval is `skill.created` or `skill.updated` with `meta.proposal_id`; no webhook
    case SkillProposed = 'skill.proposed';
    case SkillProposalRejected = 'skill.proposal_rejected';
    // a skill switched on or off in a project (WEBU-167, spec Skills 6): subject the project, `meta` names the skill
    // (`skill_id`, `name`), never its text; no webhook
    case ProjectSkillEnabled = 'project.skill_enabled';
    case ProjectSkillDisabled = 'project.skill_disabled';
    // the variables of a project changed (WEBU-176, spec Projekt-Variablen 6): subject the project, `meta` names the
    // variables `added`, `replaced` (a new value) and `removed`, never a value; no webhook
    case ProjectVariablesUpdated = 'project.variables_updated';

    /**
     * Whether webhooks can subscribe to this event.
     */
    public function webhook(): bool
    {
        return match ($this) {
            self::ProjectCreated, self::ProjectUpdated, self::ProjectArchived, self::ProjectRestored, self::ProjectDeleted,
            self::ProjectMemberAdded, self::ProjectMemberRemoved,
            self::WorkItemCreated, self::WorkItemUpdated, self::WorkItemStateChanged, self::WorkItemAssigned,
            self::WorkItemArchived, self::WorkItemRestored, self::WorkItemDeleted, self::WorkItemRelationAdded,
            self::WorkItemRelationRemoved,
            self::CommentCreated, self::CommentUpdated, self::CommentDeleted,
            self::QuestionAsked, self::QuestionAnswered, self::QuestionWithdrawn,
            self::PageCreated, self::PageUpdated, self::PageMoved, self::PageDeleted,
            self::BotMentioned, self::BotAssigned,
            self::TemplateRunFailed => true,
            default => false,
        };
    }

    /**
     * The part before the dot (`work_item` for `work_item.state_changed`): the group a webhook subscribes with `group.*`.
     */
    public function group(): string
    {
        return explode('.', $this->value, 2)[0];
    }
}
