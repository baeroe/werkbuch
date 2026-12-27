<?php

use App\Actions\Runners\CreatePairingCode;
use App\Domain\Agents\RunStatus;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\GitHubApp;
use App\Models\Label;
use App\Models\McpServer;
use App\Models\Notification;
use App\Models\PageVersion;
use App\Models\ProjectSkill;
use App\Models\Property;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\Resolution;
use App\Models\Skill;
use App\Models\SkillProposal;
use App\Models\WebhookDelivery;
use App\Models\Workflow;
use App\Models\WorkItemRelation;
use App\Models\WorkItemType;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Access\MatrixWorld;

/*
 * The route matrix (RouteMatrixTest): every route below /api/v1 with its method and URI, the URI with the placeholders
 * of the route ({user}, {token}, …). A row with placeholders brings their values from the MatrixWorld:
 * `'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]`; a placeholder without a value fails the test. Rows
 * with `'session' => true` only work from the session of the interface (P6): every token gets 403 session_required. A
 * row with a `'body'` sends it along; `'session' => 'action'` means the action itself (not the route) wants the session
 * for what the body asks, so a token with the right ability gets 403 session_required there (and one without it the
 * usual 403 forbidden). Several rows may share one route.
 */

return [
    'show organization' => ['GET', '/api/v1/organization'],
    'change organization' => ['PATCH', '/api/v1/organization'],
    'show the own account' => ['GET', '/api/v1/me'],
    'list accounts' => ['GET', '/api/v1/users'],
    'show an account' => ['GET', '/api/v1/users/{user}', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]],
    'change an account' => ['PATCH', '/api/v1/users/{user}', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]],
    'change the e-mail address of an account' => ['PATCH', '/api/v1/users/{user}', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id], 'body' => ['email' => 'matrix-new@example.com'], 'session' => 'action'],
    'set the role of an account' => ['PUT', '/api/v1/users/{user}/role', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]],
    'deactivate an account' => ['POST', '/api/v1/users/{user}/deactivate', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]],
    'reactivate an account' => ['POST', '/api/v1/users/{user}/reactivate', 'params' => fn (MatrixWorld $w) => ['user' => $w->target->id]],
    'list bots' => ['GET', '/api/v1/bots'],
    'create a bot' => ['POST', '/api/v1/bots'],
    'list invitations' => ['GET', '/api/v1/invitations'],
    'invite a person' => ['POST', '/api/v1/invitations'],
    'list projects' => ['GET', '/api/v1/projects'],
    'create a project' => ['POST', '/api/v1/projects'],
    'show a project' => ['GET', '/api/v1/projects/{project}', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'change a project' => ['PATCH', '/api/v1/projects/{project}', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'delete a project' => ['DELETE', '/api/v1/projects/{project}', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'archive a project' => ['POST', '/api/v1/projects/{project}/archive', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'restore a project' => ['POST', '/api/v1/projects/{project}/restore', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'switch the workflow of a project' => ['PUT', '/api/v1/projects/{project}/workflow', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'redistribute the ranks of a project' => ['POST', '/api/v1/projects/{project}/redistribute-ranks', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'join a project' => ['POST', '/api/v1/projects/{project}/join', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'list the members of a project' => ['GET', '/api/v1/projects/{project}/members', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'add a member to a project' => ['POST', '/api/v1/projects/{project}/members', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'change the role of a member' => ['PATCH', '/api/v1/projects/{project}/members/{user}', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier, 'user' => $w->target->id]],
    'remove a member from a project' => ['DELETE', '/api/v1/projects/{project}/members/{user}', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier, 'user' => $w->target->id]],
    'list the pages of a project' => ['GET', '/api/v1/projects/{project}/pages', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'create a page' => ['POST', '/api/v1/projects/{project}/pages', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier], 'body' => ['title' => 'Matrix']],
    'show a page' => ['GET', '/api/v1/pages/{page}', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id]],
    'link the PDF of a page' => ['GET', '/api/v1/pages/{page}/pdf', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id]],
    'save a page' => ['PATCH', '/api/v1/pages/{page}', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id], 'body' => ['title' => 'Matrix']],
    'move a page' => ['POST', '/api/v1/pages/{page}/move', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id], 'body' => ['parent_id' => null, 'before_id' => null]],
    'delete a page' => ['DELETE', '/api/v1/pages/{page}', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id]],
    'list the versions of a page' => ['GET', '/api/v1/pages/{page}/versions', 'params' => fn (MatrixWorld $w) => ['page' => $w->page('project_admin')->id]],
    'show a version of a page' => ['GET', '/api/v1/pages/{page}/versions/{pageVersion}', 'params' => fn (MatrixWorld $w) => [
        'page' => ($page = $w->page('project_admin'))->id, 'pageVersion' => PageVersion::factory()->create(['page_id' => $page->id])->id,
    ]],
    'restore a version of a page' => ['POST', '/api/v1/pages/{page}/versions/{pageVersion}/restore', 'params' => fn (MatrixWorld $w) => [
        'page' => ($page = $w->page('project_admin'))->id, 'pageVersion' => PageVersion::factory()->create(['page_id' => $page->id])->id,
    ]],
    'list the templates' => ['GET', '/api/v1/templates'],
    'list the templates of a project' => ['GET', '/api/v1/projects/{project}/templates', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier]],
    'create a template' => ['POST', '/api/v1/projects/{project}/templates', 'params' => fn (MatrixWorld $w) => ['project' => $w->web->identifier], 'body' => ['name' => 'Matrix', 'payload' => ['title' => 'Matrix'], 'schedule' => null]],
    'show a template' => ['GET', '/api/v1/templates/{template}', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id]],
    'replace a template' => ['PUT', '/api/v1/templates/{template}', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id], 'body' => ['name' => 'Matrix', 'payload' => ['title' => 'Matrix'], 'schedule' => null]],
    'delete a template' => ['DELETE', '/api/v1/templates/{template}', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id]],
    'draft an item from a template' => ['GET', '/api/v1/templates/{template}/draft', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id]],
    'run a template now' => ['POST', '/api/v1/templates/{template}/run', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id]],
    'list the runs of a template' => ['GET', '/api/v1/templates/{template}/runs', 'params' => fn (MatrixWorld $w) => ['template' => $w->template('project_admin')->id]],
    'list the automations' => ['GET', '/api/v1/automations'],
    'switch an automation' => ['PUT', '/api/v1/automations/{key}', 'params' => fn (MatrixWorld $w) => ['key' => 'close_parent'], 'body' => ['enabled' => true]],
    'preview a schedule' => ['POST', '/api/v1/templates/preview', 'ability' => 'read', 'body' => ['schedule' => ['frequency' => 'daily', 'interval' => 1, 'time' => '09:00', 'starts_on' => '2026-11-01', 'ends' => ['type' => 'never']]]],
    'list workflows' => ['GET', '/api/v1/workflows'],
    'create a workflow' => ['POST', '/api/v1/workflows'],
    'show a workflow' => ['GET', '/api/v1/workflows/{workflow}', 'params' => fn (MatrixWorld $w) => ['workflow' => Workflow::default()->id]],
    'change a workflow' => ['PUT', '/api/v1/workflows/{workflow}', 'params' => fn (MatrixWorld $w) => ['workflow' => Workflow::factory()->create()->id]],
    'delete a workflow' => ['DELETE', '/api/v1/workflows/{workflow}', 'params' => fn (MatrixWorld $w) => ['workflow' => Workflow::factory()->create()->id]],
    'count the items per state' => ['GET', '/api/v1/state-usage', 'body' => ['project' => 'WEB']],
    'list work item types' => ['GET', '/api/v1/work-item-types'],
    'create a work item type' => ['POST', '/api/v1/work-item-types'],
    'show a work item type' => ['GET', '/api/v1/work-item-types/{workItemType}', 'params' => fn (MatrixWorld $w) => ['workItemType' => WorkItemType::factory()->create()->id]],
    'change a work item type' => ['PUT', '/api/v1/work-item-types/{workItemType}', 'params' => fn (MatrixWorld $w) => ['workItemType' => WorkItemType::factory()->create()->id]],
    'delete a work item type' => ['DELETE', '/api/v1/work-item-types/{workItemType}', 'params' => fn (MatrixWorld $w) => ['workItemType' => WorkItemType::factory()->create()->id]],
    'list properties' => ['GET', '/api/v1/properties'],
    'create a property' => ['POST', '/api/v1/properties'],
    'show a property' => ['GET', '/api/v1/properties/{property}', 'params' => fn (MatrixWorld $w) => ['property' => Property::factory()->create()->id]],
    'change a property' => ['PUT', '/api/v1/properties/{property}', 'params' => fn (MatrixWorld $w) => ['property' => Property::factory()->create()->id]],
    'delete a property' => ['DELETE', '/api/v1/properties/{property}', 'params' => fn (MatrixWorld $w) => ['property' => Property::factory()->create()->id]],
    'list labels' => ['GET', '/api/v1/labels'],
    'create a label' => ['POST', '/api/v1/labels'],
    'show a label' => ['GET', '/api/v1/labels/{label}', 'params' => fn (MatrixWorld $w) => ['label' => Label::factory()->create()->id]],
    'change a label' => ['PUT', '/api/v1/labels/{label}', 'params' => fn (MatrixWorld $w) => ['label' => Label::factory()->create()->id]],
    'delete a label' => ['DELETE', '/api/v1/labels/{label}', 'params' => fn (MatrixWorld $w) => ['label' => Label::factory()->create()->id]],
    'list relation types' => ['GET', '/api/v1/relation-types'],
    'create a relation type' => ['POST', '/api/v1/relation-types'],
    'show a relation type' => ['GET', '/api/v1/relation-types/{relationType}', 'params' => fn (MatrixWorld $w) => ['relationType' => RelationType::factory()->create()->id]],
    'change a relation type' => ['PUT', '/api/v1/relation-types/{relationType}', 'params' => fn (MatrixWorld $w) => ['relationType' => RelationType::factory()->create()->id]],
    'delete a relation type' => ['DELETE', '/api/v1/relation-types/{relationType}', 'params' => fn (MatrixWorld $w) => ['relationType' => RelationType::factory()->create()->id]],
    'list resolutions' => ['GET', '/api/v1/resolutions'],
    'create a resolution' => ['POST', '/api/v1/resolutions'],
    'show a resolution' => ['GET', '/api/v1/resolutions/{resolution}', 'params' => fn (MatrixWorld $w) => ['resolution' => Resolution::factory()->create()->id]],
    'change a resolution' => ['PUT', '/api/v1/resolutions/{resolution}', 'params' => fn (MatrixWorld $w) => ['resolution' => Resolution::factory()->create()->id]],
    'delete a resolution' => ['DELETE', '/api/v1/resolutions/{resolution}', 'params' => fn (MatrixWorld $w) => ['resolution' => Resolution::factory()->create()->id]],
    'list work items' => ['GET', '/api/v1/work-items'],
    'create a work item' => ['POST', '/api/v1/work-items', 'body' => ['project_id' => 'WEB', 'title' => 'Matrix']],
    // a read through a body (P15): a read-only token may send it
    'query work items' => ['POST', '/api/v1/work-items/query', 'body' => ['filter' => ['version' => 1, 'conditions' => []]], 'ability' => 'read'],
    'group work items' => ['POST', '/api/v1/work-items/groups', 'body' => ['group_by' => 'state'], 'ability' => 'read'],
    'count work items' => ['POST', '/api/v1/work-items/counts', 'body' => ['filters' => ['all' => ['version' => 1, 'conditions' => []]]], 'ability' => 'read'],
    'change many work items' => ['POST', '/api/v1/work-items/bulk', 'body' => ['ids' => ['WEB-1'], 'patch' => ['priority' => 'high']]],
    'show a work item' => ['GET', '/api/v1/work-items/{item}', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'change a work item' => ['PATCH', '/api/v1/work-items/{item}', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key], 'body' => ['title' => 'Matrix']],
    'move a work item' => ['POST', '/api/v1/work-items/{item}/transition', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'change the type of a work item' => ['PUT', '/api/v1/work-items/{item}/type', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'archive a work item' => ['POST', '/api/v1/work-items/{item}/archive', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin', 'closed')->key]],
    'restore a work item' => ['POST', '/api/v1/work-items/{item}/restore', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin', 'archived')->key]],
    'delete a work item' => ['DELETE', '/api/v1/work-items/{item}', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'list the subscribers of a work item' => ['GET', '/api/v1/work-items/{item}/subscribers', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'watch a work item' => ['PUT', '/api/v1/work-items/{item}/subscription', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'stop watching a work item' => ['DELETE', '/api/v1/work-items/{item}/subscription', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'list the relations of a work item' => ['GET', '/api/v1/work-items/{item}/relations', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'add a relation' => ['POST', '/api/v1/work-items/{item}/relations', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key], 'body' => ['type_id' => '', 'target_id' => 'WEB-1']],
    'show the history of a work item' => ['GET', '/api/v1/work-items/{item}/history', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'remove a relation' => ['DELETE', '/api/v1/relations/{relation}', 'params' => fn (MatrixWorld $w) => ['relation' => WorkItemRelation::factory()->create([
        'source_id' => $w->item('project_admin')->id,
        'target_id' => $w->item('project_admin')->id,
    ])->id]],
    'list the wiki pages that name a work item' => ['GET', '/api/v1/work-items/{item}/pages', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'resume the strand of an agent at a work item' => ['POST', '/api/v1/work-items/{item}/agent/resume', 'params' => fn (MatrixWorld $w) => ['item' => $w->resumable('org_admin')->key]],
    'list the comments of a work item' => ['GET', '/api/v1/work-items/{item}/comments', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'comment on a work item' => ['POST', '/api/v1/work-items/{item}/comments', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key], 'body' => ['body' => 'Matrix']],
    // the org admin answers any question and withdraws their own (WEBU-244); asking without an addressee is a 422
    'list the questions of a work item' => ['GET', '/api/v1/work-items/{item}/questions', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key]],
    'ask a question at a work item' => ['POST', '/api/v1/work-items/{item}/questions', 'params' => fn (MatrixWorld $w) => ['item' => $w->item('project_admin')->key], 'body' => ['summary' => 'Matrix?']],
    'show a question' => ['GET', '/api/v1/questions/{question}', 'params' => fn (MatrixWorld $w) => ['question' => Question::factory()->create(['work_item_id' => $w->item('project_admin')->id])->id]],
    'answer a question' => ['POST', '/api/v1/questions/{question}/answer', 'params' => fn (MatrixWorld $w) => ['question' => Question::factory()->create(['work_item_id' => $w->item('project_admin')->id])->id], 'body' => ['option_id' => 'yes']],
    'withdraw a question' => ['POST', '/api/v1/questions/{question}/withdraw', 'params' => fn (MatrixWorld $w) => ['question' => Question::factory()->create(['work_item_id' => $w->item('project_admin')->id, 'asked_by' => $w->account('org_admin')->id])->id]],
    'list what waits for the own account' => ['GET', '/api/v1/todo'],
    'show a comment' => ['GET', '/api/v1/comments/{comment}', 'params' => fn (MatrixWorld $w) => ['comment' => Comment::factory()->for($w->item('project_admin'), 'workItem')->create()->id]],
    // the tokens are the org admin's: their own comment
    'edit a comment' => ['PATCH', '/api/v1/comments/{comment}', 'params' => fn (MatrixWorld $w) => ['comment' => Comment::factory()->for($w->item('project_admin'), 'workItem')->create(['author_id' => $w->account('org_admin')->id])->id], 'body' => ['body' => 'Matrix']],
    'delete a comment' => ['DELETE', '/api/v1/comments/{comment}', 'params' => fn (MatrixWorld $w) => ['comment' => Comment::factory()->for($w->item('project_admin'), 'workItem')->create()->id]],
    'react to a comment' => ['PUT', '/api/v1/comments/{comment}/reactions', 'params' => fn (MatrixWorld $w) => ['comment' => Comment::factory()->for($w->item('project_admin'), 'workItem')->create()->id], 'body' => ['emoji' => '👍']],
    'take back a reaction' => ['DELETE', '/api/v1/comments/{comment}/reactions', 'params' => fn (MatrixWorld $w) => ['comment' => Comment::factory()->for($w->item('project_admin'), 'workItem')->create()->id], 'body' => ['emoji' => '👍']],
    'search items, projects, people and views' => ['GET', '/api/v1/search'],
    'list who can be mentioned' => ['GET', '/api/v1/mentions', 'body' => ['project' => 'WEB']],
    'resolve references' => ['GET', '/api/v1/references', 'body' => ['items' => '01jbz7m0000000000000000000']],
    'upload an attachment' => ['POST', '/api/v1/attachments', 'multipart' => true, 'body' => ['project_id' => 'WEB', 'kind' => 'inline', 'file' => UploadedFile::fake()->createWithContent('matrix.txt', 'Matrix')]],
    'show an attachment' => ['GET', '/api/v1/attachments/{attachment}', 'params' => fn (MatrixWorld $w) => ['attachment' => Attachment::factory()->forItem($w->item('project_admin'))->create()->id]],
    'delete an attachment' => ['DELETE', '/api/v1/attachments/{attachment}', 'params' => fn (MatrixWorld $w) => ['attachment' => Attachment::factory()->forItem($w->item('project_admin'), 'file')->create()->id]],
    'list views' => ['GET', '/api/v1/views'],
    'create a view' => ['POST', '/api/v1/views', 'body' => [
        'name' => 'Matrix', 'icon' => 'layers', 'filter' => ['version' => 1, 'conditions' => []],
        'display' => ['layout' => 'list', 'group_by' => 'none', 'sort' => ['field' => 'rank', 'direction' => 'asc'], 'fields' => ['key', 'title'], 'show_sub_items' => true],
    ]],
    'show a view' => ['GET', '/api/v1/views/{view}', 'params' => fn (MatrixWorld $w) => ['view' => $w->view()->id]],
    'replace a view' => ['PUT', '/api/v1/views/{view}', 'params' => fn (MatrixWorld $w) => ['view' => $w->view()->id]],
    'delete a view' => ['DELETE', '/api/v1/views/{view}', 'params' => fn (MatrixWorld $w) => ['view' => $w->view()->id]],
    'list the own favorites' => ['GET', '/api/v1/favorites'],
    'toggle a favorite' => ['POST', '/api/v1/favorites/toggle'],
    'list the own notifications' => ['GET', '/api/v1/notifications'],
    'mark notifications read' => ['POST', '/api/v1/notifications/read', 'body' => ['all' => true]],
    'mark notifications unread' => ['POST', '/api/v1/notifications/unread', 'body' => ['ids' => ['01jc0000000000000000000000']]],
    'delete a notification' => ['DELETE', '/api/v1/notifications/{notification}', 'params' => fn (MatrixWorld $w) => ['notification' => Notification::factory()->forItem($w->item('project_admin'))->create(['user_id' => $w->account('org_admin')->id])->id]],
    'show the own notification preferences' => ['GET', '/api/v1/notification-preferences'],
    'change the own notification preferences' => ['PUT', '/api/v1/notification-preferences', 'body' => ['preferences' => [['event' => 'comment', 'channel' => 'mail', 'enabled' => false]]]],
    'show the system' => ['GET', '/api/v1/system'],
    'put failed jobs back' => ['POST', '/api/v1/system/failed-jobs/retry'],
    'send a test mail' => ['POST', '/api/v1/system/test-mail'],
    'list webhooks' => ['GET', '/api/v1/webhooks'],
    'create a webhook' => ['POST', '/api/v1/webhooks', 'body' => [
        'name' => 'Matrix', 'url' => 'https://receiver.example.com/hook', 'project_id' => null, 'events' => ['work_item.*'],
        'bot_id' => null, 'active' => true,
    ]],
    'show a webhook' => ['GET', '/api/v1/webhooks/{webhook}', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'replace a webhook' => ['PUT', '/api/v1/webhooks/{webhook}', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'delete a webhook' => ['DELETE', '/api/v1/webhooks/{webhook}', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'renew the secret of a webhook' => ['POST', '/api/v1/webhooks/{webhook}/rotate-secret', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'list the attempts of a webhook' => ['GET', '/api/v1/webhooks/{webhook}/deliveries', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'ping a webhook' => ['POST', '/api/v1/webhooks/{webhook}/ping', 'params' => fn (MatrixWorld $w) => ['webhook' => $w->webhook()->id]],
    'send a delivery again' => ['POST', '/api/v1/webhooks/{webhook}/deliveries/{delivery}/redeliver', 'params' => function (MatrixWorld $w) {
        $webhook = $w->webhook();

        return ['webhook' => $webhook->id, 'delivery' => WebhookDelivery::factory()->for($webhook)->create()->id];
    }],
    'list runners' => ['GET', '/api/v1/runners'],
    'show a runner' => ['GET', '/api/v1/runners/{runner}', 'params' => fn (MatrixWorld $w) => ['runner' => $w->runner()->id]],
    'change a runner' => ['PATCH', '/api/v1/runners/{runner}', 'params' => fn (MatrixWorld $w) => ['runner' => $w->runner()->id]],
    'revoke a runner' => ['DELETE', '/api/v1/runners/{runner}', 'params' => fn (MatrixWorld $w) => ['runner' => $w->runner()->id]],
    'list the MCP servers' => ['GET', '/api/v1/mcp-servers'],
    'show an MCP server' => ['GET', '/api/v1/mcp-servers/{mcpServer}', 'params' => fn (MatrixWorld $w) => ['mcpServer' => McpServer::factory()->create()->id]],
    'create an MCP server' => ['POST', '/api/v1/mcp-servers'],
    'replace an MCP server' => ['PUT', '/api/v1/mcp-servers/{mcpServer}', 'params' => fn (MatrixWorld $w) => ['mcpServer' => McpServer::factory()->create()->id]],
    'list the MCP servers of a project' => ['GET', '/api/v1/projects/{project}/mcp-servers', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'set the MCP servers of a project' => ['PUT', '/api/v1/projects/{project}/mcp-servers', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB'], 'body' => ['mcp_server_ids' => []]],
    'delete an MCP server' => ['DELETE', '/api/v1/mcp-servers/{mcpServer}', 'params' => fn (MatrixWorld $w) => ['mcpServer' => McpServer::factory()->create()->id]],
    'list the skills' => ['GET', '/api/v1/skills'],
    'show a skill' => ['GET', '/api/v1/skills/{skill}', 'params' => fn (MatrixWorld $w) => ['skill' => Skill::factory()->create()->id]],
    'create a skill' => ['POST', '/api/v1/skills'],
    'change a skill' => ['PATCH', '/api/v1/skills/{skill}', 'params' => fn (MatrixWorld $w) => ['skill' => Skill::factory()->create()->id]],
    'delete a skill' => ['DELETE', '/api/v1/skills/{skill}', 'params' => fn (MatrixWorld $w) => ['skill' => Skill::factory()->create()->id]],
    'list the versions of a skill' => ['GET', '/api/v1/skills/{skill}/versions', 'params' => fn (MatrixWorld $w) => ['skill' => Skill::factory()->create()->id]],
    'show a version of a skill' => ['GET', '/api/v1/skills/{skill}/versions/{skillVersion}', 'params' => function (MatrixWorld $w) {
        $skill = Skill::factory()->create();

        return ['skill' => $skill->id, 'skillVersion' => $skill->versions()->sole()->id];
    }],
    'restore a version of a skill' => ['POST', '/api/v1/skills/{skill}/versions/{skillVersion}/restore', 'params' => function (MatrixWorld $w) {
        $skill = Skill::factory()->create();

        return ['skill' => $skill->id, 'skillVersion' => $skill->versions()->sole()->id];
    }],
    'list the proposals of skills' => ['GET', '/api/v1/skill-proposals'],
    'propose a skill' => ['POST', '/api/v1/skill-proposals', 'body' => ['name' => 'route-proposal', 'description' => 'When routes change.', 'body' => 'Check them.', 'reason' => 'Twice by hand.']],
    'read a proposal of a skill' => ['GET', '/api/v1/skill-proposals/{skillProposal}', 'params' => fn (MatrixWorld $w) => ['skillProposal' => SkillProposal::factory()->create()->id]],
    'approve a proposal of a skill' => ['POST', '/api/v1/skill-proposals/{skillProposal}/approve', 'params' => fn (MatrixWorld $w) => ['skillProposal' => SkillProposal::factory()->create()->id]],
    'reject a proposal of a skill' => ['POST', '/api/v1/skill-proposals/{skillProposal}/reject', 'params' => fn (MatrixWorld $w) => ['skillProposal' => SkillProposal::factory()->create()->id], 'body' => ['reason' => 'Too narrow.']],
    'list the skills of a project' => ['GET', '/api/v1/projects/{project}/skills', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'set the skills of a project' => ['PUT', '/api/v1/projects/{project}/skills', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB'], 'body' => ['skill_ids' => []]],
    'read a skill of a project' => ['GET', '/api/v1/projects/{project}/skills/{skill}', 'params' => function (MatrixWorld $w) {
        $skill = Skill::factory()->create();
        ProjectSkill::query()->create(['project_id' => $w->web->id, 'skill_id' => $skill->id]);

        return ['project' => 'WEB', 'skill' => $skill->id];
    }],
    'make a pairing code' => ['POST', '/api/v1/runner-pairings', 'session' => true],
    'show a pairing code' => ['GET', '/api/v1/runner-pairings/{pairing}', 'session' => true, 'params' => fn (MatrixWorld $w) => ['pairing' => CreatePairingCode::run(actor($w->account('org_admin')))['pairing']->id]],
    'show the projects of a bot' => ['GET', '/api/v1/bots/{user}/projects', 'params' => fn (MatrixWorld $w) => ['user' => $w->bot->id]],
    'set the projects of a bot' => ['PUT', '/api/v1/bots/{user}/projects', 'params' => fn (MatrixWorld $w) => ['user' => $w->bot->id]],
    'show the agent of a bot' => ['GET', '/api/v1/bots/{user}/agent', 'params' => fn (MatrixWorld $w) => ['user' => $w->bot->id]],
    'set the agent of a bot' => ['PUT', '/api/v1/bots/{user}/agent', 'params' => fn (MatrixWorld $w) => ['user' => $w->bot->id]],
    'show the GitHub connection' => ['GET', '/api/v1/github'],
    'sync GitHub' => ['POST', '/api/v1/github/sync'],
    'start the manifest flow' => ['POST', '/api/v1/github/manifest', 'session' => true],
    'disconnect a GitHub app' => ['DELETE', '/api/v1/github/apps/{githubApp}', 'session' => true, 'params' => fn (MatrixWorld $w) => ['githubApp' => GitHubApp::factory()->account('feldwerk-routes')->create()->id]],
    'show the repo of a project' => ['GET', '/api/v1/projects/{project}/repository', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'set the repo of a project' => ['PUT', '/api/v1/projects/{project}/repository', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'confirm an unauthorized merge' => ['POST', '/api/v1/projects/{project}/repository/confirm-guard', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'read the log of a CI job' => ['GET', '/api/v1/projects/{project}/ci/jobs/{job}/log', 'params' => fn (MatrixWorld $w) => ['project' => $w->ci('org_admin')->project->identifier, 'job' => '7001']],
    'read the history of a CI job' => ['GET', '/api/v1/projects/{project}/ci/jobs/{job}/history', 'params' => fn (MatrixWorld $w) => ['project' => $w->ci('org_admin')->project->identifier, 'job' => '7001']],
    'read the names of the keys of an environment' => ['GET', '/api/v1/projects/{project}/ci/environments/{environment}', 'params' => fn (MatrixWorld $w) => ['project' => $w->ci('org_admin')->project->identifier, 'environment' => 'production']],
    'start failed CI jobs again' => ['POST', '/api/v1/projects/{project}/ci/runs/{workflowRun}/rerun-failed-jobs', 'params' => fn (MatrixWorld $w) => ['project' => $w->ci('org_admin')->project->identifier, 'workflowRun' => '9001']],
    'list the working rules of the agents' => ['GET', '/api/v1/agent-rules'],
    'set the working rules of a kind of run' => ['PUT', '/api/v1/agent-rules/{kind}', 'params' => fn (MatrixWorld $w) => ['kind' => 'review'], 'body' => ['body' => 'Route rules']],
    'show the agent settings of a project' => ['GET', '/api/v1/projects/{project}/agents', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'set the agent settings of a project' => ['PUT', '/api/v1/projects/{project}/agents', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB'], 'body' => [
        'review_bot_id' => null, 'instructions' => null, 'models' => [], 'max_corrections' => 3, 'max_conflicts' => 2,
        'review_person_prs' => true, 'comment_on_pr' => true, 'merge_method' => 'squash', 'setup_command' => null, 'stop_command' => null, 'teardown_command' => null,
    ]],
    'list the variables of a project' => ['GET', '/api/v1/projects/{project}/variables', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB']],
    'set the variables of a project' => ['PUT', '/api/v1/projects/{project}/variables', 'params' => fn (MatrixWorld $w) => ['project' => 'WEB'], 'body' => ['variables' => [['name' => 'STRIPE_KEY', 'value' => 'sk_test_route']]]],
    'list runs' => ['GET', '/api/v1/runs'],
    'show a run' => ['GET', '/api/v1/runs/{run}', 'params' => fn (MatrixWorld $w) => ['run' => $w->run('org_admin')->id]],
    'show the log of a run' => ['GET', '/api/v1/runs/{run}/events', 'params' => fn (MatrixWorld $w) => ['run' => $w->run('org_admin')->id]],
    'cancel a run' => ['POST', '/api/v1/runs/{run}/cancel', 'params' => fn (MatrixWorld $w) => ['run' => $w->run('org_admin')->id]],
    'start a run again' => ['POST', '/api/v1/runs/{run}/retry', 'params' => fn (MatrixWorld $w) => ['run' => $w->run('org_admin', ['status' => RunStatus::Failed])->id]],
    'list tokens' => ['GET', '/api/v1/tokens'],
    'create a token' => ['POST', '/api/v1/tokens', 'session' => true],
    'revoke a token' => ['DELETE', '/api/v1/tokens/{token}', 'params' => fn (MatrixWorld $w) => ['token' => $w->bot->createToken('Matrix', ['read'])->accessToken->id]],
    'change the own password' => ['PUT', '/api/v1/me/password', 'session' => true],
    'ask to change the own address' => ['POST', '/api/v1/me/email', 'session' => true],
    'show the own second factor' => ['GET', '/api/v1/me/two-factor', 'session' => true],
    'start the setup of the second factor' => ['POST', '/api/v1/me/two-factor', 'session' => true],
    'confirm the second factor' => ['POST', '/api/v1/me/two-factor/confirm', 'session' => true],
    'turn the second factor off' => ['DELETE', '/api/v1/me/two-factor', 'session' => true],
    'make new recovery codes' => ['POST', '/api/v1/me/two-factor/recovery-codes', 'session' => true],
];
