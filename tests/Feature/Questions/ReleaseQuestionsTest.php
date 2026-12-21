<?php

use App\Access\ProjectRole;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Questions\AskQuestion;
use App\Actions\Releases\PublishRelease;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Illuminate\Validation\ValidationException;
use Tests\Support\FakeGitHub;

/*
 * Releasing by a question (WEBU-264, spec Zu tun 9 and 6.1): an option with the action `release` names its tag, an
 * input with it takes another one; the answer of a person who may set up the project tags the head of the base branch
 * through the app, and the release ticket closes by the sync of release tickets. A failure is a question of werkbuch
 * to the lead. Mara leads WEB as its admin, Lene is a member.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    $this->mara = User::factory()->create(['name' => 'Mara']);
    $this->project = Project::factory()->identifier('WEB')->member($this->mara, ProjectRole::Admin)->create(['lead_id' => $this->mara->id]);
    FakeGitHub::link($this->project);
    $this->lene = memberOf($this->project, ProjectRole::Member);
    LinkRepository::run(Actor::system(User::factory()->admin()->create(), 'test'), 'WEB', ['repository_id' => 'feldwerk/website', 'base_branch' => 'main', 'release' => ['mode' => 'tags']]);
    $login = WorkItem::factory()->for($this->project)->create(['title' => 'Login']);
    $this->head = $this->github->commit("feat: login ({$login->key})");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('a', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $this->ticket = WorkItem::query()->findOrFail(ProjectRepository::query()->sole()->release_open_item_id);
});

/** Lene asks Mara at the release ticket: release v0.5.0, an RC, later, and another version. */
$ask = fn ($test, ?User $to = null): Question => AskQuestion::run(actor($test->lene), $test->ticket, [
    'addressee_id' => ($to ?? $test->mara)->id, 'summary' => 'v0.5.0: Login',
    'options' => [
        ['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0'],
        ['id' => 'rc', 'label' => 'Erst RC', 'action' => 'release', 'tag' => 'v0.5.0-rc.1'],
        ['id' => 'later', 'label' => 'Später'],
    ],
    'input' => ['kind' => 'text', 'label' => 'Andere Version', 'action' => 'release'],
]);

it('tags the head of the base branch when the lead approves, and the release ticket closes (acceptance 9)', function () use ($ask) {
    $question = $ask($this);

    $this->actingAs($this->mara)->getJson("/api/v1/questions/{$question->id}")->assertOk()
        ->assertJsonPath('data.options.0', ['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0', 'refusal' => null])
        ->assertJsonPath('data.input', ['kind' => 'text', 'label' => 'Andere Version', 'action' => 'release', 'refusal' => null]);
    $this->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'release'])->assertOk()->assertJsonPath('data.state', 'answered');

    $ticket = $this->ticket->fresh();
    expect($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->head]])
        ->and($ticket->title)->toBe('Release v0.5.0')
        ->and($ticket->state->name)->toBe('Done')
        ->and(Question::query()->count())->toBe(1);
});

it('tags another version typed into the input and refuses one that matches no pattern', function () use ($ask) {
    $question = $ask($this);
    $this->actingAs($this->mara);

    $this->postJson("/api/v1/questions/{$question->id}/answer", ['value' => '0.6.0'])->assertUnprocessable()
        ->assertJsonPath('errors.value.0', __('field.question.release_tag', ['tag' => '0.6.0', 'patterns' => 'v{major}.{minor}.{patch}, v{major}.{minor}.{patch}-rc.{n}']));
    expect($question->fresh()->state)->toBe(Question::OPEN)->and($this->github->createdTags)->toBe([]);

    $this->postJson("/api/v1/questions/{$question->id}/answer", ['value' => ' v0.6.0 '])->assertOk();
    expect($this->github->createdTags)->toBe([['tag' => 'v0.6.0', 'sha' => $this->head]]);
});

it('asks the lead when GitHub refuses the tag, and trying again tags it', function () use ($ask) {
    $question = $ask($this);
    $this->github->refuse['/repos/*/*/git/refs'] = 422;
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'rc'])->assertOk();

    $failed = Question::query()->where('state', Question::OPEN)->sole();
    expect($failed->only(['work_item_id', 'asked_by', 'addressee_id']))->toBe(['work_item_id' => $this->ticket->id, 'asked_by' => null, 'addressee_id' => $this->mara->id])
        ->and($failed->summary)->toBe(__('questions.release.failed', ['tag' => 'v0.5.0-rc.1', 'error' => 'GitHub refused git/refs with 422.'], $this->mara->preferredLocale()))
        ->and($failed->options)->toBe([
            ['id' => 'retry', 'label' => __('questions.release.retry', [], $this->mara->preferredLocale()), 'action' => 'release', 'tag' => 'v0.5.0-rc.1'],
            ['id' => 'mine', 'label' => __('questions.release.mine', [], $this->mara->preferredLocale())],
        ])
        ->and($this->ticket->fresh()->closed_at)->toBeNull();

    unset($this->github->refuse['/repos/*/*/git/refs']);
    $this->postJson("/api/v1/questions/{$failed->id}/answer", ['option_id' => 'retry'])->assertOk();
    expect($this->github->createdTags)->toBe([['tag' => 'v0.5.0-rc.1', 'sha' => $this->head]])
        ->and($this->ticket->fresh()->title)->toBe('Release v0.5.0-rc.1');
});

it('lets only a person who may set up the project pick a release', function () use ($ask) {
    $question = $ask($this, $this->lene);

    $this->actingAs($this->lene)->getJson("/api/v1/questions/{$question->id}")->assertOk()
        ->assertJsonPath('data.options.0.refusal', 'question_release_forbidden')
        ->assertJsonPath('data.options.2', ['id' => 'later', 'label' => 'Später'])
        ->assertJsonPath('data.input.refusal', 'question_release_forbidden');
    $this->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'release'])->assertForbidden()->assertJsonPath('reason', 'question_release_forbidden');
    $this->postJson("/api/v1/questions/{$question->id}/answer", ['value' => 'v0.6.0'])->assertForbidden();
    // „Später“ carries no action: Lene answers it
    $this->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'later', 'value' => 'v0.6.0'])->assertOk();
    expect($this->github->createdTags)->toBe([]);
});

it('asks a release only with a tag of the patterns in a project that releases by tag', function () {
    $refuses = fn (array $input, array $errors) => expect(fn () => AskQuestion::run(actor($this->lene), $this->ticket, ['addressee_id' => $this->mara->id, 'summary' => 'Release?', ...$input]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toBe($errors));

    $refuses(['options' => [['id' => 'go', 'label' => 'Los', 'action' => 'release'], ['id' => 'no', 'label' => 'Nein', 'tag' => 'v1.0.0']]], [
        'options.0.tag' => [__('field.question.tag_required')],
        'options.1.tag' => [__('field.question.tag_release_only')],
    ]);
    $refuses(['options' => [['id' => 'go', 'label' => 'Los', 'action' => 'release', 'tag' => 'v1.0.0'], ['id' => 'x', 'label' => 'X', 'action' => 'release', 'tag' => 'release-1']]], [
        'options.1.tag' => [__('field.question.release_tag', ['tag' => 'release-1', 'patterns' => 'v{major}.{minor}.{patch}, v{major}.{minor}.{patch}-rc.{n}'])],
    ]);
    $refuses(['input' => ['kind' => 'textarea', 'label' => 'Andere', 'action' => 'release']], ['input.action' => [__('field.question.input_action')]]);
    $refuses(['input' => ['kind' => 'text', 'label' => 'Andere', 'action' => 'close']], ['input.action' => [__('field.question.input_action')]]);

    ProjectRepository::query()->update(['release_mode' => 'branches', 'release_branch' => 'live']);
    $refuses(['options' => [['id' => 'go', 'label' => 'Los', 'action' => 'release', 'tag' => 'v1.0.0']], 'input' => ['kind' => 'text', 'label' => 'Andere', 'action' => 'release']], [
        'options.0.tag' => [__('field.question.release_off')],
        'input.action' => [__('field.question.release_off')],
    ]);
});

it('takes no typed version in a project that prepares releases by PR: asking, answering and tagging (WEBU-289)', function () use ($ask) {
    $question = $ask($this);
    ProjectRepository::query()->update(['release_prepare' => 'pull_request']);

    $this->actingAs($this->lene)->postJson("/api/v1/work-items/{$this->ticket->key}/questions", ['addressee_id' => $this->mara->id, 'summary' => 'v0.5.0: Login',
        'options' => [['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0']], 'input' => ['kind' => 'text', 'label' => 'Andere Version', 'action' => 'release']])
        ->assertUnprocessable()->assertJsonPath('errors', ['input.action' => [__('field.question.release_typed')]]);

    // the question asked while it still prepared by tag
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['value' => 'v1.0.0'])->assertUnprocessable()
        ->assertJsonPath('errors.value.0', __('field.question.release_typed'));
    expect($question->fresh()->state)->toBe(Question::OPEN);

    // typed before the project changed, tagged after: the job asks the lead, without „Erneut versuchen“
    $question->forceFill(['state' => Question::ANSWERED, 'value' => 'v1.0.0', 'answered_by' => $this->mara->id])->save();
    expect(PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v1.0.0'))->toBe('failed')
        ->and($this->github->createdTags)->toBe([])
        ->and(array_column(Question::query()->where('state', Question::OPEN)->sole()->options, 'id'))->toBe(['mine']);
});

it('refuses an approval once the project no longer releases by tag', function () use ($ask) {
    $question = $ask($this);
    ProjectRepository::query()->update(['release_mode' => 'off']);

    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'release'])->assertUnprocessable()
        ->assertJsonPath('errors.option_id.0', __('field.question.release_off'));
});

it('takes a tag already at the head as done, and asks for one on another commit or a missing branch', function () use ($ask) {
    $question = $ask($this);
    $question->forceFill(['state' => Question::ANSWERED, 'answered_by' => $this->mara->id])->save();
    $run = fn (string $tag) => PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, $tag);

    $this->github->tags['v0.4.0'] = str_repeat('c', 40);
    expect($run('v0.4.0'))->toBe('failed')
        ->and(Question::query()->where('state', Question::OPEN)->sole()->summary)->toContain('The tag v0.4.0 is on '.str_repeat('c', 40).' already.');

    Question::query()->where('state', Question::OPEN)->update(['state' => Question::WITHDRAWN]);
    ProjectRepository::query()->update(['base_branch' => 'gone']);
    expect($run('v0.6.0'))->toBe('failed')
        ->and(Question::query()->where('state', Question::OPEN)->sole()->summary)->toContain('GitHub knows no branch gone.');

    // the answer of GitHub to the tag got lost: the tag at the head is the release
    ProjectRepository::query()->update(['base_branch' => 'main']);
    $this->github->tags['v0.5.0'] = $this->head;
    expect($run('v0.5.0'))->toBe('tagged')->and($this->github->createdTags)->toBe([])->and($this->ticket->fresh()->title)->toBe('Release v0.5.0');

    expect(PublishRelease::run(Actor::automation(PublishRelease::REASON), '01kxxxxxxxxxxxxxxxxxxxxxxx', 'v0.6.0'))->toBe('stale');
});

it('asks without „Erneut versuchen“ when the tag is no release any more, whoever approved when the lead cannot be asked, else nobody', function () use ($ask) {
    $question = $ask($this);
    $question->forceFill(['state' => Question::ANSWERED, 'answered_by' => $this->mara->id])->save();
    $run = fn () => PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v0.5.0');
    $this->project->update(['lead_id' => $this->lene->id]);
    $this->lene->forceFill(['disabled_at' => now()])->save();
    ProjectRepository::query()->update(['release_mode' => 'off']);

    expect($run())->toBe('failed');
    $failed = Question::query()->where('state', Question::OPEN)->sole();
    expect($failed->addressee_id)->toBe($this->mara->id)
        ->and(array_column($failed->options, 'id'))->toBe(['mine']);

    // closed meanwhile: werkbuch reports it, no question
    TransitionWorkItem::run(actor($this->mara), $this->ticket, ['to_state_id' => Workflow::query()->findOrFail($this->project->workflow_id)->doneState()]);
    expect($run())->toBe('failed')->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0);
});

it('refuses a release question for a day after „Später“, sooner only once a ticket joins the release (WEBU-266)', function () use ($ask) {
    // Login joined the release a second before the answer
    $this->travel(1)->seconds();
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$ask($this)->id}/answer", ['option_id' => 'later'])->assertOk();
    $body = ['addressee_id' => $this->mara->id, 'summary' => 'v0.5.0: Login', 'options' => [['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0'], ['id' => 'later', 'label' => 'Später']]];
    $this->actingAs($this->lene);

    $this->postJson("/api/v1/work-items/{$this->ticket->key}/questions", $body)->assertConflict()->assertJsonPath('reason', 'question_release_later');
    // through the input alone too; a question without a release is no release question
    $this->postJson("/api/v1/work-items/{$this->ticket->key}/questions", [...$body, 'options' => null, 'input' => ['kind' => 'text', 'label' => 'Andere Version', 'action' => 'release']])->assertConflict();
    $this->postJson("/api/v1/work-items/{$this->ticket->key}/questions", [...$body, 'options' => [['id' => 'ok', 'label' => 'Passt das?']]])->assertCreated();

    $this->travel(AskQuestion::LATER_HOURS)->hours();
    $this->travel(1)->minutes();
    $again = $this->postJson("/api/v1/work-items/{$this->ticket->key}/questions", $body)->assertCreated()->json('data.id');

    // „Später“ again, then a ticket joins the release in the same second (time stands still): Klaus may ask at once (WEBU-288)
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$again}/answer", ['option_id' => 'later'])->assertOk();
    $this->actingAs($this->lene)->postJson("/api/v1/work-items/{$this->ticket->key}/questions", $body)->assertConflict();
    $export = WorkItem::factory()->for($this->project)->create(['title' => 'Export']);
    $this->github->commit("fix: export ({$export->key})");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('b', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $this->actingAs($this->lene)->postJson("/api/v1/work-items/{$this->ticket->key}/questions", $body)->assertCreated();
});

it('asks again at once after an approval that did nothing or failed (WEBU-266)', function () use ($ask) {
    // an approval the base outran stays answered with `release`
    $ask($this)->forceFill(['state' => Question::ANSWERED, 'option_id' => 'release', 'answered_by' => $this->mara->id, 'answered_at' => now()])->save();
    $this->travel(1)->seconds();
    $question = $ask($this);

    // a failed tag: werkbuch asks, Mara takes it over; the next release question goes at once
    $this->github->refuse['/repos/*/*/git/refs'] = 422;
    $this->actingAs($this->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'release'])->assertOk();
    $this->travel(1)->seconds();
    $this->postJson('/api/v1/questions/'.Question::query()->where('state', Question::OPEN)->sole()->id.'/answer', ['option_id' => 'mine'])->assertOk();
    $this->travel(1)->seconds();
    expect($ask($this)->state)->toBe(Question::OPEN);
});
