<?php

use App\Actions\Agents\AwaitAnswer;
use App\Actions\Questions\AnswerQuestion;
use App\Agents\AgentConsumer;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use Tests\Support\AgentWorld;
use Tests\Support\RaceConnections;

/*
 * WEBU-246, spec Zu tun 6.2: two answers to the question an agent waits for that come at once wake it once. The first
 * holds the row of the item, the second waits for it and then finds the question answered: 409, no second event, no
 * second run.
 */

beforeEach(fn () => RaceConnections::setUp());

afterEach(fn () => RaceConnections::tearDown());

it('wakes the agent once when two answers come at once', function () {
    consumers(AgentConsumer::class);
    $project = Project::factory()->create();
    $workflow = Workflow::default();
    $states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $states['In Progress'], 'review' => $states['Pending'], 'merged' => $states['Done'],
    ]])->save();
    $agent = AgentWorld::agent([$project]);
    $mara = User::factory()->admin()->create();
    $item = WorkItem::factory()->for($project)->create(['state_id' => $states['In Progress'], 'assignee_id' => $agent->id]);
    $thread = AgentThread::factory()->create(['bot_id' => $agent->id, 'work_item_id' => $item->id, 'status' => AgentThread::PAUSED, 'pause_reason' => AwaitAnswer::REASON]);
    $run = AgentWorld::run($agent, $item, 'task', ['thread_id' => $thread->id, 'status' => 'succeeded', 'finished_at' => now()]);
    $question = Question::factory()->create(['work_item_id' => $item->id, 'asked_by' => $agent->id, 'addressee_id' => $mara->id, 'run_id' => $run->id]);
    $answer = fn (string $option) => fn () => AnswerQuestion::run(actor($mara), Question::query()->findOrFail($question->id), ['option_id' => $option]);

    RaceConnections::hold($answer('yes'));
    RaceConnections::expectLockWait(RaceConnections::second($answer('no')), 'work_items');
    RaceConnections::release();
    $outcome = RaceConnections::second($answer('no'));

    expect($outcome)->toBeInstanceOf(Problem::class)
        ->and($outcome instanceof Problem ? $outcome->reason : null)->toBe('question_not_open')
        ->and($question->fresh()->option_id)->toBe('yes')
        ->and(eventsOf(EventType::QuestionAnswered))->toHaveCount(1)
        ->and(AgentRun::query()->wokeBy('answer')->count())->toBe(1)
        ->and($thread->fresh()->status)->toBe(AgentThread::OPEN);
});
