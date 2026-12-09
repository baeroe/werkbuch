<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\AgentRuns\CancelRun;
use App\Actions\Agents\FollowEvent;
use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Events\EventType;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Event;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\Mcp\McpClient;

/*
 * WEBU-187: a bot an org admin switched on (`wakes_agents`) starts agents with its own token like an agent at another
 * ticket: assigning and Todo wake, counted against the brake, a held ticket it does not start (409). Without the switch
 * nothing changes.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'In Review', 'icon' => StateIcon::Circle, 'category' => StateCategory::Started, 'position' => 9]);
    $this->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'ready' => $this->states['Todo'], 'working' => $this->states['In Progress'], 'review' => $this->states['In Review'],
        'merged' => $this->states['Done'], 'blocked' => $this->states['Pending'],
    ]])->save();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->kira = AgentWorld::agent([$this->project]);
    $this->otto = AgentWorld::agent([$this->project], [], 'Otto');
    foreach ([$this->kira, $this->otto] as $bot) {
        $bot->forceFill(['owner_id' => $this->mara->id])->save();
    }
});

/** An item of the project in a state. */
$item = fn (string $state = 'Todo', array $attributes = []) => WorkItem::factory()->for(test()->project)->create(['state_id' => test()->states[$state], ...$attributes]);

/** A bot of Mara with a token of its own, in the project with the role; switched on unless said otherwise. */
$manager = function (bool $wakes = true, ProjectRole $role = ProjectRole::Member, string $name = 'Lea'): array {
    $bot = User::factory()->bot(test()->mara)->create(['name' => $name, 'wakes_agents' => $wakes]);
    app(RoleAssignments::class)->setProjectRole($bot, test()->project, $role);

    return [$bot, apiToken($bot, ['read', 'write'])];
};

it('starts an agent for an assignment, a move to Todo and a new item of a switched on bot, and names the bot', function () use ($item, $manager) {
    [$lea, $token] = $manager();

    $ticket = $item();
    $this->withToken($token)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    $run = AgentRun::query()->where('work_item_id', $ticket->id)->sole();
    expect($run->only(['bot_id', 'light']))->toBe(['bot_id' => $this->kira->id, 'light' => false])
        ->and($run->causes)->toBe([['kind' => 'assigned']])
        ->and(Event::query()->findOrFail($run->trigger_event_id)->actor_id)->toBe($lea->id)
        ->and($run->thread->corrections)->toBe(0);

    $later = $item('Backlog', ['assignee_id' => $this->kira->id]);
    $this->withToken($token)->patchJson("/api/v1/work-items/{$later->id}", ['state_id' => $this->states['Todo']])->assertOk();
    expect(AgentRun::query()->where('work_item_id', $later->id)->sole()->bot_id)->toBe($this->kira->id);

    $made = $this->withToken($token)->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Fix the footer', 'state_id' => $this->states['Todo'], 'assignee_id' => $this->otto->id])
        ->assertCreated()->json('data.id');
    expect(AgentRun::query()->where('work_item_id', $made)->sole()->bot_id)->toBe($this->otto->id);

    // one in the Backlog waits, as for a person
    $this->withToken($token)->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Some day', 'state_id' => $this->states['Backlog'], 'assignee_id' => $this->otto->id])->assertCreated();
    expect(AgentRun::query()->count())->toBe(3);
});

it('starts nothing for a bot without the switch, and the switch gives no rights', function () use ($item, $manager) {
    [, $token] = $manager(false);
    $ticket = $item();
    $this->withToken($token)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    $later = $item('Backlog', ['assignee_id' => $this->kira->id]);
    $this->withToken($token)->patchJson("/api/v1/work-items/{$later->id}", ['state_id' => $this->states['Todo']])->assertOk();
    expect(AgentRun::query()->count())->toBe(0);

    app('auth')->forgetGuards();
    [, $viewer] = $manager(role: ProjectRole::Viewer, name: 'Vera');
    $other = $item();
    $this->withToken($viewer)->patchJson("/api/v1/work-items/{$other->id}", ['assignee_id' => $this->kira->id])->assertForbidden();
    expect(AgentRun::query()->count())->toBe(0)->and($other->fresh()->assignee_id)->toBeNull();
});

it('counts two switched on bots passing a ticket between agents against the brake until a person decides', function () use ($item, $manager) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'max_corrections' => 1]);
    [, $lea] = $manager();
    [, $max] = $manager(name: 'Max');
    $ticket = $item();

    $this->withToken($lea)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    AgentRun::query()->sole()->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();

    app('auth')->forgetGuards();
    $this->withToken($max)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->otto->id])->assertOk();
    $otto = AgentRun::query()->where('bot_id', $this->otto->id)->sole();
    expect($otto->thread->corrections)->toBe(1);
    $otto->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();

    app('auth')->forgetGuards();
    $this->withToken($lea)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    expect(AgentRun::query()->count())->toBe(2)
        ->and(AgentThread::query()->latest('id')->first()->only(['bot_id', 'status', 'pause_reason']))->toBe(['bot_id' => $this->kira->id, 'status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($ticket->fresh()->assignee_id)->toBe($this->mara->id);
});

it('refuses a held ticket to bots: a switched on one assigning, Todo and starting again, any other starting again; a person starts it', function () use ($item, $manager) {
    [, $token] = $manager();
    $ticket = $item();
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();
    $run->forceFill(['status' => RunStatus::Running])->save();
    CancelRun::run(actor($this->mara), $run);
    $run->forceFill(['status' => RunStatus::Canceled, 'finished_at' => now()])->save();
    expect(AgentThread::query()->sole()->pause_reason)->toBe('needs_person');
    UpdateWorkItem::run(actor($this->mara), $ticket->fresh(), ['assignee_id' => $this->mara->id, 'state_id' => $this->states['Backlog']]);

    foreach ([['assignee_id' => $this->otto->id], ['assignee_id' => $this->kira->id], ['state_id' => $this->states['Todo']], ['state_id' => $this->states['In Progress']]] as $change) {
        $this->withToken($token)->patchJson("/api/v1/work-items/{$ticket->id}", $change)->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    }
    $this->withToken($token)->postJson("/api/v1/runs/{$run->id}/retry")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    expect(AgentRun::query()->count())->toBe(1);

    // to a person it may give it
    $this->withToken($token)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->mara->id])->assertOk();

    // a bot without the switch may assign, it wakes no agent, but it does not start the held ticket again either (WEBU-191)
    app('auth')->forgetGuards();
    [, $plain] = $manager(false, name: 'Max');
    $this->withToken($plain)->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    $this->withToken($plain)->postJson("/api/v1/runs/{$run->id}/retry")->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    expect(AgentRun::query()->count())->toBe(1)->and(AgentThread::query()->sole()->status)->toBe('paused');
    UpdateWorkItem::run(actor($this->mara), $ticket->fresh(), ['assignee_id' => $this->mara->id]);

    $this->actingAs($this->mara)->postJson("/api/v1/runs/{$run->id}/retry")->assertCreated();
    expect(AgentRun::query()->count())->toBe(2)->and(AgentThread::query()->sole()->status)->toBe('open');
});

it('lets only org admins switch a bot on, over REST and MCP, and shows the switch only with bots', function () use ($manager) {
    [$lea, $token] = $manager(false);
    $this->getJson("/api/v1/users/{$lea->id}", ['Authorization' => "Bearer {$token}"])->assertOk()->assertJsonPath('data.wakes_agents', false);

    // the bot itself may not, a member neither
    $this->withToken($token)->patchJson("/api/v1/users/{$lea->id}", ['wakes_agents' => true])->assertForbidden();
    app('auth')->forgetGuards();
    $this->actingAs(User::factory()->create())->patchJson("/api/v1/users/{$lea->id}", ['wakes_agents' => true])->assertForbidden();
    expect($lea->fresh()->wakes_agents)->toBeFalse();

    $this->actingAs($this->mara)->patchJson("/api/v1/users/{$lea->id}", ['wakes_agents' => true])->assertOk()->assertJsonPath('data.wakes_agents', true);
    expect(eventsOf(EventType::UserUpdated, $lea)->sole()->changes)->toBe(['wakes_agents' => ['old' => false, 'new' => true]]);
    $this->actingAs($this->mara)->patchJson("/api/v1/users/{$this->mara->id}", ['wakes_agents' => true])->assertUnprocessable()->assertJsonValidationErrors('wakes_agents');
    $this->actingAs($this->mara)->getJson("/api/v1/users/{$this->mara->id}")->assertOk()->assertJsonMissingPath('data.wakes_agents');

    app('auth')->forgetGuards();
    $mcp = McpClient::for($this, apiToken($this->mara, ['read', 'write', 'mcp']));
    $off = $mcp->call('manage-people', ['action' => 'update-user', 'id' => $lea->id, 'input' => ['wakes_agents' => false]]);
    expect($off['isError'])->toBeFalse((string) json_encode($off))
        ->and($off['structuredContent']['data']['wakes_agents'])->toBeFalse()
        ->and($mcp->call('people', ['action' => 'get-user', 'id' => $lea->id])['structuredContent']['data']['wakes_agents'])->toBeFalse();
});

/*
 * WEBU-188: comments of a switched on bot with its own token ask like a person, wake an agent waiting on Pending (a
 * round of the brake) and steer a running code run (SteeringTest); past Brakes::BOT_COMMENTS without a comment of a
 * person in between they wake nothing.
 */

/** A comment over REST with the token. */
$comment = fn (string $token, WorkItem $ticket, string $body) => test()->withToken($token)->postJson("/api/v1/work-items/{$ticket->id}/comments", ['body' => $body])->assertCreated()->json('data.id');

it('answers a mention of a switched on bot in a light run that names the bot, and wakes an agent waiting on Pending', function () use ($item, $manager, $comment) {
    [, $token] = $manager();
    $ticket = $item('In Progress', ['assignee_id' => $this->mara->id]);

    $asked = $comment($token, $ticket, "@{$this->kira->handle} where is the footer?");
    $run = AgentRun::query()->sole();
    expect($run->only(['bot_id', 'light', 'thread_id']))->toBe(['bot_id' => $this->kira->id, 'light' => true, 'thread_id' => null])
        ->and($run->causes)->toBe([['kind' => 'comment', 'comment_ids' => [$asked]]])
        ->and($run->context['author'])->toBe('Lea');
    $run->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();

    // an item of Kira waiting for a person: any comment of the bot wakes her, as a round of the brake
    $waiting = $item();
    UpdateWorkItem::run(actor($this->mara), $waiting, ['assignee_id' => $this->kira->id]);
    AgentRun::query()->where('work_item_id', $waiting->id)->sole()->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    $waiting->forceFill(['state_id' => $this->states['Pending']])->save();

    $answer = $comment($token, $waiting, 'The office number is in the wiki.');
    $woke = AgentRun::query()->where('work_item_id', $waiting->id)->latest('id')->first();
    expect($woke->causes)->toBe([['kind' => 'comment', 'comment_ids' => [$answer]]])
        ->and($woke->context['author'])->toBe('Lea')
        ->and($woke->thread->corrections)->toBe(1);
});

it('wakes nothing for comments of a bot without the switch', function () use ($item, $manager, $comment) {
    [, $token] = $manager(false);
    $comment($token, $item(), "@{$this->kira->handle} where is the footer?");

    $waiting = $item();
    UpdateWorkItem::run(actor($this->mara), $waiting, ['assignee_id' => $this->kira->id]);
    AgentRun::query()->sole()->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    $waiting->forceFill(['state_id' => $this->states['Pending']])->save();
    $comment($token, $waiting, 'The office number is in the wiki.');

    expect(AgentRun::query()->count())->toBe(1);
});

it('stops waking for comments of bots past the limit, says so once, and goes on after a comment of a person', function () use ($item, $manager, $comment) {
    [, $token] = $manager();
    $ticket = $item('In Progress', ['assignee_id' => $this->mara->id]);
    $ask = function () use ($comment, $token, $ticket): void {
        $comment($token, $ticket, "@{$this->kira->handle} and now?");
        AgentRun::query()->where('status', '!=', RunStatus::Succeeded->value)->update(['status' => RunStatus::Succeeded->value, 'finished_at' => now()]);
    };

    foreach (range(1, Brakes::BOT_COMMENTS) as $ignored) {
        $ask();
    }
    // the first past the limit mentions two agents: one note
    $comment($token, $ticket, "@{$this->kira->handle} @{$this->otto->handle} and now?");
    $ask();
    $notes = Comment::query()->where('author_id', User::defaultBot()->id)->pluck('body_text')->all();
    expect(AgentRun::query()->count())->toBe(Brakes::BOT_COMMENTS)
        ->and($notes)->toHaveCount(1)
        ->and($notes[0])->toContain('A person has to comment');

    AddComment::run(actor($this->mara), $ticket, ['body' => 'Lea, stop asking.']);
    $ask();
    expect(AgentRun::query()->count())->toBe(Brakes::BOT_COMMENTS + 1);
});

it('counts comments of bots in their order, not when their events come, and says why also after a comment that asked nothing', function () use ($item, $manager, $comment) {
    [, $token] = $manager();
    $ticket = $item('In Progress', ['assignee_id' => $this->mara->id]);

    // all comments stand before the consumer reads the first event; the sixth asks nothing, the seventh is past the limit
    consumers();
    foreach (range(1, Brakes::BOT_COMMENTS) as $ignored) {
        $comment($token, $ticket, "@{$this->kira->handle} and now?");
    }
    $comment($token, $ticket, 'A note of the build.');
    $comment($token, $ticket, "@{$this->kira->handle} and now?");

    consumers(AgentConsumer::class);
    $answers = eventsOf(EventType::BotMentioned)->map(fn (Event $event) => FollowEvent::run(Actor::system(User::defaultBot(), 'agents'), $event))->all();
    expect($answers)->toBe([...array_fill(0, Brakes::BOT_COMMENTS, 'comment'), 'ignored'])
        ->and(Comment::query()->where('author_id', User::defaultBot()->id)->count())->toBe(1);
});
