<?php

use App\Access\ProjectRole;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Questions\AskQuestion;
use App\Actions\WorkItems\AddRelation;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\RelationType;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Support\Actor;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * Releases with a release PR (WEBU-265, spec Zu tun 9): WEBU releases by tag and prepares a release by PR. The item that
 * prepares it blocks the open release ticket (as the manager makes it), Kira works it; its green, approved PR does not
 * merge by itself. Mara's approval merges it as any strand and tags the merge; tickets on `main` since the head of the PR
 * send it back to Kira instead.
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->github = FakeGitHub::connected();
    $this->mara = User::factory()->create(['name' => 'Mara']);
    $this->project = Project::factory()->identifier('WEBU')->member($this->mara, ProjectRole::Admin)->create(['lead_id' => $this->mara->id]);
    FakeGitHub::link($this->project);
    $this->lene = memberOf($this->project, ProjectRole::Member);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    $this->kira->forceFill(['owner_id' => User::factory()->admin()->create()->id])->save();
    [, $this->token] = AgentWorld::runner();

    LinkRepository::run(Actor::system(User::factory()->admin()->create(), 'test'), 'WEBU', ['repository_id' => 'feldwerk/website', 'base_branch' => 'main', 'release' => ['mode' => 'tags', 'prepare' => 'pull_request']]);
    $this->login = WorkItem::factory()->for($this->project)->create(['title' => 'Login']);
    $this->github->commit("feat: login ({$this->login->key})");
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('a', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $this->ticket = WorkItem::query()->findOrFail(ProjectRepository::query()->sole()->release_open_item_id);
});

$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

/**
 * The preparation of v0.5.0 as the manager makes it (an item that blocks the release ticket, for Kira), its PR #14 green
 * and approved; answers the head of the PR.
 */
$prepared = function (TestCase $test) use ($claim, $finish): string {
    $item = WorkItem::factory()->for($test->project)->create(['title' => 'Release v0.5.0 vorbereiten', 'state_id' => $test->states['Todo']]);
    AddRelation::run(actor($test->lene), $item, ['type_id' => RelationType::query()->where('built_in', 'blocks')->value('id'), 'target_id' => $test->ticket->id]);
    UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $test->kira->id]);
    $task = $claim($test);
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $head = $test->github->commit("chore: release v0.5.0 ({$item->key})", (string) $thread->branch, [$test->github->branches['main']]);
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest('opened', 14, [
        'author' => 'feldwerk-werkbuch[bot]', 'head' => ['ref' => $thread->branch, 'sha' => $head, 'label' => 'feldwerk:'.$thread->branch],
    ]))->assertStatus(202);
    $test->github->pulls[14] = ['head' => ['sha' => $head, 'ref' => $thread->branch], 'base' => ['ref' => 'main']];
    $finish($test, $task, ['commit' => $head]);
    FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($head, 'completed', 'success', 3_000_014))->assertStatus(202);
    $finish($test, $claim($test), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    // the squash GitHub makes of #14 on `main` (not on `main` before the merge)
    $test->github->mergeSha = $test->github->commit("chore: release v0.5.0 ({$item->key}) (#14)", 'squashed', [$test->github->branches['main']]);

    return $head;
};

/** Lene asks Mara at the release ticket; Mara releases v0.5.0. */
$approve = function (TestCase $test): Question {
    $question = AskQuestion::run(actor($test->lene), $test->ticket, ['addressee_id' => $test->mara->id, 'summary' => 'v0.5.0: Login',
        'options' => [['id' => 'release', 'label' => 'Release v0.5.0', 'action' => 'release', 'tag' => 'v0.5.0'], ['id' => 'later', 'label' => 'Später']]]);
    $test->actingAs($test->mara)->postJson("/api/v1/questions/{$question->id}/answer", ['option_id' => 'release'])->assertOk();

    return $question;
};

$failure = fn (): Question => Question::query()->where('state', Question::OPEN)->sole();

it('merges the green release PR only with the approval, then tags the merge and the release ticket closes', function () use ($prepared, $approve) {
    $head = $prepared($this);
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $item = WorkItem::query()->findOrFail($thread->work_item_id);

    // green and approved, yet no merge: the strand waits on `review` for the approval
    expect($this->github->merges)->toBe([])
        ->and($thread->fresh()->only(['status', 'merge_sha', 'review_sha']))->toBe(['status' => AgentThread::OPEN, 'merge_sha' => null, 'review_sha' => $head])
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    $approve($this);

    $ticket = $this->ticket->fresh();
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]])
        ->and($thread->fresh()->status)->toBe(AgentThread::MERGED)
        ->and($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and($ticket->title)->toBe('Release v0.5.0')
        ->and($ticket->state->name)->toBe('Done')
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0);
});

it('releases nothing when tickets landed on the base since the head of the PR: Kira updates it', function () use ($prepared, $approve, $claim) {
    $prepared($this);
    $other = WorkItem::factory()->for($this->project)->create(['title' => 'Export']);
    $this->github->commit("fix: export ({$other->key})");

    $approve($this);

    $thread = AgentThread::query()->latest('id')->firstOrFail();
    $run = AgentRun::query()->findOrFail($claim($this)['id']);
    $said = Comment::query()->where('work_item_id', $this->ticket->id)->latest('id')->firstOrFail();
    expect($this->github->merges)->toBe([])
        ->and($this->github->createdTags)->toBe([])
        ->and($run->causes[0])->toMatchArray(['kind' => 'pull_request', 'reason' => 'release'])
        ->and($run->context['findings'])->toBe(__('releases.outdated.findings', ['pr' => '#14', 'base' => 'main', 'keys' => $other->key], 'en'))
        ->and($thread->fresh()->only(['status', 'review_sha']))->toBe(['status' => AgentThread::OPEN, 'review_sha' => null])
        ->and($said->body_text)->toContain('#14')
        // the keys are references in the text
        ->and(json_encode($said->body))->toContain($other->id)
        ->and($this->ticket->fresh()->closed_at)->toBeNull()
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0);
});

it('asks the lead when the release PR does not merge, and trying again merges and tags it', function () use ($prepared, $approve, $failure) {
    $head = $prepared($this);
    $this->github->pulls[14]['mergeable'] = null;

    $approve($this);

    expect($this->github->merges)->toBe([])
        ->and($failure()->summary)->toContain('The release pull request #14 did not merge (pending).')
        ->and(AgentThread::query()->latest('id')->firstOrFail()->merge_sha)->toBeNull();

    unset($this->github->pulls[14]['mergeable']);
    $this->postJson("/api/v1/questions/{$failure()->id}/answer", ['option_id' => 'retry'])->assertOk();
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]]);
});

it('keeps no decision when GitHub does not answer the merge', function () use ($prepared, $approve, $failure) {
    $prepared($this);
    $this->github->refuse['/repos/*/*/pulls/*/merge'] = 503;

    $approve($this);

    expect($failure()->summary)->toContain('503')
        ->and(AgentThread::query()->latest('id')->firstOrFail()->merge_sha)->toBeNull()
        ->and($this->github->createdTags)->toBe([]);
});

it('tags the merge on trying again when the tag failed after the merge', function () use ($prepared, $approve, $failure) {
    $prepared($this);
    $this->github->refuse['/repos/*/*/git/refs'] = 422;

    $approve($this);

    expect($this->github->merges)->toHaveCount(1)
        ->and($failure()->summary)->toContain('GitHub refused git/refs with 422.');

    unset($this->github->refuse['/repos/*/*/git/refs']);
    $this->postJson("/api/v1/questions/{$failure()->id}/answer", ['option_id' => 'retry'])->assertOk();
    expect($this->github->merges)->toHaveCount(1)
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]])
        ->and($this->ticket->fresh()->title)->toBe('Release v0.5.0');
});

it('asks the lead when no release PR blocks the release ticket, or one is not ready to merge', function () use ($prepared, $approve, $failure) {
    $approve($this);
    expect($failure()->summary)->toContain('needs exactly one item with a pull request that blocks it, it has 0.');

    $failure()->forceFill(['state' => Question::WITHDRAWN])->save();
    $prepared($this);
    AgentThread::query()->update(['review_verdict' => null]);
    $approve($this);
    expect($this->github->merges)->toBe([])->and($failure()->summary)->toContain('did not merge (not_ready).');
});

it('merges a green PR by itself as before once the project prepares releases without PR', function () use ($prepared) {
    ProjectRepository::query()->update(['release_prepare' => 'tag']);

    $head = $prepared($this);

    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']]);
});
