<?php

use App\Access\ProjectRole;
use App\Actions\Agents\AwaitAnswer;
use App\Actions\Agents\PauseThread;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\AgentStep;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AgentWorld;

/*
 * The dashboard at `/` (WEBU-249, spec Zu tun 7.2): the block „Agenten“ as the prop `agents`, per bot what runs, how many
 * runs wait and which strands wait for the CI or the merge, only from the projects the reader sees.
 */

$world = function (): array {
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done']]])->save();
    $mara = User::factory()->create(['name' => 'Mara']);
    $web = Project::factory()->identifier('WEB')->private()->member($mara, ProjectRole::Admin)->create();
    $ops = Project::factory()->identifier('OPS')->private()->create();
    $kira = AgentWorld::agent([$web, $ops], name: 'Kira');
    $bob = AgentWorld::agent([$web], name: 'Bob');

    return [$mara, $web, $ops, $kira, $bob];
};

// an open strand of the bot whose PR waits at an item on the step `review` with the bot
$strand = function (Project $project, User $bot, array $attributes = []): WorkItem {
    $item = WorkItem::factory()->for($project)->create(['assignee_id' => $bot->id, 'state_id' => Workflow::default()->agentState(AgentStep::Review)]);
    AgentThread::factory()->create(['bot_id' => $bot->id, 'work_item_id' => $item->id, 'pr_number' => 12, 'head_sha' => str_repeat('a', 40), ...$attributes]);

    return $item;
};

it('shows the dashboard at / to signed-in people and leads guests to the sign-in', function () {
    $this->get('/')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index')->where('agents', []));
});

it('lists per bot the runs on a runner, the waiting runs and the strands that wait for the CI, the merge or an answer', function () use ($world, $strand) {
    [$mara, $web, $ops, $kira, $bob] = $world();
    [$runner] = AgentWorld::runner(['name' => 'mac-mini']);
    $running = AgentWorld::run($kira, WorkItem::factory()->for($web)->create(['title' => 'Login reparieren']), 'correction');
    $running->forceFill(['status' => RunStatus::Running, 'runner_id' => $runner->id, 'started_at' => now()->subMinutes(12)])->save();
    AgentWorld::run($kira, $web);
    AgentWorld::run($kira, $web, attributes: ['status' => RunStatus::Waiting]);
    AgentWorld::run($kira, $web, attributes: ['status' => RunStatus::Succeeded]);
    // what the reader does not see stays out: a run and a strand in OPS
    AgentWorld::run($kira, $ops, attributes: ['status' => RunStatus::Running]);
    $strand($ops, $kira);
    $ci = $strand($web, $bob);
    $merge = $strand($web, $bob, ['review_sha' => str_repeat('a', 40), 'review_verdict' => 'approve']);
    // a question of the agent waits for its answer, with or without a PR and wherever its item stands (WEBU-246)
    $asks = $strand($web, $bob, ['status' => AgentThread::PAUSED, 'pause_reason' => AwaitAnswer::REASON, 'pr_number' => null]);
    $asks->forceFill(['state_id' => Workflow::default()->agentState(AgentStep::Working)])->save();
    // not waiting: a strand with a run of its own, one without a PR, one held, one whose item a person took
    $busy = $strand($web, $bob);
    AgentWorld::run($bob, $busy, attributes: ['thread_id' => AgentThread::query()->where('work_item_id', $busy->id)->value('id')]);
    $strand($web, $bob, ['pr_number' => null]);
    $strand($web, $bob, ['status' => AgentThread::PAUSED]);
    // given back to a person: it stands in „Zu tun“, not here
    $strand($web, $bob, ['status' => AgentThread::PAUSED, 'pause_reason' => PauseThread::REASON, 'pause_kind' => Pause::Person->value]);
    $strand($web, $bob)->forceFill(['assignee_id' => $mara->id])->save();

    $this->actingAs($mara)->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index')
        ->has('agents', 2)
        ->where('agents.0.bot', ['id' => $bob->id, 'name' => 'Bob'])
        ->where('agents.0.running', [])
        ->where('agents.0.waiting', 1)
        ->where('agents.0.strands', [
            ['item' => ['id' => $ci->id, 'key' => $ci->key, 'title' => $ci->title], 'pr_number' => 12, 'waits' => 'ci'],
            ['item' => ['id' => $merge->id, 'key' => $merge->key, 'title' => $merge->title], 'pr_number' => 12, 'waits' => 'merge'],
            ['item' => ['id' => $asks->id, 'key' => $asks->key, 'title' => $asks->title], 'pr_number' => null, 'waits' => 'answer'],
        ])
        ->where('agents.1.bot.name', 'Kira')
        ->has('agents.1.running', 1)
        ->where('agents.1.running.0.item.title', 'Login reparieren')
        ->where('agents.1.running.0.run.id', $running->id)
        ->where('agents.1.running.0.run.runner_name', 'mac-mini')
        ->where('agents.1.running.0.run.causes.0.reason', 'ci')
        ->where('agents.1.waiting', 2)
        ->where('agents.1.strands', []));
});
