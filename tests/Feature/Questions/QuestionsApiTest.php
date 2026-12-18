<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\WorkItems\RemapStates;
use App\Events\EventType;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Webhooks\EventData;
use Tests\Support\AgentWorld;

/*
 * Questions at work items over REST (WEBU-244): asking, answering, withdrawing, who may, and the withdrawal when the
 * item closes, is archived or deleted. WEB (private) with Mara as its admin, Lene as a member and Viv as a viewer.
 */

$world = function (): array {
    $mara = User::factory()->create(['name' => 'Mara', 'handle' => 'mara']);
    $web = Project::factory()->identifier('WEB')->private()->member($mara, ProjectRole::Admin)->create(['lead_id' => $mara->id]);
    $lene = memberOf($web, ProjectRole::Member, ['name' => 'Lene', 'handle' => 'lene']);
    $viv = memberOf($web, ProjectRole::Viewer, ['name' => 'Viv', 'handle' => 'viv']);
    $item = WorkItem::factory()->for($web)->create(['created_by' => $mara->id]);

    return [$web, $mara, $lene, $viv, $item];
};

$ask = fn (User $to, array $more = []): array => [
    'addressee_id' => $to->id, 'summary' => 'Release 0.4 freigeben?', 'background' => 'Alle Tests **grün**.',
    'options' => [['id' => 'yes', 'label' => 'Freigeben'], ['id' => 'later', 'label' => 'Später']], ...$more,
];

it('asks, lists, reads and answers a question', function () use ($world, $ask) {
    [, $mara, $lene, $viv, $item] = $world();

    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara, ['input' => ['kind' => 'text', 'label' => 'Anderes']]))->assertCreated()
        ->assertJsonPath('data.asked_by', $lene->id)
        ->assertJsonPath('data.addressee_id', $mara->id)
        ->assertJsonPath('data.background', 'Alle Tests **grün**.')
        ->assertJsonPath('data.options.1', ['id' => 'later', 'label' => 'Später'])
        ->assertJsonPath('data.input', ['kind' => 'text', 'label' => 'Anderes'])
        ->assertJsonPath('data.state', 'open')
        ->json('data.id');
    expect(eventsOf(EventType::QuestionAsked)->sole()->meta)->toMatchArray(['question_id' => $id, 'addressee_id' => $mara->id]);

    $this->withToken(apiToken($viv, ['read']))->getJson('/api/v1/work-items/WEB-1/questions')->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
    expect(Question::query()->openFor($mara)->pluck('id')->all())->toBe([$id]);

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'later', 'note' => ' Erst nach dem Wochenende. '])->assertOk()
        ->assertJsonPath('data.state', 'answered')
        ->assertJsonPath('data.option_id', 'later')
        ->assertJsonPath('data.value', null)
        ->assertJsonPath('data.note', 'Erst nach dem Wochenende.')
        ->assertJsonPath('data.answered_by', $mara->id);
    $this->actingAs($viv)->getJson('/api/v1/questions/'.strtoupper($id))->assertOk()->assertJsonPath('data.state', 'answered');

    expect(eventsOf(EventType::QuestionAnswered, $item)->sole()->meta)->toMatchArray(['question_id' => $id, 'option_id' => 'later'])
        ->and(Question::query()->openFor($mara)->count())->toBe(0);
    // an answered question takes no second answer
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes'])->assertConflict()->assertJsonPath('reason', 'question_not_open');
});

it('takes the input as the answer, and never puts the value into the event', function () use ($world) {
    [, $mara, $lene] = $world();
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', ['addressee_id' => $mara->id, 'summary' => 'Welche Domain?', 'input' => ['kind' => 'textarea', 'label' => 'Domain']])->assertCreated()
        ->assertJsonPath('data.options', [])->assertJsonPath('data.background', null)->json('data.id');

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes'])->assertUnprocessable()->assertJsonValidationErrors(['option_id' => __('field.question.no_options')]);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => '  '])->assertUnprocessable()->assertJsonValidationErrors(['value' => __('field.question.answer_required')]);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['value' => "shop.example.com\nwww.shop.example.com"])->assertOk()
        ->assertJsonPath('data.value', "shop.example.com\nwww.shop.example.com")->assertJsonPath('data.option_id', null);

    expect(json_encode(eventsOf(EventType::QuestionAnswered)->sole()->meta))->not->toContain('shop.example.com');
});

it('refuses answers the question does not offer', function () use ($world, $ask) {
    [, $mara, $lene] = $world();
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", [])->assertUnprocessable()->assertJsonValidationErrors(['option_id' => __('field.question.answer_required')]);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'maybe'])->assertUnprocessable()
        ->assertJsonValidationErrors(['option_id' => __('field.question.option_unknown', ['allowed' => 'yes, later'])]);
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes', 'value' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['value' => __('field.question.no_input')]);

    expect(Question::query()->findOrFail($id)->state)->toBe('open');
});

it('refuses forms of an answer that are not valid', function (array $body, string $field) use ($world, $ask) {
    [, $mara, $lene] = $world();

    $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', [...$ask($mara), ...$body])->assertUnprocessable()->assertJsonValidationErrors([$field]);
    expect(Question::query()->count())->toBe(0);
})->with([
    'no form' => [['options' => null], 'options'],
    'empty options, no input' => [['options' => []], 'options'],
    'seven options' => [['options' => array_map(fn (int $n) => ['id' => "o{$n}", 'label' => "Option {$n}"], range(1, 7))], 'options'],
    'the same id twice' => [['options' => [['id' => 'a', 'label' => 'A'], ['id' => 'a', 'label' => 'B']]], 'options.0.id'],
    'an id with capitals' => [['options' => [['id' => 'Ja', 'label' => 'Ja']]], 'options.0.id'],
    'an option without label' => [['options' => [['id' => 'a']]], 'options.0.label'],
    'options as an object' => [['options' => ['a' => ['id' => 'a', 'label' => 'A']]], 'options'],
    'an unknown kind' => [['input' => ['kind' => 'password', 'label' => 'Token']], 'input.kind'],
    'an input without label' => [['input' => ['kind' => 'text']], 'input.label'],
    'an empty input' => [['options' => null, 'input' => []], 'input'],
    'no summary' => [['summary' => ''], 'summary'],
    'a summary too long' => [['summary' => str_repeat('a', 501)], 'summary'],
]);

it('asks only an active person who sees the project', function () use ($world, $ask) {
    [$web, , $lene] = $world();
    $outsider = User::factory()->create();
    $gone = memberOf($web, ProjectRole::Member, ['disabled_at' => now()]);
    $bot = User::factory()->bot()->create();
    app(RoleAssignments::class)->setProjectRole($bot, $web, ProjectRole::Member);

    foreach ([$outsider->id, $gone->id, $bot->id, '01HZZZZZZZZZZZZZZZZZZZZZZZ'] as $id) {
        $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', [...$ask($lene), 'addressee_id' => $id])->assertUnprocessable()
            ->assertJsonValidationErrors(['addressee_id' => __('field.question.addressee')]);
    }
});

it('lets members ask, refuses viewers and hides the item from outsiders', function () use ($world, $ask) {
    [, $mara, , $viv] = $world();
    $outsider = User::factory()->create();

    $this->actingAs($viv)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->assertForbidden();
    $this->actingAs($outsider)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->assertNotFound();
    $id = $this->actingAs($mara)->postJson('/api/v1/work-items/WEB-1/questions', $ask($viv))->assertCreated()->json('data.id');
    $this->actingAs($outsider)->getJson("/api/v1/questions/{$id}")->assertNotFound();
    $this->actingAs($outsider)->getJson('/api/v1/work-items/WEB-1/questions')->assertNotFound();
    $this->actingAs($outsider)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes'])->assertNotFound();
    $this->actingAs($outsider)->postJson("/api/v1/questions/{$id}/withdraw")->assertNotFound();
});

it('lets the addressee and org admins answer, nobody else', function () use ($world, $ask) {
    [, $mara, $lene, $viv] = $world();
    $admin = User::factory()->admin()->create();

    $first = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($viv))->json('data.id');
    $this->actingAs($mara)->postJson("/api/v1/questions/{$first}/answer", ['option_id' => 'yes'])->assertForbidden()
        ->assertJsonPath('detail', __('problem.detail.question_addressee_only'));
    $this->actingAs($lene)->postJson("/api/v1/questions/{$first}/answer", ['option_id' => 'yes'])->assertForbidden();
    $this->actingAs($viv)->postJson("/api/v1/questions/{$first}/answer", ['option_id' => 'yes'])->assertOk();

    $second = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($viv))->json('data.id');
    $this->actingAs($admin)->postJson("/api/v1/questions/{$second}/answer", ['option_id' => 'later'])->assertOk()->assertJsonPath('data.answered_by', $admin->id);
});

it('lets only the asker withdraw', function () use ($world, $ask) {
    [, $mara, $lene, , $item] = $world();
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/withdraw")->assertForbidden()->assertJsonPath('detail', __('problem.detail.question_asker_only'));
    $this->actingAs($lene)->postJson("/api/v1/questions/{$id}/withdraw")->assertOk()
        ->assertJsonPath('data.state', 'withdrawn')
        ->assertJsonPath('data.withdrawn_at', fn (?string $stamp) => $stamp !== null);
    $this->actingAs($lene)->postJson("/api/v1/questions/{$id}/withdraw")->assertConflict()->assertJsonPath('reason', 'question_not_open');
    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes'])->assertConflict();

    expect(eventsOf(EventType::QuestionWithdrawn, $item)->sole()->meta)->toMatchArray(['question_id' => $id, 'reason' => null]);
});

it('withdraws the open questions when the item closes, is archived or deleted', function () use ($world, $ask) {
    [$web, $mara, $lene, , $item] = $world();
    $done = Workflow::query()->findOrFail($web->workflow_id)->states()->where('category', 'completed')->value('id');
    $open = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $answered = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $this->actingAs($mara)->postJson("/api/v1/questions/{$answered}/answer", ['option_id' => 'yes'])->assertOk();

    $this->actingAs($mara)->postJson('/api/v1/work-items/WEB-1/transition', ['to_state_id' => $done])->assertOk();

    expect(Question::query()->findOrFail($open)->state)->toBe('withdrawn')
        ->and(Question::query()->findOrFail($answered)->state)->toBe('answered')
        ->and(eventsOf(EventType::QuestionWithdrawn, $item)->sole()->meta)->toMatchArray(['question_id' => $open, 'reason' => 'item_closed']);
    // a closed item takes no question
    $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->assertConflict()->assertJsonPath('reason', 'item_closed');

    // archiving and deleting withdraw what is open then (written past the API: a closed item takes none)
    $late = Question::factory()->create(['work_item_id' => $item->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id]);
    $this->actingAs($mara)->postJson('/api/v1/work-items/WEB-1/archive')->assertOk();
    expect($late->fresh()?->state)->toBe('withdrawn')
        ->and(eventsOf(EventType::QuestionWithdrawn, $item)->last()?->meta)->toMatchArray(['question_id' => $late->id, 'reason' => 'item_archived']);

    $other = WorkItem::factory()->for($web)->create();
    $last = Question::factory()->create(['work_item_id' => $other->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id]);
    $this->actingAs($mara)->deleteJson("/api/v1/work-items/{$other->key}")->assertNoContent();
    expect(eventsOf(EventType::QuestionWithdrawn)->last()?->meta)->toMatchArray(['question_id' => $last->id, 'reason' => 'item_deleted'])
        ->and(Question::query()->find($last->id))->toBeNull();
});

it('lets the token of a run ask and withdraw, never answer', function () use ($world, $ask) {
    [$web, $mara, , , $item] = $world();
    $agent = AgentWorld::agent([$web]);
    $run = AgentWorld::run($agent, $item);
    $token = AgentWorld::token($run);

    $id = $this->withToken($token)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->assertCreated()
        ->assertJsonPath('data.asked_by', $agent->id)
        ->assertJsonPath('data.run_id', $run->id)
        ->json('data.id');
    expect(eventsOf(EventType::QuestionAsked)->sole()->meta)->toMatchArray(['run_id' => $run->id]);

    $own = Question::factory()->create(['work_item_id' => $item->id, 'asked_by' => $mara->id, 'addressee_id' => $agent->id]);
    // even a question to the bot itself: the guard refuses before any policy
    $this->withToken($token)->postJson("/api/v1/questions/{$own->id}/answer", ['option_id' => 'yes'])->assertForbidden()->assertJsonPath('reason', 'agent_forbidden');
    $this->withToken($token)->postJson("/api/v1/questions/{$id}/withdraw")->assertOk()->assertJsonPath('data.state', 'withdrawn');
});

it('withdraws the open questions of items a new workflow moves to a closed state', function () use ($world) {
    [$web, $mara, $lene, , $item] = $world();
    $question = Question::factory()->create(['work_item_id' => $item->id, 'asked_by' => $lene->id, 'addressee_id' => $mara->id]);
    $done = Workflow::query()->findOrFail($web->workflow_id)->states()->where('category', 'completed')->value('id');

    RemapStates::run(Actor::system($mara, 'test'), [$web->id], [$item->state_id => $done], RemapStates::WORKFLOW_CHANGED);

    expect($question->fresh()?->state)->toBe('withdrawn')
        ->and(eventsOf(EventType::QuestionWithdrawn, $item)->sole()->meta)->toMatchArray(['question_id' => $question->id, 'reason' => 'item_closed']);
});

it('sends the question with its item lean to a webhook, and nothing once the item is gone', function () use ($world, $ask) {
    [, $mara, $lene, , $item] = $world();
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $event = eventsOf(EventType::QuestionAsked, $item)->sole();

    expect(EventData::of($event, $mara))->toMatchArray(['id' => $id, 'summary' => 'Release 0.4 freigeben?', 'state' => 'open'])
        ->and(EventData::of($event, $mara)['work_item']['key'] ?? null)->toBe('WEB-1')
        ->and(EventData::of($event, User::factory()->create()))->toBeNull();

    $item->delete();
    expect(EventData::of($event, $mara))->toBeNull();
});

it('takes no answer and no withdrawal in an archived project', function () use ($world, $ask) {
    [$web, $mara, $lene] = $world();
    $id = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $web->forceFill(['archived_at' => now()])->save();

    $this->actingAs($mara)->postJson("/api/v1/questions/{$id}/answer", ['option_id' => 'yes'])->assertConflict()->assertJsonPath('reason', 'project_archived');
    $this->actingAs($lene)->postJson("/api/v1/questions/{$id}/withdraw")->assertConflict()->assertJsonPath('reason', 'project_archived');

    expect(Question::query()->findOrFail($id)->state)->toBe('open')
        ->and(eventsOf(EventType::QuestionAnswered))->toHaveCount(0)
        ->and(eventsOf(EventType::QuestionWithdrawn))->toHaveCount(0);
});

it('shows asking, answering and withdrawing in the history of the item, with the reason of a withdrawal', function () use ($world, $ask) {
    [$web, $mara, $lene] = $world();
    $done = Workflow::query()->findOrFail($web->workflow_id)->states()->where('category', 'completed')->value('id');
    $answered = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $this->actingAs($mara)->postJson("/api/v1/questions/{$answered}/answer", ['option_id' => 'yes'])->assertOk();
    $open = $this->actingAs($lene)->postJson('/api/v1/work-items/WEB-1/questions', $ask($mara))->json('data.id');
    $this->actingAs($mara)->postJson('/api/v1/work-items/WEB-1/transition', ['to_state_id' => $done])->assertOk();

    $history = collect($this->actingAs($lene)->getJson('/api/v1/work-items/WEB-1/history')->assertOk()->json('data'))
        ->filter(fn (array $entry) => str_starts_with($entry['type'], 'question.'))
        ->map(fn (array $entry) => [$entry['type'], $entry['question_id'], $entry['actor_id'], $entry['reason']])->values()->all();

    expect($history)->toBe([
        ['question.asked', $answered, $lene->id, null],
        ['question.answered', $answered, $mara->id, null],
        ['question.asked', $open, $lene->id, null],
        ['question.withdrawn', $open, $mara->id, 'item_closed'],
    ]);
});
