<?php

use App\Access\ProjectRole;
use App\Access\RoleAssignments;
use App\Actions\GitHub\LinkRepository;
use App\Actions\Projects\UpdateProject;
use App\Actions\Releases\SyncReleaseTickets;
use App\Actions\Users\DeactivateUser;
use App\Actions\Workflows\SaveWorkflow;
use App\Actions\WorkItems\AddRelation;
use App\Actions\WorkItems\ArchiveWorkItem;
use App\Actions\WorkItems\DeleteWorkItem;
use App\Actions\WorkItems\RemoveRelation;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\Workflow\AgentStep;
use App\Domain\Workflow\StateCategory;
use App\Enums\Locale;
use App\Events\EventType;
use App\GitHub\GitHubUnavailable;
use App\Jobs\SyncReleaseTicketsJob;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\DependabotPullRequest;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RelationType;
use App\Models\ReleaseRelation;
use App\Models\ReleaseTicket;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemRelation;
use App\Notifications\NotificationConsumer;
use App\Support\Actor;
use App\Support\AgentFlow;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeGitHub;
use Tests\Support\WorkflowFixtures;

/*
 * The sync of release tickets with GitHub (WEBU-102, spec `2026-12-03-release-tickets-design.md` 4, 5, 8; A816): a push
 * that counts compares the last release with the state and the base branch, and the tickets follow.
 */

beforeEach(function () {
    $this->github = FakeGitHub::connected();
    // the lead releases, every new ticket is theirs (WEBU-172)
    $this->lead = User::factory()->create();
    $this->project = Project::factory()->identifier('WEB')->member($this->lead, ProjectRole::Member)->create(['lead_id' => $this->lead->id]);
    $this->link = FakeGitHub::link($this->project);
    $this->admin = User::factory()->admin()->create();
    $this->item = fn (string $title) => WorkItem::factory()->create(['project_id' => $this->project->id, 'title' => $title]);
    $this->enable = fn (array $release, string $base = 'main') => LinkRepository::run(Actor::system($this->admin, 'test'), 'WEB',
        ['repository_id' => 'feldwerk/website', 'base_branch' => $base, 'release' => $release]);
    // a push of a person (a push of the app would be the guard's)
    $this->push = fn (string $ref) => FakeGitHub::deliver($this, 'push', [...FakeGitHub::push(str_repeat('a', 40), 'main', 'mara-feldwerk'), 'ref' => $ref])->assertStatus(202);
    $this->tag = function (string $name, string $sha): void {
        $this->github->tags[$name] = $sha;
        ($this->push)("refs/tags/{$name}");
    };
    $this->open = fn () => WorkItem::query()->find(ProjectRepository::query()->sole()->release_open_item_id);
    $this->last = fn () => WorkItem::query()->find(ProjectRepository::query()->sole()->release_last_item_id);
    // the keys of the items a ticket relates to, in order
    $this->contents = function (WorkItem $ticket): array {
        $ids = WorkItemRelation::query()->where('source_id', $ticket->id)->pluck('target_id')
            ->merge(WorkItemRelation::query()->where('target_id', $ticket->id)->pluck('source_id'));

        return WorkItem::query()->whereKey($ids)->orderBy('number')->get()->map(fn (WorkItem $item) => $item->key)->all();
    };
    $this->next = __('releases.title.next', [], Locale::default()->value);
});

it('lists two merged items in one ticket and closes the first with its tag (acceptance 1)', function () {
    $login = ($this->item)('Login');
    $export = ($this->item)('Export');
    ($this->enable)(['mode' => 'tags']);
    expect(ReleaseTicket::query()->exists())->toBeFalse();

    $first = $this->github->commit("feat: login ({$login->key})");
    $this->github->commit("{$export->key}: export (#12)");
    ($this->push)('refs/heads/main');

    $ticket = ($this->open)();
    expect($ticket->title)->toBe($this->next)
        ->and($ticket->state->name)->toBe('In Progress')
        ->and($ticket->assignee_id)->toBe($this->lead->id)
        ->and($ticket->labels->pluck('name')->all())->toBe(['Release'])
        ->and(($this->contents)($ticket))->toBe([$login->key, $export->key]);

    ($this->tag)('v0.5.0', $first);

    $released = $ticket->fresh();
    $open = ($this->open)();
    expect($released->title)->toBe('Release v0.5.0')
        ->and($released->state->name)->toBe('Done')
        ->and(($this->contents)($released))->toBe([$login->key])
        ->and($open->id)->not->toBe($ticket->id)
        ->and(($this->contents)($open))->toBe([$export->key])
        ->and($open->assignee_id)->toBe($this->lead->id)
        ->and(($this->last)()->id)->toBe($ticket->id)
        ->and(ProjectRepository::query()->sole()->only(['released_sha', 'released_name', 'release_error']))->toBe(['released_sha' => $first, 'released_name' => 'v0.5.0', 'release_error' => null]);
});

it('releases a branch by merge and a hotfix on the release branch only with itself (acceptance 2)', function () {
    $this->link->update(['base_branch' => 'develop']);
    $this->github->branches['develop'] = $this->github->branches['main'];
    $login = ($this->item)('Login');
    $export = ($this->item)('Export');
    $hotfix = ($this->item)('Hotfix');
    ($this->enable)(['mode' => 'branches', 'branch' => 'main'], 'develop');

    $this->github->commit("{$login->key}: login", 'develop');
    ($this->push)('refs/heads/develop');
    expect(ReleaseTicket::query()->count())->toBe(1)->and(($this->contents)(($this->open)()))->toBe([$login->key]);
    $this->github->mergeBranch('develop', 'main', 'Merge branch develop');
    $this->github->commit("{$export->key}: export", 'develop');

    $this->travelTo('2026-12-03 10:00:00');
    ($this->push)('refs/heads/main');
    $first = ($this->last)();
    expect($first->title)->toBe('Release 2026-12-03')
        ->and($first->state->name)->toBe('Done')
        ->and(($this->contents)($first))->toBe([$login->key])
        ->and(($this->contents)(($this->open)()))->toBe([$export->key]);

    $this->github->commit("fix: {$hotfix->key}", 'main');
    ($this->push)('refs/heads/main');
    expect(($this->contents)(($this->last)()))->toBe([$hotfix->key])
        ->and(($this->last)()->id)->not->toBe($first->id)
        ->and(($this->contents)(($this->open)()))->toBe([$export->key])
        ->and(ReleaseTicket::query()->count())->toBe(3)
        ->and(WorkItem::query()->whereKey(ReleaseTicket::query()->pluck('work_item_id'))->pluck('assignee_id')->unique()->all())->toBe([$this->lead->id]);
});

it('releases a pre-release, the final release with the rest, and keeps one ticket when the tag moves (acceptance 3)', function () {
    [$a, $b, $c] = [($this->item)('A'), ($this->item)('B'), ($this->item)('C')];
    ($this->enable)(['mode' => 'tags']);

    $rc = $this->github->commit("feat: {$a->key}");
    ($this->tag)('v0.5.0-rc.1', $rc);
    $candidate = ($this->last)();
    expect($candidate->title)->toBe('Release v0.5.0-rc.1')->and(($this->contents)($candidate))->toBe([$a->key]);

    $final = $this->github->commit("feat: {$b->key}");
    ($this->tag)('v0.5.0', $final);
    $release = ($this->last)();
    expect($release->title)->toBe('Release v0.5.0')->and(($this->contents)($release))->toBe([$b->key]);

    // a lower tag (a backport) and a tag no pattern names change nothing
    ($this->tag)('v0.4.9', $this->github->commit("fix: {$c->key}"));
    $this->github->tags['nightly-1'] = $this->github->branches['main'];
    ($this->push)('refs/tags/nightly-1');
    expect(($this->last)()->id)->toBe($release->id)->and(($this->contents)(($this->open)()))->toBe([$c->key]);

    // deleted alone, nothing; set again on a later commit, the same release with what came since the state before
    unset($this->github->tags['v0.5.0']);
    ($this->push)('refs/tags/v0.5.0');
    expect(($this->last)()->id)->toBe($release->id);
    ($this->tag)('v0.5.0', $this->github->branches['main']);
    $open = ProjectRepository::query()->sole()->release_open_item_id;
    expect(($this->last)()->id)->toBe($release->id)
        ->and(($this->contents)($release->fresh()))->toBe([$b->key, $c->key])
        ->and(($this->contents)(WorkItem::query()->find($open)))->toBe([])
        ->and(ReleaseTicket::query()->count())->toBe(3);

    // another pattern is no release: the open ticket stays
    $d = ($this->item)('D');
    $this->github->commit("feat: {$d->key}");
    ($this->tag)('v0.6.0', $this->github->branches['main']);
    $this->github->commit("feat: {$a->key} again");
    ($this->push)('refs/heads/main');
    $kept = ($this->open)()->id;
    ($this->enable)(['mode' => 'tags', 'tag_patterns' => ['v{major}.{minor}.{patch}']]);
    expect(($this->open)()->id)->toBe($kept)
        ->and(($this->contents)(($this->open)()))->toBe([$a->key])
        ->and(ProjectRepository::query()->sole()->released_name)->toBe('v0.6.0');
});

it('does not count a pre-release without its pattern', function () {
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags', 'tag_patterns' => ['v{major}.{minor}.{patch}']]);
    $this->github->tags['v0.5.0-rc.1'] = $this->github->commit("feat: {$a->key}");
    ($this->push)('refs/tags/v0.5.0-rc.1');
    ($this->push)('refs/heads/main');

    expect(($this->last)())->toBeNull()->and(($this->contents)(($this->open)()))->toBe([$a->key]);
});

it('finds items by key without a PR, by the links of a PR without a key and by the merged children of an epic (acceptance 4)', function () {
    [$direct, $linked, $epic, $child, $other, $skipped] = [($this->item)('Direct'), ($this->item)('Linked'), ($this->item)('Epic'), ($this->item)('Child'), ($this->item)('Unmerged'), ($this->item)('Skipped')];
    $foreign = WorkItem::factory()->create(['project_id' => Project::factory()->identifier('OTHER')->create()->id]);
    WorkItemLink::factory()->create(['work_item_id' => $linked->id, 'number' => 12]);
    WorkItemLink::factory()->create(['work_item_id' => $foreign->id, 'number' => 12]);
    $thread = AgentThread::factory()->create(['project_id' => $this->project->id, 'work_item_id' => $epic->id, 'repository_github_id' => 700_000_001, 'pr_number' => 13]);
    AgentThread::factory()->create(['project_id' => $this->project->id, 'work_item_id' => $child->id, 'parent_thread_id' => $thread->id, 'status' => AgentThread::MERGED]);
    AgentThread::factory()->create(['project_id' => $this->project->id, 'work_item_id' => $other->id, 'parent_thread_id' => $thread->id, 'status' => AgentThread::OPEN]);
    ($this->enable)(['mode' => 'tags']);

    $this->github->commit("chore: {$direct->key} directly\n\nskip {$skipped->key}");
    $this->github->commit('Tidy up (#12)');
    $this->github->commit("Merge pull request #13 from feldwerk/epic\n\n{$epic->key}");
    $this->github->commit('Nothing to see');
    ($this->push)('refs/heads/main');
    $ticket = ($this->open)();
    // the open ticket itself is never listed
    $this->github->commit("chore: prepare {$ticket->key}");
    ($this->push)('refs/heads/main');

    expect(($this->contents)($ticket))->toBe([$direct->key, $linked->key, $epic->key, $child->key]);
});

it('changes nothing when GitHub fails, keeps the reason and heals on the next push (acceptance 5)', function () {
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags']);
    $synced = ProjectRepository::query()->sole()->release_synced_at;
    $this->github->commit("feat: {$a->key}");
    $this->github->refuse['/repos/*/*/compare/*'] = 502;

    expect(fn () => SyncReleaseTicketsJob::dispatchSync($this->project->id))->toThrow(GitHubUnavailable::class);
    $repo = ProjectRepository::query()->sole();
    expect($repo->release_error)->toBe('GitHub refused compare with 502.')
        ->and($repo->release_synced_at?->toIso8601String())->toBe($synced?->toIso8601String())
        ->and(ReleaseTicket::query()->exists())->toBeFalse();

    $this->github->refuse = [];
    ($this->push)('refs/heads/main');
    expect(ProjectRepository::query()->sole()->release_error)->toBeNull()->and(($this->contents)(($this->open)()))->toBe([$a->key]);
});

it('takes no part of a list GitHub answers incomplete, nor tags without a commit', function () {
    Queue::fake([SyncReleaseTicketsJob::class]);
    ($this->enable)(['mode' => 'tags']);
    SyncReleaseTickets::run(Actor::automation('release'), $this->project->id);
    $this->github->commit('feat: things');
    $this->github->totalCommits[ProjectRepository::query()->sole()->released_sha.'...main'] = 101;

    expect(fn () => SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toThrow(GitHubUnavailable::class, 'GitHub answered 101 rows of commits but gave 1.');

    $this->github->totalCommits = [];
    $this->github->tags['v1.0.0'] = '';
    expect(fn () => SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toThrow(GitHubUnavailable::class, 'GitHub answered tags without a name or commit.');
});

it('makes one ticket for the same delivery twice and for the sync run twice (acceptance 6)', function () {
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    $payload = [...FakeGitHub::push(str_repeat('a', 40), 'main', 'mara-feldwerk')];

    FakeGitHub::deliver($this, 'push', $payload, 'same')->assertStatus(202);
    FakeGitHub::deliver($this, 'push', $payload, 'same')->assertStatus(202);
    SyncReleaseTicketsJob::dispatchSync($this->project->id);

    expect(ReleaseTicket::query()->count())->toBe(1)->and(ReleaseRelation::query()->count())->toBe(1);
});

it('never closes the open ticket with a merged PR, of a person or an agent, and keeps a relation by hand (acceptance 7)', function () {
    $workflow = Workflow::default();
    $ids = $workflow->states->pluck('id', 'name');
    $workflow->forceFill(['agent_states' => ['working' => $ids['In Progress'], 'review' => $ids['Pending'], 'merged' => $ids['Done']]])->save();
    [$a, $b, $manual] = [($this->item)('A'), ($this->item)('B'), ($this->item)('By hand')];
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    ($this->push)('refs/heads/main');
    $ticket = ($this->open)();
    $relates = RelationType::query()->where('built_in', 'relates')->value('id');
    AddRelation::run(Actor::system($this->admin, 'test'), $ticket, ['type_id' => $relates, 'target_id' => $manual->id]);
    AddRelation::run(Actor::system($this->admin, 'test'), $b, ['type_id' => $relates, 'target_id' => $ticket->id]);

    FakeGitHub::deliver($this, 'pull_request', FakeGitHub::pullRequest('closed', 20, ['body' => "Fixes {$ticket->key}", 'state' => 'closed', 'merged' => true, 'merged_at' => '2026-12-03T10:00:00Z']))->assertStatus(202);
    AgentFlow::move(User::defaultBot(), $ticket, AgentStep::Merged);
    expect($ticket->fresh()->state->name)->toBe('In Progress');

    // B comes by its commit too: the relation by hand stays the only one; a relation of werkbuch removed comes back
    $this->github->commit("feat: {$b->key}");
    RemoveRelation::run(Actor::system($this->admin, 'test'), WorkItemRelation::query()->where('source_id', $ticket->id)->where('target_id', $a->id)->sole());
    ($this->push)('refs/heads/main');
    expect(($this->contents)($ticket))->toBe([$a->key, $b->key, $manual->key])
        ->and(WorkItemRelation::query()->where('source_id', $ticket->id)->where('target_id', $b->id)->exists())->toBeFalse();

    // released: the relations by hand stay, at the ticket that closed
    ($this->tag)('v1.0.0', $this->github->branches['main']);
    expect(($this->contents)($ticket->fresh()))->toBe([$a->key, $b->key, $manual->key])
        ->and($ticket->fresh()->state->name)->toBe('Done');
});

it('tells nobody: every change is quiet, the default bot with the reason release (acceptance 8)', function () {
    consumers(NotificationConsumer::class);
    $watcher = User::factory()->create();
    $a = ($this->item)('A');
    $a->subscriptions()->create(['user_id' => $watcher->id, 'reason' => 'manual']);
    ($this->enable)(['mode' => 'tags']);
    $before = Event::query()->max('id');
    ($this->tag)('v1.0.0', $this->github->commit("feat: {$a->key}"));

    $events = Event::query()->where('id', '>', $before)->whereIn('type', [EventType::WorkItemCreated, EventType::WorkItemRelationAdded, EventType::WorkItemStateChanged, EventType::WorkItemUpdated])->get();
    expect($events)->not->toBeEmpty()
        ->and($events->every(fn (Event $event) => ($event->meta['quiet'] ?? false) === true && $event->meta['reason'] === 'release' && $event->actor_id === User::defaultBot()->id))->toBeTrue()
        ->and(Notification::query()->exists())->toBeFalse();
});

it('makes a new ticket once the open one was closed or deleted by hand', function () {
    [$a, $b] = [($this->item)('A'), ($this->item)('B')];
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    ($this->push)('refs/heads/main');
    $first = ($this->open)();
    TransitionWorkItem::run(Actor::system($this->admin, 'test'), $first, ['to_state_id' => Workflow::query()->findOrFail($this->project->workflow_id)->states->firstWhere('category', StateCategory::Canceled)->id]);

    ($this->push)('refs/heads/main');
    $second = ($this->open)();
    expect($second->id)->not->toBe($first->id)->and(($this->contents)($second))->toBe([$a->key]);
    DeleteWorkItem::run(Actor::system($this->admin, 'test'), $second);

    $this->github->commit("feat: {$b->key}");
    ($this->tag)('v1.0.0', $this->github->branches['main']);
    // released without an open ticket: one is made and closed at once
    expect(($this->last)()->id)->not->toBe($second->id)
        ->and(($this->contents)(($this->last)()))->toBe([$a->key, $b->key])
        ->and(($this->last)()->title)->toBe('Release v1.0.0')
        ->and(($this->last)()->assignee_id)->toBe($this->lead->id)
        ->and(($this->open)())->toBeNull()
        ->and(ReleaseTicket::query()->count())->toBe(2);
});

it('moves the state without a ticket for a release without items', function () {
    ($this->enable)(['mode' => 'tags']);
    ($this->tag)('v1.0.0', $this->github->commit('chore: nothing'));

    expect(ReleaseTicket::query()->exists())->toBeFalse()
        ->and(ProjectRepository::query()->sole()->only(['released_name', 'release_last_item_id']))->toBe(['released_name' => 'v1.0.0', 'release_last_item_id' => null]);
});

it('leaves the state the workflow refuses and says so, the ticket counts as released anyway', function () {
    $input = WorkflowFixtures::agencyInput('Streng');
    $workflow = SaveWorkflow::run(Actor::system($this->admin, 'test'), null, $input);
    $this->project->forceFill(['workflow_id' => $workflow->id])->save();
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags']);
    ($this->tag)('v1.0.0', $this->github->commit("feat: {$a->key}"));

    $ticket = ($this->last)();
    $comments = Comment::query()->where('work_item_id', $ticket->id)->orderBy('id')->get();
    expect($ticket->state->name)->toBe('Backlog')
        ->and($ticket->title)->toBe('Release v1.0.0')
        ->and($comments)->toHaveCount(1)
        ->and($comments[0]->body_text)->toContain('Backlog')->toContain('Done')
        ->and(($this->open)())->toBeNull();

    // the next open ticket stays where the workflow lets it, said once
    $this->github->commit("feat: {$a->key} again");
    ($this->push)('refs/heads/main');
    expect(($this->open)()->state->name)->toBe('Backlog')
        ->and(Comment::query()->where('work_item_id', ($this->open)()->id)->count())->toBe(1);
});

it('passes over projects that are off, archived or in deletion, and pushes that do not count', function () {
    Queue::fake([SyncReleaseTicketsJob::class]);
    ($this->push)('refs/heads/main');
    Queue::assertNothingPushed();
    expect(SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toBe('skipped');

    $this->link->update(['release_mode' => 'tags']);
    ($this->push)('refs/heads/feature');
    ($this->push)('refs/tags/nightly');
    Queue::assertNothingPushed();
    ($this->push)('refs/tags/v1.2.3');
    ($this->push)('refs/heads/main');
    Queue::assertPushed(SyncReleaseTicketsJob::class, 2);

    $this->link->update(['release_mode' => 'branches', 'release_branch' => 'stable']);
    ($this->push)('refs/tags/v1.2.4');
    ($this->push)('refs/heads/stable');
    Queue::assertPushed(SyncReleaseTicketsJob::class, 3);

    $this->project->forceFill(['archived_at' => now()])->save();
    expect(SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toBe('skipped');
    $this->project->forceFill(['archived_at' => null, 'deleting_at' => now()])->save();
    expect(SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toBe('skipped')
        ->and(SyncReleaseTickets::run(Actor::automation('release'), Project::factory()->create()->id))->toBe('skipped');
});

it('reports a release branch or base branch GitHub does not know, and tags without a commit', function () {
    Queue::fake([SyncReleaseTicketsJob::class]);
    ($this->enable)(['mode' => 'branches', 'branch' => 'stable']);
    expect(fn () => SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toThrow(GitHubUnavailable::class, 'GitHub knows no release branch stable.');

    ($this->enable)(['mode' => 'tags']);
    unset($this->github->branches['main']);
    expect(fn () => SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toThrow(GitHubUnavailable::class, 'GitHub knows no base branch main.')
        ->and(ProjectRepository::query()->sole()->release_error)->toBe('GitHub knows no base branch main.');
});

it('leaves the work to the next sync when the setting moved while GitHub answered', function () {
    Queue::fake([SyncReleaseTicketsJob::class]);
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    $this->github->meanwhile = function () {
        ProjectRepository::query()->update(['release_tag_patterns' => ['v{major}.{minor}']]);
    };

    expect(SyncReleaseTickets::run(Actor::automation('release'), $this->project->id))->toBe('stale')
        ->and(ReleaseTicket::query()->exists())->toBeFalse();
});

it('leaves the relations of an archived release as they are when its tag moves', function () {
    $a = ($this->item)('A');
    $b = ($this->item)('B');
    ($this->enable)(['mode' => 'tags']);
    $start = ProjectRepository::query()->sole()->released_sha;
    ($this->tag)('v1.0.0', $this->github->commit("feat: {$a->key}"));
    $done = Workflow::query()->findOrFail($this->project->workflow_id)->states->firstWhere('category', StateCategory::Completed)->id;
    TransitionWorkItem::run(Actor::system($this->admin, 'test'), $a, ['to_state_id' => $done]);
    ArchiveWorkItem::run(Actor::system($this->admin, 'test'), $a);
    ArchiveWorkItem::run(Actor::system($this->admin, 'test'), ($this->last)());

    // the tag moves to a commit beside A that names B
    ($this->tag)('v1.0.0', $this->github->commit("feat: {$b->key}", 'hotfix', [$start]));

    expect(($this->contents)(($this->last)()))->toBe([$a->key])
        ->and(ProjectRepository::query()->sole()->release_error)->toBeNull();
});

it('keeps the open ticket open for a release without items before its items', function () {
    $x = ($this->item)('X');
    ($this->enable)(['mode' => 'tags']);
    $bump = $this->github->commit('chore: bump version');
    $this->github->commit("feat: {$x->key}");
    ($this->push)('refs/heads/main');
    $open = ($this->open)();

    ($this->tag)('v1.0.0', $bump);

    expect(($this->open)()->id)->toBe($open->id)
        ->and($open->fresh()->title)->toBe($this->next)
        ->and(($this->contents)($open))->toBe([$x->key])
        ->and(ReleaseTicket::query()->count())->toBe(1)
        ->and(ProjectRepository::query()->sole()->only(['released_name', 'release_last_item_id']))->toBe(['released_name' => 'v1.0.0', 'release_last_item_id' => null]);
});

it('names the Dependabot PRs werkbuch merged without an item in one comment of the ticket (WEBU-305)', function () {
    ($this->enable)(['mode' => 'tags']);
    // a PR werkbuch merged without an item: its row and its link without one, as the merge queue leaves them
    $merged = function (int $number, string $title): void {
        DependabotPullRequest::query()->create(['project_id' => $this->project->id, 'repository_github_id' => 700_000_001, 'number' => $number, 'status' => DependabotPullRequest::MERGED]);
        WorkItemLink::factory()->create(['work_item_id' => null, 'number' => $number, 'title' => $title, 'state' => WorkItemLink::MERGED, 'author' => 'dependabot[bot]']);
    };
    $note = fn (WorkItem $ticket) => Comment::query()->findOrFail(ReleaseTicket::query()->where('work_item_id', $ticket->id)->sole()->updates_comment_id)->body_text;
    $merged(21, 'Bump `pkg-21` from 2.0.0 to 2.1.0');
    $merged(22, 'Bump @types/node from 24.1.0 to 24.2.0');
    // a PR still open is no update yet
    DependabotPullRequest::query()->create(['project_id' => $this->project->id, 'repository_github_id' => 700_000_001, 'number' => 23, 'status' => DependabotPullRequest::OPEN]);
    $first = $this->github->commit('Bump pkg-21 from 2.0.0 to 2.1.0 (#21)');
    $this->github->commit('Bump @types/node from 24.1.0 to 24.2.0 (#22)');
    $this->github->commit('Bump pkg-23 (#23)');
    ($this->push)('refs/heads/main');

    // updates alone make the open ticket
    $open = ($this->open)();
    expect(($this->contents)($open))->toBe([])
        ->and($note($open))->toContain('feldwerk/website#21')->toContain('Bump pkg-21 from 2.0.0 to 2.1.0')
        ->toContain('feldwerk/website#22')->toContain('Bump @types/node from 24.1.0 to 24.2.0')->not->toContain('#23');

    ($this->tag)('v0.5.0', $first);
    $next = ($this->open)();
    expect($open->fresh()->title)->toBe('Release v0.5.0')
        ->and($note($open))->toContain('#21')->not->toContain('#22')
        ->and($note($next))->toContain('#22')->not->toContain('#21')
        ->and(Comment::query()->where('work_item_id', $open->id)->count())->toBe(1);

    // the list of the open ticket changes in its one comment; an update taken back leaves it saying so
    $merged(24, 'Bump pkg-24 from 1.0.0 to 1.1.0');
    $this->github->commit('Bump pkg-24 from 1.0.0 to 1.1.0 (#24)');
    ($this->push)('refs/heads/main');
    expect($note($next))->toContain('#22')->toContain('#24')->and(Comment::query()->where('work_item_id', $next->id)->count())->toBe(1);

    DependabotPullRequest::query()->whereIn('number', [22, 24])->update(['work_item_id' => WorkItem::factory()->create(['project_id' => $this->project->id])->id]);
    ($this->push)('refs/heads/main');
    expect($note($next))->toContain(__('releases.comment.updates_none', [], Locale::default()->value))->not->toContain('#22');
});

it('assigns only on creation: an assignee taken off stays off, a new lead gets the next ticket (WEBU-172)', function () {
    [$a, $b] = [($this->item)('A'), ($this->item)('B')];
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    ($this->push)('refs/heads/main');
    $open = ($this->open)();
    UpdateWorkItem::run(Actor::system($this->admin, 'test'), $open, ['assignee_id' => null]);

    $this->github->commit("feat: {$b->key}");
    ($this->push)('refs/heads/main');
    expect(($this->open)()->id)->toBe($open->id)
        ->and(($this->contents)($open))->toBe([$a->key, $b->key])
        ->and($open->fresh()->assignee_id)->toBeNull();

    $next = User::factory()->create();
    app(RoleAssignments::class)->setProjectRole($next, $this->project, ProjectRole::Member);
    UpdateProject::run(Actor::system($this->admin, 'test'), $this->project, ['lead_id' => $next->id]);
    ($this->tag)('v1.0.0', $this->github->branches['main']);
    $this->github->commit("feat: {$a->key} again");
    ($this->push)('refs/heads/main');
    expect(($this->last)()->assignee_id)->toBeNull()
        ->and(($this->open)()->assignee_id)->toBe($next->id);
});

it('makes the ticket without an assignee when the lead can take no work', function () {
    DeactivateUser::run(Actor::system($this->admin, 'test'), $this->lead);
    $a = ($this->item)('A');
    ($this->enable)(['mode' => 'tags']);
    $this->github->commit("feat: {$a->key}");
    ($this->push)('refs/heads/main');

    expect(($this->open)()->assignee_id)->toBeNull()
        ->and(ProjectRepository::query()->sole()->release_error)->toBeNull();
});
