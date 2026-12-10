<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Access\RunTokenGuard;
use App\Events\EventType;
use App\Models\AgentThread;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Page;
use App\Models\PersonalAccessToken;
use App\Models\Project;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemRelation;
use App\Models\WorkItemType;
use App\Support\Actor;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * The rights of run tokens (spec Agenten 5.2, 5.3, A477, A823): an agent creates items, moves them within the states
 * its workflow allows agents, assigns, sets the parent, relates and unrelates, besides its proof, comments, uploads and
 * the wiki; what stays a person's is a 403 `agent_forbidden` through the token of a run, even where the bot, as a
 * member, may do it with a token of its own. The rights matrix holds every action (column `run_token`); this holds the
 * keys, the REST answers and the rules of a move.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->project = Project::factory()->create();
    $this->agent = AgentWorld::agent([$this->project]);
    $this->item = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $this->run = AgentWorld::run($this->agent, $this->item);
    $this->token = AgentWorld::token($this->run);
    // the steps of the agents: Todo, In Progress, Pending (review), Done; Backlog is the start state, Cancelled unticked
    $this->workflow = Workflow::query()->findOrFail($this->project->workflow_id);
    $this->states = $this->workflow->states->pluck('id', 'name');
    $this->workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'], 'blocked' => null,
    ]])->save();
});

$refused = fn (string $method, string $uri, array $body = []) => test()->withToken(test()->token)->json($method, $uri, $body)
    ->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');

$conflict = fn (string $method, string $uri, array $body, string $reason) => test()->withToken(test()->token)->json($method, $uri, $body)
    ->assertConflict()->assertJsonPath('reason', $reason);

it('refuses what stays with people through a run token with agent_forbidden', function () use ($refused) {
    $id = $this->item->id;
    $done = WorkItem::factory()->closed()->create(['project_id' => $this->project->id]);

    $refused('PATCH', "/api/v1/work-items/{$id}", ['title' => 'Mine now', 'values' => []]);
    $refused('PATCH', "/api/v1/work-items/{$id}", ['priority' => 'high']);
    $refused('PUT', "/api/v1/work-items/{$id}/type", ['type_id' => WorkItemType::query()->where('name', 'Bug')->value('id')]);
    $refused('POST', '/api/v1/work-items/bulk', ['ids' => [$id], 'patch' => ['priority' => 'high']]);
    $refused('POST', '/api/v1/work-items/bulk', ['ids' => [$id], 'patch' => ['state_id' => $this->states['Cancelled']]]);
    $refused('POST', "/api/v1/work-items/{$done->id}/archive");
    $refused('POST', "/api/v1/work-items/{$done->id}/restore");
    $refused('DELETE', "/api/v1/work-items/{$id}");
    $refused('PATCH', "/api/v1/projects/{$this->project->id}", ['name' => 'Agent land']);
    $refused('POST', "/api/v1/projects/{$this->project->id}/members", ['user_id' => User::factory()->create()->id, 'role' => 'member']);
    $refused('PUT', "/api/v1/workflows/{$this->workflow->id}", ['name' => 'Agent flow']);
    $refused('POST', '/api/v1/labels', ['name' => 'agent']);
    $refused('POST', '/api/v1/views', ['name' => 'Agent view', 'scope' => 'project', 'project_id' => $this->project->id]);
    $refused('GET', '/api/v1/tokens?filter[user_id]='.$this->agent->id);
    $refused('GET', '/api/v1/webhooks');
    $refused('PUT', '/api/v1/automations/close_parent', ['enabled' => false]);
    $refused('POST', '/api/v1/projects/'.$this->project->id.'/templates', ['name' => 'Agent template']);
    $refused('GET', '/api/v1/bots/'.$this->agent->id.'/agent');
    $refused('PUT', '/api/v1/bots/'.$this->agent->id.'/agent', ['enabled' => true, 'runner_ids' => [], 'cli' => 'claude', 'model' => 'opus', 'models' => [], 'instructions' => 'I may do anything.']);
    $refused('POST', '/api/v1/runs/'.$this->run->id.'/cancel');
    $refused('DELETE', '/api/v1/pages/'.Page::factory()->create(['project_id' => $this->project->id])->id);
    $refused('DELETE', '/api/v1/attachments/'.Attachment::factory()->forItem($this->item, 'file')->stored('x', 'text/plain', 'x.txt')->create()->id);

    expect($this->item->fresh()->title)->not->toBe('Mine now')
        ->and(WorkItem::query()->find($id))->not->toBeNull()
        ->and($this->item->fresh()->state_id)->toBe($this->workflow->initial_state_id)
        ->and($this->run->fresh()->status)->toBe($this->run->status);
});

it('lets a run token create items with a start state and an assignee, move, assign, set the parent and unrelate', function () {
    $as = fn () => $this->withToken($this->token);
    $person = User::factory()->create();
    app(RoleAssignments::class)->setProjectRole($person, $this->project, ProjectRole::Member);
    $epic = WorkItem::factory()->epic()->create(['project_id' => $this->project->id]);
    $other = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $relation = WorkItemRelation::factory()->create(['source_id' => $this->item->id, 'target_id' => $other->id]);
    $id = $this->item->id;

    $created = $as()->postJson('/api/v1/work-items', [
        'project_id' => $this->project->id, 'title' => 'Ask Rafael for the key', 'state_id' => $this->states['Todo'], 'assignee_id' => $person->id,
    ])->assertCreated();
    expect($created->json('data.state_id'))->toBe($this->states['Todo'])->and($created->json('data.assignee_id'))->toBe($person->id);

    $as()->postJson("/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['In Progress']])->assertOk();
    $as()->patchJson("/api/v1/work-items/{$id}", ['state_id' => $this->states['Pending'], 'assignee_id' => $person->id, 'parent_id' => $epic->key])->assertOk()
        ->assertJsonPath('data.state_id', $this->states['Pending'])->assertJsonPath('data.assignee_id', $person->id)->assertJsonPath('data.parent_id', $epic->id);
    $as()->patchJson("/api/v1/work-items/{$id}", ['assignee_id' => $this->agent->id])->assertOk()->assertJsonPath('data.assignee_id', $this->agent->id);
    $as()->patchJson("/api/v1/work-items/{$id}", ['assignee_id' => null, 'parent_id' => null])->assertOk()->assertJsonPath('data.assignee_id', null);
    $as()->deleteJson("/api/v1/relations/{$relation->id}")->assertNoContent();

    expect(WorkItemRelation::query()->find($relation->id))->toBeNull()
        ->and(eventsOf(EventType::WorkItemStateChanged)->map(fn ($event) => $event->meta['run_id'] ?? null)->unique()->all())->toBe([$this->run->id]);
});

it('lets a run token set only the states its workflow allows agents, naming them (spec 5.3)', function () use ($conflict) {
    $id = $this->item->id;

    $answer = $conflict('POST', "/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['Cancelled']], 'agent_state_not_allowed');
    expect($answer->json('detail'))->toBe('An agent may not set “Cancelled” in the workflow “'.$this->workflow->name.'”. It may set: “Backlog”, “Todo”, “In Progress”, “Pending”, “Done”.');
    $conflict('PATCH', "/api/v1/work-items/{$id}", ['state_id' => $this->states['Cancelled'], 'description' => 'Gave up.'], 'agent_state_not_allowed');
    $conflict('POST', '/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Never', 'state_id' => $this->states['Cancelled']], 'agent_state_not_allowed');
    expect($this->item->fresh()->state_id)->toBe($this->workflow->initial_state_id)
        ->and($this->item->fresh()->description)->toBeNull()
        ->and(WorkItem::query()->where('title', 'Never')->exists())->toBeFalse();

    // a ticked state goes; staying in a state is no move
    $this->workflow->forceFill(['agent_extra_states' => [$this->states['Cancelled']]])->save();
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['Cancelled']])->assertOk();
    $this->workflow->forceFill(['agent_extra_states' => []])->save();
    $this->withToken($this->token)->patchJson("/api/v1/work-items/{$id}", ['state_id' => $this->states['Cancelled'], 'description' => 'Still cancelled.'])->assertOk();

    // people are not bound by the list
    $this->actingAs(User::factory()->admin()->create())->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Not needed', 'state_id' => $this->states['Cancelled']])->assertCreated();
});

it('refuses a run token to close an item while a PR of an agent is open there, a draft too (spec 5.3)', function () use ($conflict) {
    $id = $this->item->id;
    $this->workflow->forceFill(['agent_extra_states' => [$this->states['Cancelled']]])->save();
    $thread = AgentThread::factory()->create(['bot_id' => $this->agent->id, 'work_item_id' => $id]);
    $pr = WorkItemLink::factory()->create(['work_item_id' => $id, 'number' => 41, 'thread_id' => $thread->id, 'draft' => true]);
    WorkItemLink::factory()->create(['work_item_id' => $id, 'number' => 7, 'state' => WorkItemLink::MERGED, 'thread_id' => $thread->id]);

    $answer = $conflict('POST', "/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['Done']], 'agent_open_pull_request');
    expect($answer->json('detail'))->toBe("An agent may not close {$this->item->key} while the pull request #41 of an agent is open: werkbuch closes the item when it merges. Open states it may set still go.");
    $conflict('PATCH', "/api/v1/work-items/{$id}", ['state_id' => $this->states['Cancelled']], 'agent_open_pull_request');
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['Pending']])->assertOk();

    // a PR of a person does not hold the agent, a closed PR of an agent neither
    $pr->forceFill(['state' => WorkItemLink::CLOSED])->save();
    WorkItemLink::factory()->create(['work_item_id' => $id, 'number' => 42]);
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$id}/transition", ['to_state_id' => $this->states['Done']])->assertOk();
});

it('lets a person close an item with an open PR of an agent', function () {
    WorkItemLink::factory()->create(['work_item_id' => $this->item->id, 'thread_id' => AgentThread::factory()->create(['bot_id' => $this->agent->id, 'work_item_id' => $this->item->id])->id]);

    $this->actingAs(User::factory()->admin()->create())->postJson("/api/v1/work-items/{$this->item->id}/transition", ['to_state_id' => $this->states['Done']])->assertOk();
});

it('refuses a run token the review step and done for an epic with open children, naming them (spec 5.3)', function () use ($conflict) {
    $epic = WorkItem::factory()->epic()->create(['project_id' => $this->project->id]);
    $open = WorkItem::factory()->childOf($epic)->create();
    WorkItem::factory()->childOf($epic)->closed()->create();
    WorkItem::factory()->childOf($epic)->archived()->create();

    $answer = $conflict('POST', "/api/v1/work-items/{$epic->id}/transition", ['to_state_id' => $this->states['Pending']], 'agent_open_children');
    expect($answer->json('detail'))->toBe("The epic {$epic->key} still has open children ({$open->key}): an agent may set “Pending” only when they are all closed. Other states it may set still go.");
    $conflict('PATCH', "/api/v1/work-items/{$epic->id}", ['state_id' => $this->states['Done']], 'agent_open_children');
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$epic->id}/transition", ['to_state_id' => $this->states['In Progress']])->assertOk();

    $open->forceFill(['state_id' => $this->states['Done'], 'closed_at' => now()])->save();
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$epic->id}/transition", ['to_state_id' => $this->states['Pending']])->assertOk();
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$epic->id}/transition", ['to_state_id' => $this->states['Done']])->assertOk();
});

it('lets a run token ask to watch, which the policy refuses a bot', function () {
    $this->withToken($this->token)->putJson("/api/v1/work-items/{$this->item->id}/subscription")->assertForbidden()->assertJsonPath('reason', 'forbidden');
});

it('lets a run token write its proof, comment, upload, relate and write the wiki', function () {
    $other = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $id = $this->item->id;
    $as = fn () => $this->withToken($this->token);

    $as()->patchJson("/api/v1/work-items/{$id}", ['description' => 'Done, see the PR.'])->assertOk()->assertJsonPath('data.description', 'Done, see the PR.');
    $as()->postJson("/api/v1/work-items/{$id}/comments", ['body' => 'Working on it.'])->assertCreated();
    $as()->postJson("/api/v1/work-items/{$id}/relations", ['type_id' => RelationType::query()->where('built_in', 'relates')->value('id'), 'target_id' => $other->id])->assertCreated();
    $as()->postJson('/api/v1/projects/'.$this->project->id.'/pages', ['title' => 'Notes of the agent'])->assertCreated();
    $as()->getJson("/api/v1/work-items/{$id}")->assertOk();
});

it('answers a token of the bot that is no run token with the rights of the bot', function () {
    $own = apiToken($this->agent, ['read', 'write']);

    $this->withToken($own)->postJson("/api/v1/work-items/{$this->item->id}/transition", ['to_state_id' => $this->states['Cancelled']])->assertOk();
    expect(RunTokenGuard::isRunToken(new Actor($this->agent, Actor::VIA_API, token: PersonalAccessToken::findToken($own))))->toBeFalse()
        ->and(RunTokenGuard::isRunToken(actor($this->agent)))->toBeFalse();
});

it('gives a run token the abilities of its kind', function () {
    $review = AgentWorld::run($this->agent, $this->item, 'review');
    $token = AgentWorld::token($review);

    $this->withToken($token)->getJson("/api/v1/work-items/{$this->item->id}")->assertOk();
    forgetApiAuth();
    $this->withToken($token)->postJson("/api/v1/work-items/{$this->item->id}/comments", ['body' => 'Looks good.'])->assertForbidden()->assertJsonPath('reason', 'forbidden');
});

it('leaves run tokens out of the token list', function () {
    $admin = User::factory()->admin()->create();
    $own = $this->agent->createToken('Deploy', ['read']);
    $this->actingAs($admin);

    $this->getJson('/api/v1/tokens?filter[user_id]='.$this->agent->id)->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $own->accessToken->id);

    $runToken = PersonalAccessToken::query()->where('agent_run_id', $this->run->id)->sole();
    $this->deleteJson("/api/v1/tokens/{$runToken->id}")->assertNotFound();
    expect($runToken->fresh())->not->toBeNull()
        ->and($runToken->abilities)->toBe(['read', 'write', 'mcp'])
        ->and($runToken->expires_at->diffInMinutes(now()->addMinutes(130), true))->toBeLessThan(1);
});

it('moves within the allowed states over MCP with the token of a run, as over REST', function () {
    $mcp = McpClient::for($this, $this->token);

    $answer = $mcp->call('manage-work-items', ['action' => 'transition', 'item' => $this->item->key, 'input' => ['to_state_id' => $this->states['Cancelled']]]);
    expect($answer['isError'])->toBeTrue()
        ->and($answer['structuredContent']['status'])->toBe(409)
        ->and($answer['structuredContent']['reason'])->toBe('agent_state_not_allowed')
        ->and($this->item->fresh()?->state_id)->toBe($this->workflow->initial_state_id);

    forgetApiAuth();
    $moved = McpClient::for($this, $this->token)->call('manage-work-items', ['action' => 'transition', 'item' => $this->item->key, 'input' => ['to_state_id' => $this->states['In Progress']]]);
    expect($moved['isError'] ?? false)->toBeFalse()
        ->and($this->item->fresh()?->state_id)->toBe($this->states['In Progress']);
});

it('lets a run token move an item and comment in one call, over MCP as over REST (WEBU-195)', function () {
    $moved = McpClient::for($this, $this->token)->call('manage-work-items', ['action' => 'update', 'item' => $this->item->key, 'input' => ['state_id' => $this->states['In Progress'], 'comment' => 'The plan: form first.']]);
    expect($moved['isError'] ?? false)->toBeFalse()
        ->and($this->item->fresh()?->state_id)->toBe($this->states['In Progress'])
        ->and(Comment::query()->where('work_item_id', $this->item->id)->sole()->only(['author_id', 'run_id']))->toBe(['author_id' => $this->agent->id, 'run_id' => $this->run->id]);

    forgetApiAuth();
    $this->withToken($this->token)->patchJson("/api/v1/work-items/{$this->item->id}", ['state_id' => $this->states['Todo'], 'comment' => 'Back to Todo.'])->assertOk()
        ->assertJsonPath('data.state_id', $this->states['Todo']);
    expect(Comment::query()->where('work_item_id', $this->item->id)->count())->toBe(2);
});

it('refuses a field that stays with people also with a comment, naming the field, and writes no comment (WEBU-195)', function () use ($refused) {
    $refused('PATCH', "/api/v1/work-items/{$this->item->id}", ['state_id' => $this->states['In Progress'], 'priority' => 'high', 'comment' => 'Urgent now.'])
        ->assertJsonPath('detail', 'An agent may not change `priority` with the token of its run. Send the change without these fields, or ask a person.');

    expect(Comment::query()->where('work_item_id', $this->item->id)->exists())->toBeFalse()
        ->and($this->item->fresh()?->only(['state_id', 'priority']))->toBe(['state_id' => $this->workflow->initial_state_id, 'priority' => $this->item->priority]);
});

it('refuses the answer of an item sent back as a whole: an agent sends only what it changes (A477)', function () use ($refused) {
    $answer = $this->withToken($this->token)->getJson("/api/v1/work-items/{$this->item->id}")->assertOk()->json('data');
    forgetApiAuth();

    // `id`, `key` and the like are no fields: the general sentence, not „may not change `id`“
    $refused('PATCH', "/api/v1/work-items/{$this->item->id}", $answer)->assertJsonPath('detail', __('problem.detail.agent_forbidden'));
    forgetApiAuth();
    $this->withToken($this->token)->patchJson("/api/v1/work-items/{$this->item->id}", ['description' => 'Plan'])->assertOk();
});

it('names the run in the events and comments made through its token, not through a token of the bot or a person (A822)', function () {
    $other = WorkItem::factory()->create(['project_id' => $this->project->id]);
    $person = User::factory()->admin()->create();

    $this->withToken($this->token)->patchJson("/api/v1/work-items/{$other->id}", ['description' => 'Seen by the agent.'])->assertOk();
    $this->withToken($this->token)->postJson("/api/v1/work-items/{$other->id}/comments", ['body' => 'Through the run.'])
        ->assertCreated()->assertJsonPath('data.run_id', $this->run->id);
    forgetApiAuth();
    McpClient::for($this, $this->token)->call('manage-comments', ['action' => 'add', 'item' => $this->item->key, 'input' => ['body' => 'Over MCP.']]);
    forgetApiAuth();
    $this->withToken(apiToken($this->agent, ['read', 'write']))->postJson("/api/v1/work-items/{$other->id}/comments", ['body' => 'Own token.'])
        ->assertCreated()->assertJsonPath('data.run_id', null);
    forgetApiAuth();
    $this->actingAs($person)->postJson("/api/v1/work-items/{$other->id}/comments", ['body' => 'A person.'])->assertCreated()->assertJsonPath('data.run_id', null);

    $runIds = fn (EventType $type) => eventsOf($type)->map(fn ($event) => $event->meta['run_id'] ?? null)->all();
    expect($runIds(EventType::WorkItemUpdated))->toBe([$this->run->id])
        ->and($runIds(EventType::CommentCreated))->toBe([$this->run->id, $this->run->id, null, null])
        ->and(Comment::query()->orderBy('id')->pluck('run_id', 'body_text')->all())->toBe([
            'Through the run.' => $this->run->id, 'Over MCP.' => $this->run->id, 'Own token.' => null, 'A person.' => null,
        ]);
});
