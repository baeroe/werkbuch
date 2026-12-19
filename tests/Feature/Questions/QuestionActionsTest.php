<?php

use App\Access\ProjectRole;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\PauseThread;
use App\Actions\GitHub\DisconnectGitHub;
use App\Actions\Questions\AskQuestion;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\Pause;
use App\Domain\Agents\RunStatus;
use App\Domain\Workflow\StateCategory;
use App\Domain\Workflow\StateIcon;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\RunPrompts;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;

/*
 * Options with an action (WEBU-258, spec Zu tun 6.1, 6.2): `close` closes the item, `retry` starts its held strand
 * again, both in the name and with the rights of the person who answers. Without the right the option is not hers to
 * pick; an action that fails leaves the question open. Kira works at WEBU with Mara as her responsible person.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    WorkflowState::query()->create(['workflow_id' => $workflow->id, 'name' => 'In Review', 'icon' => StateIcon::Circle, 'category' => StateCategory::Started, 'position' => 9]);
    $this->states = $workflow->fresh()->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['In Review'], 'merged' => $this->states['Done'],
        'blocked' => $this->states['Pending'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => ($this->mara = User::factory()->admin()->create(['name' => 'Mara']))->id])->save();
});

/** Mara gives a new item to Kira; Kira set it to In Progress. Answers the run of the strand. */
$begun = function ($test): AgentRun {
    $item = WorkItem::factory()->for($test->project)->create(['state_id' => $test->states['Todo']]);
    UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $test->kira->id]);
    $item->fresh()->forceFill(['state_id' => $test->states['In Progress']])->save();

    return AgentRun::query()->sole();
};

/** Lene asks at the item (a person: her answer wakes nobody, so the runs counted are those of the action). */
$ask = fn (User $to, WorkItem $item, string $action): Question => AskQuestion::run(actor(memberOf($item->project, ProjectRole::Member)), $item, [
    'addressee_id' => $to->id, 'summary' => "{$item->key}: {$action}?",
    'options' => [['id' => 'go', 'label' => 'Ja', 'action' => $action], ['id' => 'mine', 'label' => 'Übernehme ich']],
]);

it('closes the item when the person picks the option with close, as that person', function () use ($ask) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['In Review']]);
    $question = $ask($this->mara, $item, 'close');

    $this->actingAs($this->mara)->getJson("/api/v1/questions/{$question->id}")->assertOk()
        ->assertJsonPath('data.options.0', ['id' => 'go', 'label' => 'Ja', 'action' => 'close', 'refusal' => null])
        ->assertJsonPath('data.options.1', ['id' => 'mine', 'label' => 'Übernehme ich']);

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertOk()
        ->assertJsonPath('data.state', 'answered')->assertJsonPath('data.option_id', 'go');

    expect($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and(eventsOf(EventType::WorkItemStateChanged, $item)->sole()->actor_id)->toBe($this->mara->id)
        ->and(eventsOf(EventType::QuestionAnswered, $item)->count())->toBe(1)
        ->and(eventsOf(EventType::QuestionWithdrawn, $item)->count())->toBe(0);
});

it('starts a failed run again when the person picks retry: the strand goes on with the agent', function () use ($begun, $ask) {
    $run = $begun($this);
    $run->forceFill(['status' => RunStatus::Failed, 'error' => 'claude: not logged in', 'finished_at' => now()])->save();
    HandleRunResult::run(actor($this->kira), $run);
    $question = $ask($this->mara, $run->workItem, 'retry');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertOk()->assertJsonPath('data.state', 'answered');

    $retry = AgentRun::query()->whereKeyNot($run->id)->sole();
    expect($retry->thread_id)->toBe($run->thread_id)
        ->and($retry->causes)->toContain(['kind' => 'retry', 'run_id' => $run->id])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::OPEN)
        ->and($run->workItem->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id]);
});

it('gives the item back to the agent after a brake when the person picks retry, and the brakes start from zero', function () use ($begun, $ask) {
    $run = $begun($this);
    $run->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now()])->save();
    $thread = AgentThread::query()->sole();
    $thread->forceFill(['corrections' => 3])->save();
    PauseThread::run(Actor::system($this->kira, 'brake'), $thread, Pause::Person, 'Bremse');
    expect($run->workItem->fresh()->assignee_id)->toBe($this->mara->id);
    $question = $ask($this->mara, $run->workItem, 'retry');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertOk();

    expect($run->workItem->fresh()->assignee_id)->toBe($this->kira->id)
        ->and($thread->fresh()->only(['status', 'corrections']))->toBe(['status' => AgentThread::OPEN, 'corrections' => 0])
        ->and(AgentRun::query()->whereKeyNot($run->id)->sole()->thread_id)->toBe($thread->id);
});

it('resumes a strand that waits for GitHub when the person picks retry', function () use ($ask) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id]);
    $thread = AgentThread::factory()->create([
        'bot_id' => $this->kira->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON,
        'repository_github_id' => 700_000_001, 'branch' => 'agent/WEBU-1-form', 'pr_number' => 24,
    ]);
    // its last run was canceled: the strand waits for GitHub all the same, a retry of that run would not go on
    $canceled = AgentWorld::run($this->kira, $item, 'task', ['thread_id' => $thread->id, 'status' => RunStatus::Canceled, 'finished_at' => now()->subHour()]);
    $question = $ask($this->mara, $item, 'retry');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertOk()->assertJsonPath('data.state', 'answered');

    $run = AgentRun::query()->whereKeyNot($canceled->id)->sole();
    expect($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => AgentThread::OPEN, 'pause_reason' => null])
        ->and($run->thread_id)->toBe($thread->id)
        ->and($run->context['source'])->toBe('comments');
});

it('goes on past the brake when a strand that waits for GitHub reaches it as the person picks retry', function () use ($ask) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id]);
    // the manager resumed it three times today: the next correction is past the brake
    $thread = AgentThread::factory()->create([
        'bot_id' => $this->kira->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED, 'pause_reason' => DisconnectGitHub::REASON,
        'repository_github_id' => 700_000_001, 'branch' => 'agent/WEBU-1-form', 'pr_number' => 24, 'corrections' => 3,
    ]);
    $question = $ask($this->mara, $item, 'retry');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertOk()->assertJsonPath('data.state', 'answered');

    expect($item->fresh()->assignee_id)->toBe($this->kira->id)
        ->and($thread->fresh()->only(['status', 'corrections']))->toBe(['status' => AgentThread::OPEN, 'corrections' => 0])
        ->and(AgentRun::query()->where('thread_id', $thread->id)->count())->toBe(1);
});

it('does not let a person without the right pick an option with an action, the others yes', function () use ($ask) {
    $viv = memberOf($this->project, ProjectRole::Viewer, ['name' => 'Viv']);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $question = $ask($viv, $item, 'close');

    $this->actingAs($viv)->getJson("/api/v1/questions/{$question->id}")->assertOk()
        ->assertJsonPath('data.answer_refusal', null)
        ->assertJsonPath('data.options.0.refusal', 'question_action_forbidden');
    $this->actingAs($viv)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertForbidden()
        ->assertJsonPath('reason', 'question_action_forbidden');
    expect($item->fresh()->state_id)->toBe($this->states['Todo'])->and($question->fresh()->state)->toBe(Question::OPEN);

    $this->actingAs($viv)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'mine'])->assertOk()->assertJsonPath('data.state', 'answered');
});

it('leaves the question open and names the error when the action fails', function () use ($ask) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $question = $ask($this->mara, $item, 'retry');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'go'])->assertConflict()
        ->assertJsonPath('reason', 'question_retry_nothing')
        ->assertJsonPath('detail', __('problem.detail.question_retry_nothing', ['key' => $item->key]));

    expect($question->fresh()->state)->toBe(Question::OPEN)
        ->and(eventsOf(EventType::QuestionAnswered)->count())->toBe(0)
        ->and(AgentRun::query()->count())->toBe(0);
});

it('takes only the actions it knows', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);

    $this->actingAs($this->mara)->postJson("/api/v1/work-items/{$item->key}/questions", [
        'addressee_id' => $this->mara->id, 'summary' => 'Freigeben?', 'options' => [['id' => 'go', 'label' => 'Ja', 'action' => 'release']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['options.0.action']);
});

it('tells the asking agent that werkbuch did the action of the option picked', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Done'], 'assignee_id' => $this->kira->id]);
    $question = Question::factory()->create([
        'work_item_id' => $item->id, 'asked_by' => $this->kira->id, 'summary' => 'Schließen?', 'state' => Question::ANSWERED, 'answered_by' => $this->mara->id, 'answered_at' => now(),
        'options' => [['id' => 'go', 'label' => 'Ja', 'action' => 'close']], 'option_id' => 'go',
    ]);
    $run = AgentWorld::run($this->kira, $item, 'comment', ['causes' => [['kind' => 'answer', 'question_id' => $question->id]]]);

    expect(RunPrompts::for($run)['prompt'])->toContain("Question: Schließen?\nOption: Ja (werkbuch did `close`)\n");
});
