<?php

use App\Actions\Agents\AdvanceEpic;
use App\Actions\Agents\HandleRunResult;
use App\Actions\Agents\MergeThread;
use App\Actions\Agents\StartCorrection;
use App\Actions\Agents\SweepAgentThreads;
use App\Actions\Comments\AddComment;
use App\Actions\Comments\EditComment;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Agents\AgentConsumer;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Events\EventType;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemRelation;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\OwnMerges;
use Illuminate\Support\Facades\DB;
use Tests\Support\AgentWorld;
use Tests\Support\FakeGitHub;
use Tests\TestCase;

/*
 * The acceptance of WEBU-26 without Rafael (spec 14): the flow of an item assigned to an agent, played with a false
 * runner (claim and result over /api/runner/*) and a false GitHub (webhook deliveries, the API answered by FakeGitHub).
 * Every step goes through the events and the consumer of the agents as in the running system (the queue is sync).
 */

beforeEach(function () {
    consumers(AgentConsumer::class);
    $this->github = FakeGitHub::connected();
    $this->project = Project::factory()->create(['identifier' => 'WEBU', 'name' => 'werkbuch']);
    FakeGitHub::link($this->project);
    $workflow = Workflow::default();
    $this->states = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => [
        'working' => $this->states['In Progress'], 'review' => $this->states['Pending'], 'merged' => $this->states['Done'],
    ]])->save();
    $this->kira = AgentWorld::agent([$this->project]);
    [$this->runner, $this->token] = AgentWorld::runner();
    $this->mara = User::factory()->admin()->create(['name' => 'Mara']);
});

/** The runner of the test claims; the run it got (as an array of the protocol) or null. The agent sets its ticket to `working` as it begins. */
$claim = fn (TestCase $test): ?array => AgentWorld::begins($test->postJson('/api/runner/claim', [], AgentWorld::headers($test->token))->assertOk()->json('run'));

/** The runner reports the end of a run. */
$finish = fn (TestCase $test, array $run, array $result) => $test->postJson("/api/runner/runs/{$run['id']}/result", ['attempt' => $run['attempt'], 'status' => 'succeeded', ...$result], AgentWorld::headers($test->token))->assertOk();

/** A person gives the item to an account (the agent hears `bot.assigned`). */
$assign = fn (TestCase $test, WorkItem $item, User $to) => UpdateWorkItem::run(actor($test->mara), $item, ['assignee_id' => $to->id]);

/** A delivery of the PR of the agent: opened, a push (`synchronize`), closed; on the branch of the strand. */
$pr = function (TestCase $test, string $action, string $sha, array $more = [], int $number = 12): void {
    $thread = AgentThread::query()->latest('id')->firstOrFail();
    FakeGitHub::deliver($test, 'pull_request', FakeGitHub::pullRequest($action, $number, [
        'author' => 'feldwerk-werkbuch[bot]', 'title' => 'Change things', 'body' => 'Fixes',
        'head' => ['ref' => $thread->branch, 'sha' => $sha, 'label' => 'feldwerk:'.$thread->branch], ...$more,
    ]))->assertStatus(202);
    $test->github->pulls[$number] = ['head' => ['sha' => $sha, 'ref' => $thread->branch], 'draft' => $more['draft'] ?? false];
};

/** A check run of the CI at a commit. */
$ci = fn (TestCase $test, string $sha, string $conclusion, int $id = 3_000_001) => FakeGitHub::deliver($test, 'check_run', FakeGitHub::checkRun($sha, 'completed', $conclusion, $id))->assertStatus(202);

it('runs an item from assignment through a red CI, a correction, a green CI and a review to the merge', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['title' => 'Phone number in the footer', 'state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('d', 40)];

    $assign($this, $item, $this->kira);
    $task = $claim($this);
    expect(AgentRun::query()->findOrFail($task['id'])->step())->toBe('task')
        ->and($task['item']['key'])->toBe($item->key)
        ->and($task['model'])->toBe('sonnet')->and($task['model_source'])->toBe('default')
        ->and($task['system_prompt'])->toContain('# Contract')->toContain('# Working rules of the organization')->toContain('Fixes <KEY>')
        ->and($task['prompt'])->toContain("Cause: The ticket is yours and ready to start.\nTicket: {$item->key}")->toContain('agent/'.$item->key)
        ->and($item->fresh()->state_id)->toBe($this->states['In Progress']);

    // the agent opens its PR and ends the task
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a, 'summary' => 'Footer shows the phone number.']);
    expect($item->fresh()->state_id)->toBe($this->states['Pending'])
        ->and(AgentThread::query()->sole()->only(['pr_number', 'head_sha']))->toBe(['pr_number' => 12, 'head_sha' => $a]);

    // CI is red: a correction with the failed check; the item keeps its state, the agent moves it (Agenten 7.1)
    $ci($this, $a, 'failure');
    expect($item->fresh()->state_id)->toBe($this->states['Pending']);
    $correction = $claim($this);
    expect(AgentRun::query()->findOrFail($correction['id'])->step())->toBe('correction')
        ->and($correction['prompt'])->toContain('from ci')->toContain('tests: failure')
        ->and($item->fresh()->state_id)->toBe($this->states['In Progress']);
    $pr($this, 'synchronize', $b);
    $finish($this, $correction, ['commit' => $b, 'summary' => 'Fixed the test.']);
    expect($item->fresh()->state_id)->toBe($this->states['Pending']);

    // CI is green on the new head: a review with a fresh session
    $ci($this, $b, 'success', 3_000_002);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['head_sha'])->toBe($b)->and($review['thread'])->toBeNull()
        ->and($review['prompt'])->toContain('#12')->toContain($b);
    $finish($this, $review, ['verdict' => 'approve', 'text' => "Verdict: approve\n\nMinor: a typo."]);

    // werkbuch merges at the head it decided on, the item is „Gemergt“
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $b, 'method' => 'squash']])
        ->and($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::MERGED)
        ->and($this->github->deletedBranches)->toBe([AgentThread::query()->sole()->branch])
        ->and(collect($this->github->comments)->pluck('body')->implode("\n"))->toContain('approve')
        ->and(Comment::query()->where('work_item_id', $item->id)->where('author_id', $this->kira->id)->count())->toBe(1)
        ->and(AgentRun::query()->orderBy('id')->get()->map->step()->all())->toBe(['task', 'correction', 'review']);

    // GitHub tells of the merge and of its push: nothing twice, the guard stays quiet
    $pr($this, 'closed', $b, ['state' => 'closed', 'merged' => true, 'merged_at' => '2026-11-24T10:00:00Z']);
    FakeGitHub::deliver($this, 'push', FakeGitHub::push($this->github->mergeSha))->assertStatus(202);
    expect(eventsOf(EventType::WorkItemStateChanged, $item)->last()->changes['state_id']['new'])->toBe($this->states['Done'])
        ->and(OwnMerges::explain(ProjectRepository::query()->sole()->repository_id, $this->github->mergeSha))->toBe(OwnMerges::OWN)
        ->and(ProjectRepository::query()->sole()->guard_detected_at)->toBeNull();
});

it('moves no state when a run starts: the agent sets it (spec Agenten 7.1)', function () use ($assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);

    $this->postJson('/api/runner/claim', [], AgentWorld::headers($this->token))->assertOk()->assertJsonPath('run.item.key', $item->key);
    expect($item->fresh()->state_id)->toBe($this->states['Todo'])
        ->and(eventsOf(EventType::WorkItemStateChanged, $item))->toHaveCount(0);
});

it('runs a conflict before the review', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('e', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);

    // someone pushes to main: GitHub says the PR conflicts, before CI is green
    $this->github->pulls[12] = ['head' => ['sha' => $a], 'mergeable' => false, 'mergeable_state' => 'dirty'];
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('9', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $ci($this, $a, 'success');

    $conflict = $claim($this);
    expect(AgentRun::query()->findOrFail($conflict['id'])->step())->toBe('conflict')->and($conflict['prompt'])->toContain('conflicts with its base branch `main`')
        ->and(AgentRun::query()->where('type', 'review')->count())->toBe(0)
        ->and(AgentThread::query()->sole()->conflicts)->toBe(1);

    $this->github->pulls[12] = ['head' => ['sha' => $b]];
    $pr($this, 'synchronize', $b);
    $finish($this, $conflict, ['commit' => $b]);
    $ci($this, $b, 'success', 3_000_002);
    expect($claim($this))->toMatchArray(['type' => 'review', 'head_sha' => $b]);
});

it('cancels a review when a push comes and an approve frees only its own commit', function () use ($claim, $finish, $assign, $pr, $ci) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    [$a, $b] = [str_repeat('a', 40), str_repeat('d', 40)];
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', $a);
    $finish($this, $task, ['commit' => $a]);
    $ci($this, $a, 'success');
    $review = $claim($this);

    // a push while the review runs: it is canceled, its approve frees nothing
    $pr($this, 'synchronize', $b);
    expect(AgentRun::query()->find($review['id'])->status)->toBe(RunStatus::Canceling);
    $this->postJson("/api/runner/runs/{$review['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    expect($this->github->merges)->toBe([])->and($item->fresh()->state_id)->toBe($this->states['Pending']);

    // an approve of the old commit that comes anyway merges nothing
    $old = AgentRun::factory()->step('review')->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $item->id,
        'thread_id' => AgentThread::query()->sole()->id, 'head_sha' => $a, 'repository_github_id' => 700_000_001, 'pr_number' => 12]);
    HandleRunResult::run(Actor::system(User::defaultBot(), 'test'), tap($old)->forceFill(['status' => RunStatus::Succeeded, 'finished_at' => now(), 'result' => ['verdict' => 'approve', 'text' => 'ok']])->save() ? $old : $old);
    expect($this->github->merges)->toBe([]);

    // the review of the new commit approves it: the merge is at B
    $ci($this, $b, 'success', 3_000_002);
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->merges)->toBe([['number' => 12, 'sha' => $b, 'method' => 'squash']]);
});

it('pauses the strand at the brake without ending it and the owner gets the item', function () use ($claim, $finish, $assign, $pr, $ci) {
    $this->kira->forceFill(['owner_id' => $this->mara->id])->save();
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('0', 40));
    $finish($this, $task, []);

    foreach (['1', '2', '3'] as $round) {
        $sha = str_repeat($round, 40);
        $ci($this, $sha === str_repeat('1', 40) ? str_repeat('0', 40) : str_repeat((string) ($round - 1), 40), 'failure', (int) "300000{$round}");
        $finish($this, $claim($this), ['commit' => $sha]);
        $pr($this, 'synchronize', $sha);
    }

    // the fourth red CI is past the brake (3 corrections): the strand pauses, the owner has the item
    $ci($this, str_repeat('3', 40), 'failure', 3_000_009);
    $thread = AgentThread::query()->sole();
    expect($thread->only(['status', 'pause_reason', 'corrections']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'corrections' => 3])
        ->and($claim($this))->toBeNull()
        ->and($item->fresh()->assignee_id)->toBe($this->kira->owner_id)
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']) // a workflow without the step blocked: the state stays
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('tests: failure');
});

it('continues a paused strand when a person assigns the bot again', function () use ($claim, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));

    // Mara gives it to herself: the running task is canceled, the strand pauses, the PR stays
    $assign($this, $item, $this->mara);
    expect(AgentRun::query()->find($task['id'])->status)->toBe(RunStatus::Canceling)
        ->and(AgentThread::query()->sole()->only(['status', 'pause_reason', 'pr_number']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person', 'pr_number' => 12]);

    AddComment::run(actor($this->mara), $item, ['body' => 'Use the number of the office, not mine.']);
    $assign($this, $item, $this->kira);
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();

    $correction = $claim($this);
    expect(AgentRun::query()->findOrFail($correction['id'])->step())->toBe('correction')->and($correction['prompt'])->toContain('Mara: Use the number of the office')
        ->and($correction['thread']['id'])->toBe(AgentThread::query()->sole()->id)
        ->and(AgentThread::query()->sole()->status)->toBe('open');
});

it('starts nothing for a comment of a bot or a change with the actor agent', function () {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo'], 'assignee_id' => $this->kira->id]);
    $other = AgentWorld::agent([$this->project], [], 'Otto');

    // a bot mentions the agent, a bot assigns it, the agent itself assigns: nothing
    AddComment::run(actor($other), $item, ['body' => "@{$this->kira->handle} what do you think?"]);
    UpdateWorkItem::run(actor($other), WorkItem::factory()->for($this->project)->create(), ['assignee_id' => $this->kira->id]);
    DB::transaction(fn () => AgentFlow::assign($this->kira, WorkItem::factory()->for($this->project)->create(), $this->kira->id));

    expect(AgentRun::query()->count())->toBe(0)->and(AgentThread::query()->count())->toBe(0);
});

it('starts nothing without the agent steps of the workflow', function () use ($assign) {
    Workflow::default()->forceFill(['agent_states' => null])->save();
    $item = WorkItem::factory()->for($this->project)->create();

    $assign($this, $item, $this->kira);

    expect(AgentRun::query()->count())->toBe(0)->and($item->fresh()->assignee_id)->toBe($this->kira->id);
});

it('answers a question by mention as a comment of the bot', function () use ($claim, $finish) {
    $item = WorkItem::factory()->for($this->project)->create();

    AddComment::run(actor($this->mara), $item, ['body' => "@{$this->kira->handle} where is the footer built?"]);
    $run = $claim($this);
    expect(AgentRun::query()->findOrFail($run['id'])->step())->toBe('comment')->and($run['prompt'])->toContain('Cause: A person wrote you a comment.')->toContain('Mara wrote:')->toContain('where is the footer built?')
        ->and($run['git'])->not->toBeNull();

    $finish($this, $run, ['text' => 'In `resources/js/shell/Footer.tsx`.']);
    $answer = Comment::query()->where('work_item_id', $item->id)->where('author_id', $this->kira->id)->sole();
    expect($answer->body_text)->toBe('In resources/js/shell/Footer.tsx.')
        ->and(AgentRun::query()->count())->toBe(1);

    // an edit of the question asks nothing again
    $question = Comment::query()->where('author_id', $this->mara->id)->sole();
    EditComment::run(actor($this->mara), $question, ['body' => "@{$this->kira->handle} where is the footer built, please?"]);
    expect(AgentRun::query()->count())->toBe(1);
});

it('reviews the PR of a person, approves it on GitHub and neither corrects nor merges', function () use ($claim, $finish, $ci) {
    $reviewer = AgentWorld::agent([$this->project], [], 'Rita');
    AgentProjectSettings::factory()->create(['project_id' => $this->project->id, 'review_bot_id' => $reviewer->id]);
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $sha = str_repeat('7', 40);

    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $sha]]))->assertStatus(202);
    $ci($this, $sha, 'success');
    $review = $claim($this);
    expect($review)->toMatchArray(['type' => 'review', 'head_sha' => $sha])->and($review['item']['key'])->toBe($item->key);

    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);
    expect($this->github->reviews)->toHaveCount(1)->and($this->github->reviews[0])->toMatchArray(['number' => 57, 'sha' => $sha, 'event' => 'APPROVE'])
        ->and($this->github->merges)->toBe([])
        ->and(Comment::query()->where('work_item_id', $item->id)->where('author_id', $reviewer->id)->count())->toBe(1)
        ->and(WorkItemLink::query()->sole()->only(['review', 'review_sha']))->toBe(['review' => 'approve', 'review_sha' => $sha]);

    // findings on the next commit: a GitHub comment, no correction
    $next = str_repeat('8', 40);
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('synchronize', 57, ['body' => "Fixes {$item->key}", 'head' => ['ref' => 'fix/footer', 'sha' => $next], 'updated_at' => '2026-11-24T09:10:00Z']))->assertStatus(202);
    $ci($this, $next, 'success', 3_000_002);
    $finish($this, $claim($this), ['verdict' => 'changes', 'text' => "Verdict: changes\n\nImportant: no test."]);
    expect($this->github->reviews[1])->toMatchArray(['event' => 'COMMENT'])
        // the line `Verdict:` werkbuch read stays out of the comment and the review on GitHub (WEBU-99)
        ->and($this->github->reviews[1]['body'])->toContain('Important: no test.')->not->toContain('Verdict:')
        ->and(Comment::query()->where('work_item_id', $item->id)->latest('id')->first()->body_text)->toContain('Important: no test.')->not->toContain('Verdict:')
        ->and(AgentRun::query()->wokeBy('pull_request', ...StartCorrection::SOURCES)->count())->toBe(0);
});

it('reviews with the bot of the strand without a review agent and leaves PRs of persons then', function () use ($claim, $finish, $assign, $pr, $ci) {
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('opened', 57, ['head' => ['ref' => 'fix/x', 'sha' => str_repeat('7', 40)], 'body' => 'Fixes WEBU-1']))->assertStatus(202);
    WorkItem::factory()->for($this->project)->create();
    $ci($this, str_repeat('7', 40), 'success');
    expect($claim($this))->toBeNull();

    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));
    $finish($this, $task, []);
    $ci($this, str_repeat('a', 40), 'success', 3_000_002);
    $review = $claim($this);
    expect(AgentRun::query()->find($review['id'])->bot_id)->toBe($this->kira->id)->and($review['thread'])->toBeNull();
});

it('works an epic on its own branch: a PR per child into it, Done at its merge, the epic ready and reviewed at the end', function () use ($claim, $finish, $assign, $pr, $ci) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $map = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Map', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);
    $copy = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Copy', 'state_id' => $this->states['Todo']]);
    // the form blocks the map: the map, first by rank, waits for it
    WorkItemRelation::factory()->blocks()->create(['source_id' => $form->id, 'target_id' => $map->id]);

    /** A child runs through task, CI, review and merge into the branch of the epic. */
    $child = function (WorkItem $item, int $number, string $sha) use ($claim, $finish, $pr, $ci, $epic) {
        $task = $claim($this);
        $strand = AgentThread::query()->where('work_item_id', $item->id)->sole();
        $epicBranch = AgentThread::query()->where('work_item_id', $epic->id)->sole()->branch;
        expect($task['item']['key'])->toBe($item->key)
            ->and($task['thread']['branch'])->toStartWith('agent/'.$item->key)->and($task['thread']['base_branch'])->toBe($epicBranch)
            ->and($task['prompt'])->toContain("child of the epic {$epic->key}")->toContain("into `{$epicBranch}`")
            ->and($item->fresh()->assignee_id)->toBe($this->kira->id)
            // werkbuch moves no state at the start (spec Agenten 7.1), the epic neither
            ->and($epic->fresh()->state_id)->toBe($this->states['Todo']);

        $pr($this, 'opened', $sha, ['base' => ['ref' => $epicBranch, 'sha' => str_repeat('c', 40)]], $number);
        $finish($this, $task, ['commit' => $sha]);
        expect($item->fresh()->state_id)->toBe($this->states['Pending']);
        $ci($this, $sha, 'success', 3_000_000 + $number);
        $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

        expect(collect($this->github->merges)->last())->toBe(['number' => $number, 'sha' => $sha, 'method' => 'squash'])
            ->and($item->fresh()->state_id)->toBe($this->states['Done'])
            ->and($strand->fresh()->status)->toBe(AgentThread::MERGED);
    };

    $assign($this, $epic, $this->kira);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect($epicStrand->per_child)->toBeTrue()->and($epicStrand->branch)->toStartWith('agent/'.$epic->key)->and($epicStrand->base_branch)->toBe('main');

    $child($form, 12, str_repeat('a', 40));
    // the branch of the epic came from main at the first claim; its draft PR once a child merged into it
    expect($this->github->createdBranches)->toBe([['branch' => $epicStrand->branch, 'sha' => $this->github->branches['main']]])
        ->and($this->github->openedPulls)->toBe([['number' => 100, 'head' => $epicStrand->branch, 'base' => 'main', 'title' => "{$epic->key}: Contact page", 'body' => "Fixes {$epic->key}", 'draft' => true]])
        ->and($epicStrand->fresh()->only(['pr_number', 'pr_draft']))->toBe(['pr_number' => 100, 'pr_draft' => true]);

    // the blocker is done: the map goes next, then the copy; never ready before
    $child($map, 13, str_repeat('d', 40));
    expect($this->github->ready)->toBe([])->and($epic->fresh()->state_id)->toBe($this->states['Todo']);
    // a new main meanwhile asks for no conflict of the epic PR (only at its end)
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('9', 40), 'main', 'mara-feldwerk'))->assertStatus(202);
    $child($copy, 14, str_repeat('e', 40));

    // every child done: the epic PR is ready, the epic „In Review“
    expect($this->github->ready)->toBe(['PR_fake100'])->and($epic->fresh()->state_id)->toBe($this->states['Pending'])
        ->and($this->github->openedPulls)->toHaveCount(1);

    // ready for review: the review of the whole epic PR, then the merge into main
    $head = str_repeat('f', 40);
    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('ready_for_review', 100, [
        'author' => 'feldwerk-werkbuch[bot]', 'title' => "{$epic->key}: Contact page", 'body' => "Fixes {$epic->key}",
        'head' => ['ref' => $epicStrand->branch, 'sha' => $head, 'label' => 'feldwerk:'.$epicStrand->branch],
    ]))->assertStatus(202);
    $this->github->pulls[100] = ['head' => ['sha' => $head, 'ref' => $epicStrand->branch]];
    $ci($this, $head, 'success', 3_000_100);
    $review = $claim($this);
    expect($review['type'])->toBe('review')->and($review['prompt'])->toContain('#100')->toContain('base branch `main`');
    $finish($this, $review, ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect(collect($this->github->merges)->pluck('number')->all())->toBe([12, 13, 14, 100])
        ->and($epic->fresh()->state_id)->toBe($this->states['Done'])
        ->and($epicStrand->fresh()->status)->toBe(AgentThread::MERGED)
        ->and(AgentRun::query()->wokeBy('pull_request', 'conflict')->exists())->toBeFalse();
});

it('never merges a child PR opened into main: werkbuch sends it to the branch of the epic first', function () use ($claim, $finish, $assign, $pr, $ci) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);
    $assign($this, $epic, $this->kira);
    $task = $claim($this);
    $strand = AgentThread::query()->where('work_item_id', $form->id)->sole();
    $sha = str_repeat('a', 40);

    // the agent ignored its prompt and opened the PR into main
    $pr($this, 'opened', $sha, ['base' => ['ref' => 'main', 'sha' => str_repeat('c', 40)]]);
    $this->github->pulls[12] = ['base' => ['ref' => 'main'], 'head' => ['sha' => $sha, 'ref' => $strand->branch]];
    $finish($this, $task, ['commit' => $sha]);
    $ci($this, $sha, 'success');
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect($this->github->retargets)->toBe([['number' => 12, 'base' => $strand->base_branch]])
        ->and($this->github->merges)->toBe([])
        ->and($form->fresh()->state_id)->not->toBe($this->states['Done']);

    // GitHub computed the PR anew: the job looks again and merges into the branch of the epic
    $this->github->pulls[12]['mergeable'] = true;
    expect(MergeThread::run(Actor::system($this->kira, 'test'), $strand->id, $sha))->toBe('merged')
        ->and($this->github->merges)->toBe([['number' => 12, 'sha' => $sha, 'method' => 'squash']])
        ->and($form->fresh()->state_id)->toBe($this->states['Done']);
});

it('puts a child assigned alone on the branch of its epic and makes the epic strand first', function () use ($claim, $assign) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);
    // a strand the child had of its own before (on main) ends
    $old = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'work_item_id' => $form->id, 'branch' => 'agent/old', 'status' => AgentThread::PAUSED]);

    $assign($this, $form, $this->kira);
    $task = $claim($this);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();

    expect($old->fresh()->status)->toBe(AgentThread::CLOSED)
        ->and($epicStrand->per_child)->toBeTrue()
        ->and($task['item']['key'])->toBe($form->key)->and($task['thread']['base_branch'])->toBe($epicStrand->branch)
        ->and(AgentThread::query()->find($task['thread']['id'])->parent_thread_id)->toBe($epicStrand->id)
        ->and($this->github->createdBranches)->toHaveCount(1);
});

it('says once at the epic what it waits for when no open child can begin', function () use ($assign) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);

    $assign($this, $epic, $this->kira);
    $strand = AgentThread::query()->where('work_item_id', $epic->id)->sole();
    expect(AdvanceEpic::run(Actor::system($this->kira, 'test'), $strand->id))->toBe('waiting')
        ->and(AdvanceEpic::run(Actor::system($this->kira, 'test'), $strand->id))->toBe('waiting')
        ->and(Comment::query()->where('work_item_id', $epic->id)->where('author_id', $this->kira->id)->count())->toBe(1);

    // Mara closes her child: the sweep finds the epic done; no child merged, so no PR: the strand holds for a person with a comment
    UpdateWorkItem::run(actor($this->mara), $form, ['state_id' => $this->states['Done']]);
    SweepAgentThreads::run(Actor::system($this->kira, 'test'));
    expect($epic->fresh()->state_id)->toBe($this->states['Todo'])->and($this->github->openedPulls)->toBe([]);
});

it('works an epic of before WEBU-71 by rule A to its end and leaves the child of a person to her', function () use ($claim, $finish, $pr, $ci) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Contact page', 'state_id' => $this->states['Todo']]);
    $form = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Form', 'state_id' => $this->states['Todo']]);
    $map = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Map', 'state_id' => $this->states['Todo']]);
    $copy = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Copy', 'state_id' => $this->states['Todo'], 'assignee_id' => $this->mara->id]);

    AgentWorld::ruleAEpic($this->kira, $epic);
    $first = $claim($this);
    expect($first['item']['key'])->toBe($form->key)->and($first['thread']['branch'])->toStartWith('agent/'.$epic->key)
        ->and($first['prompt'])->toContain("child of the epic {$epic->key}")->toContain('open a draft pull request')
        ->and($form->fresh()->assignee_id)->toBe($this->kira->id)
        ->and($epic->fresh()->state_id)->toBe($this->states['Todo']);

    $pr($this, 'opened', str_repeat('a', 40), ['draft' => true]);
    $finish($this, $first, []);
    expect($form->fresh()->state_id)->toBe($this->states['Pending'])->and($epic->fresh()->state_id)->toBe($this->states['Todo']);

    $second = $claim($this);
    expect($second['item']['key'])->toBe($map->key)->and($second['thread']['id'])->toBe($first['thread']['id'])
        ->and($second['prompt'])->toContain('Push to the draft pull request');
    $finish($this, $second, []);

    // the child of Mara is still open: the PR stays a draft, CI and review wait
    $ci($this, str_repeat('a', 40), 'success');
    expect($this->github->ready)->toBe([])->and($claim($this))->toBeNull();

    // Mara closes her child: werkbuch marks the PR ready
    UpdateWorkItem::run(actor($this->mara), $copy, ['state_id' => $this->states['Done']]);
    expect($this->github->ready)->toBe(['PR_fake12'])->and($epic->fresh()->state_id)->toBe($this->states['Pending']);

    // ready for review runs no CI again on GitHub: the green CI of the head counts now (A594)
    $pr($this, 'ready_for_review', str_repeat('a', 40), ['draft' => false]);
    $this->github->checkRuns[str_repeat('a', 40)] = [FakeGitHub::checkRun(str_repeat('a', 40), 'completed', 'success')['check_run']];
    $finish($this, $claim($this), ['verdict' => 'approve', 'text' => 'Verdict: approve']);

    expect($this->github->merges)->toHaveCount(1)
        ->and([$epic->fresh()->state_id, $form->fresh()->state_id, $map->fresh()->state_id])->toBe(array_fill(0, 3, $this->states['Done']))
        ->and($copy->fresh()->assignee_id)->toBe($this->mara->id);
});

it('picks up the work the guard held back once a project admin confirms', function () use ($claim, $finish, $assign, $pr) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('a', 40));

    // the app pushes to main outside a merge of werkbuch: the guard stops the run and pauses the strand
    FakeGitHub::deliver($this, 'push', FakeGitHub::push(str_repeat('6', 40)))->assertStatus(202);
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    $later = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $later, $this->kira);
    expect(AgentThread::query()->where('work_item_id', $item->id)->sole()->status)->toBe('paused')->and($claim($this))->toBeNull();

    $this->actingAs($this->mara)->postJson('/api/v1/projects/WEBU/repository/confirm-guard')->assertOk();

    // one at a time (one place per repo): the correction of the strand first, then the task held back
    $first = $claim($this);
    AgentWorld::sets($first, $item, $this->states['Pending']);
    $finish($this, $first, []);
    expect([AgentRun::query()->findOrFail($first['id'])->step(), AgentRun::query()->findOrFail($claim($this)['id'])->step()])->toBe(['correction', 'task'])
        ->and($first['prompt'])->toContain('from guard')
        // nothing to change after the guard, the agent puts the item back on review: the head no review judged is looked
        // at, the strand does not pause (A610)
        ->and(AgentThread::query()->where('work_item_id', $item->id)->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and($item->fresh()->state_id)->toBe($this->states['Pending']);
});

/** A person moves an item to a state of the workflow. */
$move = fn (TestCase $test, WorkItem $item, string $state) => TransitionWorkItem::run(actor($test->mara), $item->fresh(), ['to_state_id' => $test->states[$state]]);

it('ends a strand paused by a reassignment once a person sets the item done, and a new assignment begins afresh', function () use ($claim, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $assign($this, $item, $this->mara);
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    $move($this, $item, 'Done');
    $this->postJson("/api/runner/runs/{$task['id']}/result", ['attempt' => 1, 'status' => 'canceled'], AgentWorld::headers($this->token))->assertOk();
    expect(AgentThread::query()->sole()->status)->toBe('closed')->and($item->fresh()->state_id)->toBe($this->states['Done']);

    $move($this, $item, 'Todo');
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    expect(AgentRun::query()->findOrFail($task['id'])->step())->toBe('task')->and(AgentThread::query()->count())->toBe(2)
        ->and($task['thread']['id'])->toBe(AgentThread::query()->where('status', 'open')->sole()->id);
});

it('ends a strand that waits for its PR once a person sets the item done', function () use ($claim, $finish, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $finish($this, $claim($this), ['commit' => str_repeat('b', 40)]);
    expect(AgentThread::query()->sole()->awaiting_pr_since)->not->toBeNull();

    $move($this, $item, 'Done');

    expect(AgentThread::query()->sole()->only(['status', 'awaiting_pr_since']))->toBe(['status' => 'closed', 'awaiting_pr_since' => null])
        ->and($item->fresh()->state_id)->toBe($this->states['Done']);
    $this->travel(AgentFlow::SETTLE_MINUTES + 1)->minutes();
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect($item->fresh()->state_id)->toBe($this->states['Done'])->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(0);
});

it('ends an open strand without a PR once a person cancels the item, its task canceled', function () use ($claim, $assign, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);

    $move($this, $item, 'Cancelled');

    expect(AgentThread::query()->sole()->status)->toBe('closed')
        ->and(AgentRun::query()->find($task['id'])->status)->toBe(RunStatus::Canceling)
        ->and($item->fresh()->state_id)->toBe($this->states['Cancelled']);
});

it('pauses a strand with an open PR at Canceled and keeps it at Done (A595)', function () use ($claim, $finish, $assign, $pr, $move) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    $pr($this, 'opened', str_repeat('c', 40));
    $finish($this, $task, ['commit' => str_repeat('c', 40)]);

    $move($this, $item, 'Done');
    expect(AgentThread::query()->sole()->status)->toBe('open');

    $move($this, $item, 'Cancelled');
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect(AgentThread::query()->sole()->only(['status', 'pause_reason']))->toBe(['status' => 'paused', 'pause_reason' => 'needs_person']);

    // its PR closed on GitHub: the sweep ends the strand of the canceled item
    $pr($this, 'closed', str_repeat('c', 40), ['state' => 'closed']);
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect(AgentThread::query()->sole()->status)->toBe('closed');
});

it('ends in the sweep a paused or waiting strand of before whose item is done or archived', function () {
    $done = WorkItem::factory()->for($this->project)->closed()->create();
    $archived = WorkItem::factory()->for($this->project)->archived()->create();
    $open = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $paused = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $done->id, 'status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person']);
    $waiting = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $archived->id, 'status' => AgentThread::OPEN, 'awaiting_pr_since' => now()->subDays(2)]);
    $withPr = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $done->id, 'status' => AgentThread::OPEN, 'pr_number' => 77, 'repository_github_id' => 1]);
    $working = AgentThread::factory()->create(['bot_id' => $this->kira->id, 'project_id' => $this->project->id, 'work_item_id' => $open->id, 'status' => AgentThread::OPEN]);

    expect(SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents')))->toBe(2)
        ->and($paused->fresh()->status)->toBe('closed')
        ->and($waiting->fresh()->only(['status', 'awaiting_pr_since']))->toBe(['status' => 'closed', 'awaiting_pr_since' => null])
        ->and($withPr->fresh()->status)->toBe('open')
        ->and($working->fresh()->status)->toBe('open')
        ->and($done->fresh()->state_id)->toBe(WorkItem::query()->find($done->id)->state_id);
});

it('ends the strand of a task the agent set done without code and a PR, with its final text as a comment', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    AgentWorld::sets($task, $item, $this->states['Done']);
    // an `Outcome:` of an older runner is passed over (spec Agenten 11), the line stays in the text
    $finish($this, $task, ['outcome' => 'no_code', 'summary' => 'Checked.', 'text' => "The setup runs.\nOutcome: no_code"]);

    $comments = Comment::query()->where('work_item_id', $item->id)->get();
    expect($item->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentRun::query()->findOrFail($task['id'])->result)->not->toHaveKey('outcome')
        ->and(AgentThread::query()->sole()->only(['status', 'awaiting_pr_since']))->toBe(['status' => AgentThread::MERGED, 'awaiting_pr_since' => null])
        ->and($comments)->toHaveCount(1)->and($comments->sole()->run_id)->toBe($task['id'])
        ->and($comments->sole()->body_text)->toContain('The setup runs.')->toContain('Outcome: no_code')
        ->and(AgentRun::query()->where('type', RunType::Review->value)->exists())->toBeFalse();

    // no sweep after the settle time: the strand ended
    $this->travel(AgentFlow::SETTLE_MINUTES + 1)->minutes();
    SweepAgentThreads::run(Actor::system(User::defaultBot(), 'agents'));
    expect($item->fresh()->state_id)->toBe($this->states['Done'])->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(1);
});

it('does nothing at the end of a session whose item a person took meanwhile', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    WorkItem::query()->whereKey($item->id)->update(['assignee_id' => $this->mara->id]);
    $finish($this, $task, ['summary' => 'Checked.']);

    expect($item->fresh()->state_id)->toBe($this->states['In Progress'])
        ->and(AgentThread::query()->sole()->status)->toBe(AgentThread::OPEN)
        ->and(Comment::query()->where('work_item_id', $item->id)->count())->toBe(0)
        ->and(AgentRun::query()->count())->toBe(1);
});

it('sets an item the agent closed with commits but no PR back to working and awaits the PR', function () use ($claim, $finish, $assign) {
    $item = WorkItem::factory()->for($this->project)->create(['state_id' => $this->states['Todo']]);
    $assign($this, $item, $this->kira);
    $task = $claim($this);
    AgentWorld::sets($task, $item, $this->states['Done']);
    $finish($this, $task, ['commit' => str_repeat('a', 40)]);

    expect($item->fresh()->state_id)->toBe($this->states['In Progress'])
        ->and(AgentThread::query()->sole()->only(['status', 'pr_number']))->toBe(['status' => AgentThread::OPEN, 'pr_number' => null])
        ->and(AgentThread::query()->sole()->awaiting_pr_since)->not->toBeNull();
});

it('goes on with the next child after a child the agent set done without code and ends an epic without code without a PR', function () use ($claim, $finish, $assign) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Checks', 'state_id' => $this->states['Todo']]);
    $setup = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Setup', 'state_id' => $this->states['Todo']]);
    $stop = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Stop', 'state_id' => $this->states['Todo']]);
    $assign($this, $epic, $this->kira);
    $epicStrand = AgentThread::query()->where('work_item_id', $epic->id)->sole();

    $first = $claim($this);
    expect($first['item']['key'])->toBe($setup->key);
    AgentWorld::sets($first, $setup, $this->states['Done']);
    $finish($this, $first, ['summary' => 'Setup runs.']);
    expect($setup->fresh()->state_id)->toBe($this->states['Done'])
        ->and(AgentThread::query()->where('work_item_id', $setup->id)->sole()->status)->toBe(AgentThread::MERGED);

    $second = $claim($this);
    expect($second['item']['key'])->toBe($stop->key);
    AgentWorld::sets($second, $stop, $this->states['Done']);
    $finish($this, $second, ['summary' => 'Stop works.']);

    // the branch of the epic has no commit: no PR (GitHub would refuse it), the epic is done as one without a repo
    expect($this->github->openedPulls)->toBe([])
        ->and($stop->fresh()->state_id)->toBe($this->states['Done'])
        ->and($epic->fresh()->state_id)->toBe($this->states['Done'])
        ->and($epicStrand->fresh()->status)->toBe(AgentThread::MERGED);
});

it('goes on with the next child after a child of an epic by rule A the agent set done', function () use ($claim, $finish) {
    $epic = WorkItem::factory()->for($this->project)->epic()->create(['title' => 'Checks', 'state_id' => $this->states['Todo']]);
    $setup = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Setup', 'state_id' => $this->states['Todo']]);
    $stop = WorkItem::factory()->for($this->project)->childOf($epic)->create(['title' => 'Stop', 'state_id' => $this->states['Todo']]);

    AgentWorld::ruleAEpic($this->kira, $epic);
    $first = $claim($this);
    AgentWorld::sets($first, $setup, $this->states['Done']);
    $finish($this, $first, []);

    expect($setup->fresh()->state_id)->toBe($this->states['Done'])
        ->and($claim($this)['item']['key'])->toBe($stop->key);
});
