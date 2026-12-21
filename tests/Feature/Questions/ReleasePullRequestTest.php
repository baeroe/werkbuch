<?php

use App\Access\ProjectRole;
use App\Actions\Agents\AdvanceMergeQueue;
use App\Actions\Agents\SweepAgentThreads;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Questions\AskQuestion;
use App\Actions\Releases\PublishRelease;
use App\Actions\WorkItems\AddRelation;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\GitHub\GitHubUnavailable;
use App\Jobs\PublishReleaseJob;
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
use App\Models\WorkItemRelation;
use App\Support\Actor;
use Illuminate\Support\Facades\Queue;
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

/** @return list<string> the items a ticket relates to with `relates` */
$related = fn (WorkItem $ticket): array => WorkItemRelation::query()->where('type_id', RelationType::query()->where('built_in', 'relates')->value('id'))
    ->where(fn ($query) => $query->where('source_id', $ticket->id)->orWhere('target_id', $ticket->id))->get()
    ->map(fn (WorkItemRelation $relation) => $relation->source_id === $ticket->id ? $relation->target_id : $relation->source_id)->values()->all();

$failure = fn (): Question => Question::query()->where('state', Question::OPEN)->sole();

it('merges the green release PR only with the approval, then tags the merge and the release ticket closes', function () use ($prepared, $approve, $related) {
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

    // the preparation is in the release it made, next to Login, and no next ticket opened for it
    expect($related($ticket))->toEqualCanonicalizing([$this->login->id, $item->id])
        ->and(ProjectRepository::query()->sole()->release_open_item_id)->toBeNull();
});

it('merges the approved release PR past the merge queue while another PR is at its turn (WEBU-225)', function () use ($prepared, $approve) {
    $head = $prepared($this);
    $release = AgentThread::query()->latest('id')->firstOrFail();
    // another PR of Kira into `main` got the base and waits for its CI: it is at the turn of the queue
    $other = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'status' => AgentThread::OPEN,
        'work_item_id' => WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])->id,
        'repository_github_id' => $release->repository_github_id, 'base_branch' => 'main', 'pr_number' => 20, 'head_sha' => str_repeat('d', 40), 'base_merge_sha' => str_repeat('d', 40)]);

    $approve($this);

    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]])
        ->and($release->fresh()->only(['status', 'merge_queued_at']))->toBe(['status' => AgentThread::MERGED, 'merge_queued_at' => null])
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0)
        ->and($other->fresh()->base_merge_sha)->toBe(str_repeat('d', 40));
});

it('keeps no turn of the merge queue for a release PR that waits for its approval with the base in it (WEBU-225)', function () use ($prepared) {
    $head = $prepared($this);
    $release = AgentThread::query()->latest('id')->firstOrFail();
    $release->forceFill(['base_merge_sha' => $head])->save();
    $other = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'status' => AgentThread::OPEN,
        'work_item_id' => WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Pending'], 'assignee_id' => $this->kira->id])->id,
        'repository_github_id' => $release->repository_github_id, 'base_branch' => 'main', 'pr_number' => 20, 'head_sha' => str_repeat('d', 40)]);

    expect(AdvanceMergeQueue::ahead($other))->toBeNull();
});

it('leaves the waiting release PR alone in the sweep of quiet strands, and the approval merges it later', function () use ($prepared, $approve) {
    $head = $prepared($this);
    $system = Actor::system(User::defaultBot(), 'agents');

    foreach ([1, 2] as $round) {
        $this->travel(SweepAgentThreads::QUIET_MINUTES + 1)->minutes();
        expect(SweepAgentThreads::run($system))->toBe(0);
    }

    expect(AgentThread::query()->latest('id')->firstOrFail()->only(['status', 'nudged_sha']))->toBe(['status' => AgentThread::OPEN, 'nudged_sha' => null]);
    $approve($this);
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]]);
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

it('waits while GitHub computes the release PR and merges on the next attempt, asking only at the last', function () use ($prepared, $approve, $failure) {
    $head = $prepared($this);
    $this->github->pulls[14]['mergeable'] = null;

    $question = $approve($this);

    // the job comes again later (`release`, a no-op on the sync queue of the tests): no question, no decision left
    expect($this->github->merges)->toBe([])
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0)
        ->and(AgentThread::query()->latest('id')->firstOrFail()->merge_sha)->toBeNull();

    // still computing at the last attempt: a question with „Erneut versuchen“
    expect(PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v0.5.0', true))->toBe('failed')
        ->and($failure()->summary)->toContain('The release pull request #14 did not merge (pending).');

    unset($this->github->pulls[14]['mergeable']);
    (new PublishReleaseJob($question->id, 'v0.5.0'))->handle();
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]]);
});

it('waits for the CI of the base merged into the release PR and merges once it is green', function () use ($prepared, $approve) {
    $prepared($this);
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    // a commit without a ticket on `main`: no reason to update, but the PR is behind
    $this->github->commit('docs: typo');

    $question = $approve($this);

    $updated = $this->github->branches[$thread->branch];
    expect($this->github->mergedInto)->toBe([['base' => $thread->branch, 'head' => 'main', 'sha' => $updated]])
        ->and($this->github->merges)->toBe([])
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0);

    // GitHub has not told of the new head yet: the next attempt waits
    expect(PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v0.5.0', false))->toBe('ci');

    // GitHub tells of the new head; its CI runs: the next attempt waits again
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('synchronize', 14, [
        'author' => 'feldwerk-werkbuch[bot]', 'head' => ['ref' => $thread->branch, 'sha' => $updated, 'label' => 'feldwerk:'.$thread->branch],
    ]))->assertStatus(202);
    $this->github->pulls[14]['head']['sha'] = $updated;
    expect(PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v0.5.0', false))->toBe('ci');

    // green: merged without a second review, then tagged; the green CI alone merged nothing
    FakeGitHub::deliver($this, 'check_run', FakeGitHub::checkRun($updated, 'completed', 'success', 3_000_015))->assertStatus(202);
    expect($this->github->merges)->toBe([]);
    (new PublishReleaseJob($question->id, 'v0.5.0'))->handle();
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $updated, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]]);
});

it('tries again when GitHub does not answer the merge, keeping no decision, and asks at the last attempt', function () use ($prepared, $approve, $failure) {
    $prepared($this);
    Queue::fake([PublishReleaseJob::class]);
    $question = $approve($this);
    $this->github->refuse['/repos/*/*/pulls/*/merge'] = 503;
    $run = fn (bool $last) => PublishRelease::run(Actor::automation(PublishRelease::REASON), $question->id, 'v0.5.0', $last);

    expect(fn () => $run(false))->toThrow(GitHubUnavailable::class)
        ->and(AgentThread::query()->latest('id')->firstOrFail()->merge_sha)->toBeNull()
        ->and(Question::query()->where('state', Question::OPEN)->count())->toBe(0);

    expect($run(true))->toBe('failed')
        ->and($failure()->summary)->toContain('503')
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

    // a decision a killed try left at the head holds nothing: only the approval decides a release PR
    $failure()->forceFill(['state' => Question::WITHDRAWN])->save();
    $head = AgentThread::query()->latest('id')->firstOrFail()->head_sha;
    AgentThread::query()->update(['review_verdict' => 'approve', 'merge_sha' => $head]);
    $approve($this);
    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']])
        ->and($this->github->createdTags)->toBe([['tag' => 'v0.5.0', 'sha' => $this->github->mergeSha]]);
});

it('asks the lead when the job dies, and releases one ticket at a time', function () use ($prepared, $approve, $failure) {
    $prepared($this);
    Queue::fake([PublishReleaseJob::class]);
    $question = $approve($this);
    $job = new PublishReleaseJob($question->id, 'v0.5.0');

    $job->failed(new RuntimeException('The job was killed.'));

    expect($failure()->summary)->toContain('The job was killed.')
        ->and(array_column($failure()->options, 'id'))->toBe(['retry', 'mine'])
        ->and($job->middleware()[0]->getLockKey($job))->toContain("release:{$this->ticket->id}");
    PublishReleaseJob::dispatchSync('01kxxxxxxxxxxxxxxxxxxxxxxx', 'v0.5.0');
    (new PublishReleaseJob('01kxxxxxxxxxxxxxxxxxxxxxxx', 'v0.5.0'))->failed(new RuntimeException('gone'));
    expect(Question::query()->where('state', Question::OPEN)->count())->toBe(1);
});

it('merges a green PR by itself as before once the project prepares releases without PR', function () use ($prepared) {
    ProjectRepository::query()->update(['release_prepare' => 'tag']);

    $head = $prepared($this);

    expect($this->github->merges)->toBe([['number' => 14, 'sha' => $head, 'method' => 'squash']]);
});
