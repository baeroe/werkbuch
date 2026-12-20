<?php

use App\Events\EventType;

it('offers exactly the webhook catalog of the spec plus project.restored', function () {
    $webhooks = collect(EventType::cases())->filter(fn (EventType $type) => $type->webhook())->map->value->sort()->values()->all();

    expect($webhooks)->toBe(collect([
        'project.created', 'project.updated', 'project.archived', 'project.restored', 'project.deleted',
        'project.member_added', 'project.member_removed',
        'work_item.created', 'work_item.updated', 'work_item.state_changed', 'work_item.assigned', 'work_item.archived',
        'work_item.restored', 'work_item.deleted', 'work_item.relation_added', 'work_item.relation_removed',
        'comment.created', 'comment.updated', 'comment.deleted',
        'question.asked', 'question.answered', 'question.withdrawn',
        'page.created', 'page.updated', 'page.moved', 'page.deleted',
        'bot.mentioned', 'bot.assigned',
        'template.run_failed',
    ])->sort()->values()->all());
});

it('knows the events of this phase that have no webhook', function () {
    $internal = collect(EventType::cases())->reject(fn (EventType $type) => $type->webhook())->map->value->sort()->values()->all();

    expect($internal)->toBe(collect([
        'project.member_role_changed', 'project.ranks_redistributed', 'organization.updated',
        'user.created', 'user.updated', 'user.role_changed', 'user.deactivated', 'user.reactivated', 'user.invited',
        'user.password_changed', 'user.two_factor_setup_started', 'user.two_factor_setup_cancelled', 'user.two_factor_enabled',
        'user.two_factor_disabled', 'user.recovery_codes_regenerated', 'user.recovery_code_used',
        'bot.created', 'token.created', 'token.revoked', 'favorite.added', 'favorite.removed',
        'workflow.created', 'workflow.updated', 'workflow.deleted',
        'work_item_type.created', 'work_item_type.updated', 'work_item_type.deleted',
        'property.created', 'property.updated', 'property.deleted',
        'label.created', 'label.updated', 'label.deleted',
        'relation_type.created', 'relation_type.updated', 'relation_type.deleted',
        'resolution.created', 'resolution.updated', 'resolution.deleted',
        'work_item.subscribed', 'work_item.unsubscribed',
        'comment.reaction_added', 'comment.reaction_removed',
        'view.created', 'view.updated', 'view.deleted',
        'system.failed_jobs_retried',
        'template.created', 'template.updated', 'template.deleted', 'automation.updated',
        'webhook.created', 'webhook.updated', 'webhook.deleted', 'webhook.secret_rotated', 'webhook.disabled',
        // runners, agents and their runs (WEBU-20, A478)
        'runner.paired', 'runner.updated', 'runner.revoked', 'agent_config.updated',
        'agent_run.queued', 'agent_run.started', 'agent_run.canceled', 'agent_run.finished',
        // the GitHub app, the repo of a project and the guard against an unauthorized merge (WEBU-24, A514)
        'github.connected', 'github.disconnected', 'project.repository_changed', 'project.merge_guard_detected',
        // the PRs linked to an item (WEBU-25, A541)
        'work_item.link_added', 'work_item.link_merged', 'work_item.link_removed',
        'project.merge_guard_confirmed',
        // failed CI jobs started again (WEBU-256)
        'github.ci_rerun',
        // the working rules of the agents and the agent settings of a project (WEBU-26)
        'agent_rules.updated', 'project.agent_settings_updated',
        // the MCP servers of the organization (WEBU-128)
        'mcp_server.created', 'mcp_server.updated', 'mcp_server.deleted',
        // an MCP server switched on or off in a project (WEBU-130)
        'project.mcp_server_enabled', 'project.mcp_server_disabled',
        // the skills of the organization (WEBU-166)
        'skill.created', 'skill.updated', 'skill.deleted',
        // proposals of agents (WEBU-168)
        'skill.proposed', 'skill.proposal_rejected',
        // a skill switched on or off in a project (WEBU-167)
        'project.skill_enabled', 'project.skill_disabled',
        // the variables of a project (WEBU-176)
        'project.variables_updated',
    ])->sort()->values()->all());
});

it('sends no webhook for the events of webhooks, but one for bot.assigned', function () {
    foreach ([
        EventType::WebhookCreated, EventType::WebhookUpdated, EventType::WebhookDeleted, EventType::WebhookSecretRotated,
        EventType::WebhookDisabled,
    ] as $type) {
        expect($type->webhook())->toBeFalse()
            ->and($type->group())->toBe('webhook');
    }

    expect(EventType::BotAssigned->webhook())->toBeTrue();
});

it('names every type as group.event', function () {
    foreach (EventType::cases() as $type) {
        expect($type->value)->toMatch('/^[a-z_]+\.[a-z_]+$/');
    }
});

it('takes the group from the part before the dot', function () {
    expect(EventType::WorkItemStateChanged->group())->toBe('work_item')
        ->and(EventType::TemplateRunFailed->group())->toBe('template');
});

it('groups the events of the catalogs', function () {
    $types = [
        EventType::WorkflowCreated, EventType::WorkItemTypeUpdated, EventType::PropertyDeleted, EventType::LabelCreated,
        EventType::RelationTypeUpdated, EventType::ResolutionDeleted,
    ];

    expect(array_map(fn (EventType $type) => $type->group(), $types))
        ->toBe(['workflow', 'work_item_type', 'property', 'label', 'relation_type', 'resolution']);
});
