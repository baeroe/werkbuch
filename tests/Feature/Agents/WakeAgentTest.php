<?php

use App\Actions\AgentRuns\CancelRun;
use App\Actions\Agents\FollowEvent;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\SaveAgentConfig;
use App\Actions\Agents\WakeAgent;
use App\Actions\Comments\AddComment;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\WokeBy;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Events\EventType;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemRelation;
use App\Support\Actor;
use Tests\Support\AgentWorld;

/*
 * WEBU-120, spec Agenten 4: every cause goes through one door (WakeAgent) with at most one run of work per ticket and
 * bot; what comes while it runs waits at the strand. Agents wake each other only for assignments and Todo at other
 * tickets, a held ticket goes on only by a person, and an agent waking a ticket again counts against the brake.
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
    $this->system = Actor::system(User::defaultBot(), 'test');
});

/** An item of the project in a state. */
$item = fn (string $state = 'Todo', array $attributes = []) => WorkItem::factory()->for(test()->project)->create(['state_id' => test()->states[$state], ...$attributes]);

/** A run ends as the runner reports it: succeeded unless said otherwise. */
$end = function (AgentRun $run, array $result = []): string {
    $run->forceFill(['status' => RunStatus::Succeeded, 'started_at' => $run->started_at ?? now()->subMinute(), 'finished_at' => now(), 'result' => $result])->save();

    return HandleRunResult::run(test()->system, $run);
};

/** The token of a running run of a bot at an item: what the agent does through it carries the run. */
$session = function (User $bot, WorkItem $at): array {
    $run = AgentWorld::run($bot, $at, 'task', ['status' => RunStatus::Running, 'started_at' => now()->subMinute(), 'light' => true]);

    return [$run, AgentWorld::token($run)];
};

it('gives a waiting run every cause and keeps what comes while it runs at the strand for its end', function () use ($item, $end) {
    $ticket = $item();
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();

    // a question joins the run that waits: one run, both causes, the question in its prompt
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} mind the footer."]);
    expect(AgentRun::query()->count())->toBe(1)
        ->and(array_column($run->fresh()->causes, 'kind'))->toBe(['assigned', 'comment'])
        ->and($run->fresh()->context['question'])->toBe("@{$this->kira->handle} mind the footer.");
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} and the header."]);
    expect($run->fresh()->context['question'])->toBe("@{$this->kira->handle} mind the footer.\n\n@{$this->kira->handle} and the header.");

    // while it runs, a cause waits at the strand, once, and the end wakes with it
    $run->forceFill(['status' => RunStatus::Running, 'started_at' => now()->subMinute()])->save();
    $cause = ['kind' => 'unblocked', 'keys' => ['WEBU-9']];
    expect(WakeAgent::run($this->system, $ticket, $this->kira, $cause))->toBeNull()
        ->and(WakeAgent::run($this->system, $ticket, $this->kira, $cause))->toBeNull()
        ->and($run->thread->fresh()->pending_causes)->toBe([['cause' => $cause, 'context' => [], 'by' => 'werkbuch']]);
    AgentWorld::sets($run, $ticket, $this->states['In Progress']);

    expect($end($run))->toBe('woke')
        ->and(AgentRun::query()->latest('id')->first()->only(['causes', 'thread_id']))->toBe(['causes' => [$cause], 'thread_id' => $run->thread_id])
        ->and($run->thread->fresh()->pending_causes)->toBeNull();
});

it('starts a ticket an agent made in Todo for itself, not one in the Backlog, and one it moved to Todo for another', function () use ($item, $session) {
    $epic = $item('In Progress', ['assignee_id' => $this->kira->id]);
    [, $token] = $session($this->kira, $epic);

    $this->withToken($token)->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Later', 'state_id' => $this->states['Backlog'], 'assignee_id' => $this->kira->id])->assertCreated();
    expect(AgentRun::query()->wokeBy('assigned')->where('work_item_id', '!=', $epic->id)->count())->toBe(0);

    $made = $this->withToken($token)->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Fix the footer', 'state_id' => $this->states['Todo'], 'assignee_id' => $this->kira->id])
        ->assertCreated()->json('data.id');
    expect(AgentRun::query()->wokeBy('assigned')->where('work_item_id', '!=', $epic->id)->sole()->only(['work_item_id', 'light']))->toBe(['work_item_id' => $made, 'light' => false]);

    // a ticket of Otto moved to Todo by Kira's run: Otto begins
    $otto = $item('Backlog', ['assignee_id' => $this->otto->id]);
    $this->withToken($token)->patchJson("/api/v1/work-items/{$otto->id}", ['state_id' => $this->states['Todo']])->assertOk();
    expect(AgentRun::query()->where('work_item_id', $otto->id)->sole()->bot_id)->toBe($this->otto->id);
});

it('lets a light run take the ticket it runs at: then the work begins with a strand (spec Agenten 4.2)', function () use ($item, $end) {
    $ticket = $item();
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} how would you do this?"]);
    $question = AgentRun::query()->sole();
    expect([$question->light, $question->thread_id])->toBe([true, null]);
    $question->forceFill(['status' => RunStatus::Running])->save();

    // the session takes the ticket through its token: no wake mid-session, its end looks
    $this->withToken(AgentWorld::token($question))->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    expect(AgentRun::query()->count())->toBe(1);

    expect($end($question->fresh(), ['text' => 'I take it.']))->toBe('handed');
    $work = AgentRun::query()->latest('id')->first();
    expect($work->only(['light', 'causes']))->toBe(['light' => false, 'causes' => [['kind' => 'assigned']]])
        ->and($work->thread->work_item_id)->toBe($ticket->id)
        ->and($work->thread->corrections)->toBe(0);
});

it('answers a question at a blocked ticket in Todo, leaves it as it is and starts it later as usual', function () use ($item, $end) {
    $ticket = $item('Todo', ['assignee_id' => $this->kira->id]);
    $blocker = $item('Todo', ['assignee_id' => $this->mara->id]);
    WorkItemRelation::factory()->blocks()->create(['source_id' => $blocker->id, 'target_id' => $ticket->id]);
    expect(WakeAgent::run($this->system, $ticket, $this->kira, ['kind' => 'assigned']))->toBeNull();

    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} how will you start?"]);
    $answer = AgentRun::query()->sole();
    expect([$answer->light, $answer->thread_id])->toBe([true, null])
        ->and($end($answer, ['text' => 'With the footer.']))->toBe('answered')
        ->and($ticket->fresh()->state_id)->toBe($this->states['Todo'])
        ->and(AgentThread::query()->count())->toBe(0);

    UpdateWorkItem::run(actor($this->mara), $blocker, ['state_id' => $this->states['Done']]);
    $task = AgentRun::query()->latest('id')->first();
    expect($task->causes)->toBe([['kind' => 'assigned']])->and($task->thread?->work_item_id)->toBe($ticket->id);
});

it('wakes an agent whose ticket waits on Pending for a comment of a person, for its blocker leaving, never for a bot', function () use ($item) {
    $ticket = $item('Pending', ['assignee_id' => $this->kira->id]);
    $blocker = $item('Todo', ['assignee_id' => $this->mara->id]);
    $relation = WorkItemRelation::factory()->blocks()->create(['source_id' => $blocker->id, 'target_id' => $ticket->id]);

    AddComment::run(actor($this->otto), $ticket, ['body' => 'I am a bot.']);
    expect(AgentRun::query()->count())->toBe(0);

    AddComment::run(actor($this->mara), $ticket, ['body' => 'The key is in the safe.']);
    $run = AgentRun::query()->sole();
    expect($run->causes[0]['kind'])->toBe('comment')->and($run->light)->toBeFalse()->and($run->thread->work_item_id)->toBe($ticket->id);

    // the relation goes: the waiting run takes the cause, no key to name
    $run->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    $this->actingAs($this->mara)->deleteJson("/api/v1/relations/{$relation->id}")->assertNoContent();
    expect(AgentRun::query()->latest('id')->first()->causes)->toBe([['kind' => 'unblocked', 'keys' => []]]);

    // a closed blocker names its key; a comment at a ticket of a bot that does not wait wakes nothing
    $other = $item('Pending', ['assignee_id' => $this->kira->id]);
    $key = $item('Todo');
    WorkItemRelation::factory()->blocks()->create(['source_id' => $key->id, 'target_id' => $other->id]);
    UpdateWorkItem::run(actor($this->mara), $key, ['state_id' => $this->states['Done']]);
    expect(AgentRun::query()->where('work_item_id', $other->id)->sole()->causes)->toBe([['kind' => 'unblocked', 'keys' => [$key->key]]]);
    $busy = $item('In Progress', ['assignee_id' => $this->kira->id]);
    AddComment::run(actor($this->mara), $busy, ['body' => 'Nice.']);
    expect(AgentRun::query()->where('work_item_id', $busy->id)->count())->toBe(0);
});

it('holds a ticket a person stopped: an agent may neither give it to an agent nor move it on, a person may (spec Agenten 4.4)', function () use ($item, $session) {
    $child = $item();
    UpdateWorkItem::run(actor($this->mara), $child, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();
    $run->forceFill(['status' => RunStatus::Running])->save();
    CancelRun::run(actor($this->mara), $run);
    $thread = AgentThread::query()->sole();
    expect($thread->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    // the ticket stays with Kira; werkbuch itself wakes nothing at the held strand
    expect($child->fresh()->assignee_id)->toBe($this->kira->id)
        ->and(WakeAgent::run($this->system, $child->fresh(), $this->kira, ['kind' => 'unblocked', 'keys' => []]))->toBeNull()
        ->and(AgentRun::query()->count())->toBe(1);

    // the epic agent at another ticket tries to start it again: 409, for an assignment to a bot and a move on
    $epic = $item('In Progress', ['assignee_id' => $this->otto->id]);
    [, $token] = $session($this->otto, $epic);
    foreach ([['assignee_id' => $this->otto->id], ['state_id' => $this->states['Todo']], ['state_id' => $this->states['In Progress']]] as $change) {
        $this->withToken($token)->patchJson("/api/v1/work-items/{$child->id}", $change)->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    }
    // to a person it may give it
    $this->withToken($token)->patchJson("/api/v1/work-items/{$child->id}", ['assignee_id' => $this->mara->id])->assertOk();

    // a person gives it back: the strand goes on, its brakes start again
    $thread->forceFill(['corrections' => 2])->save();
    UpdateWorkItem::run(actor($this->mara), $child->fresh(), ['assignee_id' => $this->kira->id]);
    expect($thread->fresh()->only(['status', 'corrections']))->toBe(['status' => 'open', 'corrections' => 0])
        ->and(AgentRun::query()->latest('id')->first()->thread_id)->toBe($thread->id);
});

it('counts two agents passing a ticket to each other against the brake until a person has to decide (spec Agenten 4.4)', function () use ($item, $end) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'max_corrections' => 1]);
    $ticket = $item();
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $kira = AgentRun::query()->sole();
    $kira->forceFill(['status' => RunStatus::Running])->save();

    // Kira gives it to Otto: the first wake by an agent at a ticket a strand worked on counts one round
    $this->withToken(AgentWorld::token($kira))->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->otto->id])->assertOk();
    expect($end($kira->fresh()))->toBe('handed');
    $otto = AgentRun::query()->latest('id')->first();
    expect($otto->bot_id)->toBe($this->otto->id)->and($otto->thread->corrections)->toBe(1);

    // Otto gives it back: the brake holds, the ticket waits for a person
    $otto->forceFill(['status' => RunStatus::Running])->save();
    app('auth')->forgetGuards(); // the guard keeps the account of the request before
    $this->withToken(AgentWorld::token($otto))->patchJson("/api/v1/work-items/{$ticket->id}", ['assignee_id' => $this->kira->id])->assertOk();
    expect($end($otto->fresh()))->toBe('taken')
        ->and(AgentRun::query()->count())->toBe(2)
        ->and(AgentThread::query()->latest('id')->first()->only(['bot_id', 'status', 'pause_reason']))->toBe(['bot_id' => $this->kira->id, 'status' => 'paused', 'pause_reason' => 'needs_person'])
        ->and($ticket->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->mara->id]);
});

it('lets a cause wait while the agent is off, stops its running runs and lets the waiting run go when it is on again', function () use ($item) {
    $config = AgentConfig::query()->where('bot_id', $this->kira->id)->sole();
    $input = fn (bool $enabled) => ['enabled' => $enabled, 'runner_ids' => [], 'cli' => $config->cli->value, 'model' => $config->model, 'models' => []];
    $busy = $item('Todo');
    UpdateWorkItem::run(actor($this->mara), $busy, ['assignee_id' => $this->kira->id]);
    $running = AgentRun::query()->sole();
    $running->forceFill(['status' => RunStatus::Running])->save();

    SaveAgentConfig::run(actor($this->mara), $this->kira, $input(false));
    expect($running->fresh()->status)->toBe(RunStatus::Canceling)
        ->and(AgentThread::query()->sole()->pause_reason)->toBe('needs_person');

    $ticket = $item('Todo');
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $waiting = AgentRun::query()->where('work_item_id', $ticket->id)->sole();
    expect($waiting->only(['status', 'waiting_reason']))->toBe(['status' => RunStatus::Waiting, 'waiting_reason' => 'agent_off']);

    AgentWorld::runner();
    SaveAgentConfig::run(actor($this->mara), $this->kira, $input(true));
    expect($waiting->fresh()->status)->toBe(RunStatus::Queued);
});

it('follows no change of an agent at the ticket of its own session, and no other event of an agent in a run', function () use ($item, $session) {
    $ticket = $item('Backlog', ['assignee_id' => $this->otto->id]);
    [$run, $token] = $session($this->kira, $ticket);
    $this->withToken($token)->patchJson("/api/v1/work-items/{$ticket->id}", ['state_id' => $this->states['Todo']])->assertOk();
    expect(FollowEvent::run($this->system, eventsOf(EventType::WorkItemStateChanged)->last()))->toBe('ignored')
        ->and(AgentRun::query()->where('bot_id', $this->otto->id)->count())->toBe(0);

    // a comment of the run at another ticket wakes nobody
    $other = $item('Pending', ['assignee_id' => $this->otto->id]);
    $this->withToken($token)->postJson("/api/v1/work-items/{$other->id}/comments", ['body' => 'Done on my side.'])->assertCreated();
    expect(AgentRun::query()->where('bot_id', $this->otto->id)->count())->toBe(0)->and($run->fresh()->status)->toBe(RunStatus::Running);
});

it('gives a waiting question the strand once the ticket is the agent’s, and starts no epic before Todo', function () use ($item) {
    $ticket = $item();
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} can you take this?"]);
    $run = AgentRun::query()->sole();
    expect([$run->light, $run->thread_id])->toBe([true, null]);

    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $run = $run->fresh();
    expect(AgentRun::query()->count())->toBe(1)
        ->and($run->light)->toBeFalse()->and($run->thread?->work_item_id)->toBe($ticket->id)
        ->and(array_key_exists('start_head', $run->context))->toBeTrue()
        ->and(array_column($run->causes, 'kind'))->toBe(['comment', 'assigned']);

    // an epic in the Backlog waits for Todo
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['Backlog'], 'assignee_id' => $this->kira->id]);
    WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    expect(WakeAgent::run($this->system, $epic, $this->kira, ['kind' => 'assigned'], [], WokeBy::Person))->toBeNull()
        ->and(AgentThread::query()->where('work_item_id', $epic->id)->exists())->toBeFalse();
});

it('wakes for a conflict only while the ticket stands on review with the agent (Agenten 7.1)', function () use ($item) {
    $ticket = $item('In Progress', ['assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $ticket->id, 'pr_number' => 3, 'branch' => 'agent/x']);

    expect(WakeAgent::pullRequest($this->system, $thread, 'conflict', 'conflict', str_repeat('a', 40)))->toBeNull();
    $ticket->forceFill(['state_id' => $this->states['In Review']])->save();
    expect(WakeAgent::pullRequest($this->system, $thread, 'conflict', 'conflict', str_repeat('a', 40))?->causes[0]['reason'])->toBe('conflict');
});

it('lets a second question and an assignment wait for the light run that works at the ticket: one run at a time (spec Agenten 4.2)', function () use ($item, $end) {
    $ticket = $item();
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} where is the footer?"]);
    $answer = AgentRun::query()->sole();
    $answer->forceFill(['status' => RunStatus::Running])->save();

    // a second mention and an assignment while it answers: no second run, both wait for its end
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} and the header?"]);
    AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} and the header?"]);
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $thread = AgentThread::query()->sole();
    expect(AgentRun::query()->count())->toBe(1)
        ->and($answer->fresh()->context['pending_causes'])->toHaveCount(2)
        ->and(array_column(array_column($thread->pending_causes, 'cause'), 'kind'))->toBe(['assigned']);

    // its end wakes with them: one run at the new strand with all three causes
    expect($end($answer->fresh(), ['text' => 'In the shell.']))->toBe('woke');
    $next = AgentRun::query()->latest('id')->first();
    expect(AgentRun::query()->count())->toBe(2)
        ->and(array_column($next->causes, 'kind'))->toBe(['comment', 'comment', 'assigned'])
        ->and([$next->light, $next->thread_id])->toBe([false, $thread->id])
        ->and($thread->fresh()->pending_causes)->toBeNull();
});

it('wakes with what waited for a light run when it fails or a person cancels it: nothing stays behind', function () use ($item) {
    foreach (['cancel', RunStatus::Failed, RunStatus::TimedOut] as $how) {
        $ticket = $item();
        AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} where is the footer?"]);
        $answer = AgentRun::query()->where('work_item_id', $ticket->id)->sole();
        $answer->forceFill(['status' => RunStatus::Running, 'started_at' => now()->subMinute()])->save();
        UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
        AddComment::run(actor($this->mara), $ticket, ['body' => "@{$this->kira->handle} and the header?"]);
        $thread = AgentThread::query()->where('work_item_id', $ticket->id)->sole();
        expect(AgentRun::query()->where('work_item_id', $ticket->id)->count())->toBe(1);

        if ($how === 'cancel') {
            CancelRun::run(actor($this->mara), $answer->fresh());
            $answer->forceFill(['status' => RunStatus::Canceled, 'finished_at' => now()])->save();
            expect(HandleRunResult::run($this->system, $answer->fresh()))->toBe('woke');
        } else {
            $answer->forceFill(['status' => $how, 'finished_at' => now(), 'error' => 'crashed'])->save();
            expect(HandleRunResult::run($this->system, $answer->fresh()))->toBe('failed');
        }

        $next = AgentRun::query()->where('work_item_id', $ticket->id)->latest('id')->first();
        expect($next->id)->not->toBe($answer->id)
            ->and(array_column($next->causes, 'kind'))->toBe(['assigned', 'comment'])
            ->and($next->thread_id)->toBe($thread->id)
            ->and($thread->fresh()->pending_causes)->toBeNull();
    }
});

it('lets an agent make a ticket for a person that blocks its own and wait on Pending: her Done or comment wakes it, a bot’s comment not (spec Agenten 5.5, 15)', function () use ($item, $end) {
    $ticket = $item();
    UpdateWorkItem::run(actor($this->mara), $ticket, ['assignee_id' => $this->kira->id]);
    $run = AgentRun::query()->sole();
    $run->forceFill(['status' => RunStatus::Running, 'started_at' => now()->subMinute()])->save();
    $as = fn () => $this->withToken(AgentWorld::token($run));

    // in its session: a ticket for Mara in Todo, linked as the blocker of its own, which it sets to Pending
    $ask = $as()->postJson('/api/v1/work-items', ['project_id' => $this->project->id, 'title' => 'Put the key of the map service in the vault', 'state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id])
        ->assertCreated()->json('data.id');
    $as()->postJson("/api/v1/work-items/{$ask}/relations", ['type_id' => RelationType::query()->where('built_in', 'blocks')->value('id'), 'target_id' => $ticket->id])->assertCreated();
    $as()->patchJson("/api/v1/work-items/{$ticket->id}", ['state_id' => $this->states['Pending']])->assertOk();
    expect($end($run->fresh(), ['text' => 'Waiting for the key.']))->toBe('blocked')
        ->and($ticket->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])
        ->and(AgentRun::query()->count())->toBe(1);

    // a comment of a bot wakes nothing, one of Mara wakes the agent
    AddComment::run(actor($this->otto), $ticket->fresh(), ['body' => 'I cannot help.']);
    expect(AgentRun::query()->count())->toBe(1);
    AddComment::run(actor($this->mara), $ticket->fresh(), ['body' => 'On it.']);
    $woke = AgentRun::query()->latest('id')->first();
    expect($woke->causes[0]['kind'])->toBe('comment');

    // her ticket done wakes it again
    $woke->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    UpdateWorkItem::run(actor($this->mara), WorkItem::query()->findOrFail($ask), ['state_id' => $this->states['Done']]);
    expect(AgentRun::query()->latest('id')->first()->causes)->toBe([['kind' => 'unblocked', 'keys' => [WorkItem::query()->findOrFail($ask)->key]]]);
});

it('refuses the epic agent to start a child again that stands behind the brake, and lets it go on with the others (spec Agenten 4.4, 15)', function () use ($session) {
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'max_corrections' => 0]);
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->otto->id]);
    $child = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['In Review'], 'assignee_id' => $this->kira->id]);
    $other = WorkItem::factory()->for($this->project)->childOf($epic)->create(['state_id' => $this->states['Todo']]);
    $thread = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $child->id, 'pr_number' => 3, 'branch' => 'agent/x']);

    expect(WakeAgent::pullRequest($this->system, $thread, 'ci', 'tests: failure', str_repeat('a', 40)))->toBeNull()
        ->and($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    [, $token] = $session($this->otto, $epic);
    foreach ([['assignee_id' => $this->otto->id], ['state_id' => $this->states['Todo']], ['state_id' => $this->states['In Review']]] as $change) {
        $this->withToken($token)->patchJson("/api/v1/work-items/{$child->id}", $change)->assertConflict()->assertJsonPath('reason', 'agent_needs_person');
    }
    $this->withToken($token)->patchJson("/api/v1/work-items/{$other->id}", ['assignee_id' => $this->otto->id])->assertOk();
});
