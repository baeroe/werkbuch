<?php

use App\Actions\Agents\AwaitAnswer;
use App\Actions\Comments\AddComment;
use App\Actions\Questions\AnswerQuestion;
use App\Actions\Questions\AskQuestion;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Events\EventType;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * WEBU-246, spec Zu tun 6.2: an agent that needs something of a person asks a question at its ticket and ends its
 * session; the strand waits (`question`), the ticket stays with the bot on its state. The answer wakes it through the
 * one door with `answer`, and the prompt holds question, option, input and note as data. A withdrawal ends the wait
 * without a run. Over the fake runner under /api/runner/*.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'SHOP', 'name' => 'Shop']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    [, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
    $this->item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo'], 'title' => 'Refunds through the shop']);
});

/** Mara gives the item to Kira, the runner claims the task and the agent begins (`working`). */
$start = function (TestCase $test): array {
    UpdateWorkItem::run(actor($test->mara), $test->item, ['assignee_id' => $test->kira->id]);

    return AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));
};

/** The agent asks Mara through the token of its run. */
$ask = function (TestCase $test, array $run, array $more = []): string {
    $id = $test->withToken(AgentWorld::token(AgentRun::query()->findOrFail($run['id'])))->postJson('/api/v1/work-items/SHOP-1/questions', [
        'addressee_id' => $test->mara->id, 'summary' => 'Which payment provider takes the refunds?',
        'options' => [['id' => 'stripe', 'label' => 'Stripe'], ['id' => 'paddle', 'label' => 'Paddle']], 'input' => ['kind' => 'text', 'label' => 'Another one'], ...$more,
    ])->assertCreated()->json('data.id');
    $test->withoutToken();

    return $id;
};

$finish = fn (TestCase $test, array $run) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded'], AgentWorld::headers($test->token))->assertOk();

it('waits for the answer to its question and wakes with `answer`, the answer in the prompt', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run);
    $finish($this, $run);

    $thread = AgentRun::query()->findOrFail($run['id'])->thread;
    expect($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => AgentThread::PAUSED, 'pause_reason' => AwaitAnswer::REASON])
        ->and($this->item->fresh()->only(['state_id', 'assignee_id']))->toBe(['state_id' => $this->states['In Progress'], 'assignee_id' => $this->kira->id])
        ->and(AgentRun::query()->count())->toBe(1)
        ->and(Comment::query()->count())->toBe(0)
        ->and($this->actingAs($this->mara)->getJson('/api/v1/work-items/SHOP-1?include=agent')->assertOk()->json('data.agent.thread.pause_reason'))->toBe('question');

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'paddle', 'value' => 'Paddle with the EU account', 'note' => 'Stripe ends in March.'])->assertOk();

    expect($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => AgentThread::OPEN, 'pause_reason' => null]);
    $next = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($next['id'])->causes)->toBe([['kind' => 'answer', 'question_id' => $question]])
        ->and($next['thread_id'] ?? AgentRun::query()->findOrFail($next['id'])->thread_id)->toBe($thread->id)
        ->and($next['prompt'])->toContain('Cause: A person answered your question at the ticket: go on with the answer.')
        ->toContain("Mara answered your question:\n\n```text\nQuestion: Which payment provider takes the refunds?\nOption: Paddle\nAnother one: Paddle with the EU account\nNote: Stripe ends in March.\n```");
});

it('wakes with the answer that came while the run still worked', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run, ['options' => null]);
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['value' => 'Stripe'])->assertOk();
    expect(AgentRun::query()->count())->toBe(1);

    $finish($this, $run);

    $next = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($next['id'])->causes)->toBe([['kind' => 'answer', 'question_id' => $question]])
        ->and($next['prompt'])->toContain("Question: Which payment provider takes the refunds?\nAnother one: Stripe\n```")->not->toContain('Option:')
        ->and(AgentRun::query()->findOrFail($run['id'])->thread->fresh()->status)->toBe(AgentThread::OPEN);
});

it('wakes once: a second answer is refused and wakes nothing', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run);
    $finish($this, $run);

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'stripe'])->assertOk();
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'paddle'])->assertConflict()->assertJsonPath('reason', 'question_not_open');

    expect(AgentRun::query()->wokeBy('answer')->count())->toBe(1)->and(eventsOf(EventType::QuestionAnswered))->toHaveCount(1);
});

it('wakes with each answer and waits again while another question is open', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $first = $ask($this, $run);
    $second = $ask($this, $run);
    $finish($this, $run);
    $thread = AgentRun::query()->findOrFail($run['id'])->thread;

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$first}/answer", ['option_id' => 'stripe'])->assertOk();
    $next = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($next['id'])->causes)->toBe([['kind' => 'answer', 'question_id' => $first]]);
    $finish($this, $next);
    expect($thread->fresh()->pause_reason)->toBe(AwaitAnswer::REASON);

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$second}/answer", ['option_id' => 'paddle'])->assertOk();
    expect($thread->fresh()->status)->toBe(AgentThread::OPEN)
        ->and(AgentRun::query()->wokeBy('answer')->latest('id')->firstOrFail()->causes)->toBe([['kind' => 'answer', 'question_id' => $second]])
        ->and($thread->fresh()->corrections)->toBe(0);
});

it('ends the wait without a run when closing the ticket withdraws the question', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run);
    $finish($this, $run);
    $thread = AgentRun::query()->findOrFail($run['id'])->thread;
    // an open PR keeps the strand when the item closes (A595): it no longer waits for the answer
    $thread->forceFill(['pr_number' => 7])->save();

    TransitionWorkItem::run(actor($this->mara), $this->item->fresh(), ['to_state_id' => $this->states['Done']]);

    expect(Question::query()->findOrFail($question)->state)->toBe(Question::WITHDRAWN)
        ->and($thread->fresh()->only(['status', 'pause_reason']))->toBe(['status' => AgentThread::OPEN, 'pause_reason' => null])
        ->and(AgentRun::query()->count())->toBe(1);
});

it('closes a waiting strand without a pull request with its ticket', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $ask($this, $run);
    $finish($this, $run);

    TransitionWorkItem::run(actor($this->mara), $this->item->fresh(), ['to_state_id' => $this->states['Done']]);

    expect(AgentRun::query()->findOrFail($run['id'])->thread->fresh()->status)->toBe(AgentThread::CLOSED)
        ->and(AgentRun::query()->count())->toBe(1);
});

it('names only the variable of a secret in the prompt, never a value', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run, ['options' => null, 'input' => ['kind' => 'secret', 'label' => 'Signing secret', 'variable' => 'STRIPE_WEBHOOK_SECRET']]);
    $finish($this, $run);
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['value' => 'whsec_demo', 'note' => 'Test mode.'])->assertOk();

    $next = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect($next['prompt'])->toContain("Question: Which payment provider takes the refunds?\nVariable `STRIPE_WEBHOOK_SECRET` set\nNote: Test mode.\n```")
        ->not->toContain('Signing secret:')->not->toContain('whsec_demo');
});

it('wakes a light run with the answer to its question at its own ticket without a strand', function () use ($ask) {
    // the ticket of the bot waits in the backlog: a mention makes a light run without a strand
    $this->item->forceFill(['state_id' => $this->states['Backlog'], 'assignee_id' => $this->kira->id])->save();
    AddComment::run(actor($this->mara), $this->item, ['body' => "@{$this->kira->handle} which provider should we use?"]);
    $run = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect($run['light'])->toBeTrue();
    $question = $ask($this, $run);
    $this->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', 'text' => 'I asked you at the ticket.'], AgentWorld::headers($this->token))->assertOk();

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question}/answer", ['option_id' => 'paddle'])->assertOk();

    $next = $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->json('run');
    expect(AgentRun::query()->findOrFail($next['id'])->only(['causes', 'light', 'thread_id']))->toBe(['causes' => [['kind' => 'answer', 'question_id' => $question]], 'light' => true, 'thread_id' => null])
        ->and($next['prompt'])->toContain("Question: Which payment provider takes the refunds?\nOption: Paddle\n```");
    $this->postJson("/api/runner/runs/{$next['id']}/result", ['attempt' => $next['attempt'], 'status' => 'succeeded', 'text' => 'Paddle then: the plan is in the ticket.'], AgentWorld::headers($this->token))->assertOk();
    expect(Comment::query()->where('author_id', $this->kira->id)->orderByDesc('id')->value('body_text'))->toBe('Paddle then: the plan is in the ticket.');
});

it('wakes nobody for an answer to a question of a person', function () use ($start, $finish) {
    $run = $start($this);
    $finish($this, $run);
    $question = AskQuestion::run(actor($this->mara), $this->item->fresh(), ['addressee_id' => $this->mara->id, 'summary' => 'Ship it?', 'options' => [['id' => 'yes', 'label' => 'Yes']]]);

    AnswerQuestion::run(actor($this->mara), $question, ['option_id' => 'yes']);

    expect(AgentRun::query()->wokeBy('answer')->count())->toBe(0);
});

it('wakes like an agent when a bot answers', function () use ($start, $ask, $finish) {
    $run = $start($this);
    $question = $ask($this, $run);
    $finish($this, $run);
    $admin = User::factory()->bot(User::factory()->create())->admin()->create(['name' => 'Otto']);

    AnswerQuestion::run(new Actor($admin, Actor::VIA_API), Question::query()->findOrFail($question), ['option_id' => 'stripe']);

    // a round of an agent counts against the brake, an answer of a person does not
    $thread = AgentRun::query()->findOrFail($run['id'])->thread;
    expect(AgentRun::query()->wokeBy('answer')->sole()->thread_id)->toBe($thread->id)->and($thread->fresh()->corrections)->toBe(1);
});
