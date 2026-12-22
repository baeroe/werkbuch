<?php

namespace App\Actions\Releases;

use App\Access\Assignable;
use App\Actions\Comments\AddComment;
use App\Actions\Comments\EditComment;
use App\Actions\WorkItems\AddRelation;
use App\Actions\WorkItems\CreateWorkItem;
use App\Actions\WorkItems\RemoveRelation;
use App\Actions\WorkItems\TransitionWorkItem;
use App\Actions\WorkItems\UpdateWorkItem;
use App\Domain\GitHub\KeywordHit;
use App\Domain\GitHub\LinkKeywords;
use App\Domain\Releases\CommitMessages;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\TagPatterns;
use App\Domain\Workflow\StateCategory;
use App\Enums\Locale;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\DependabotPullRequest;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RelationType;
use App\Models\ReleaseRelation;
use App\Models\ReleaseTicket;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowState;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Models\WorkItemRelation;
use App\Support\Actor;
use App\Support\CatalogLock;
use App\Support\ItemLock;
use App\Support\ProjectLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Brings the release tickets of a project in line with GitHub (spec `2026-12-03-release-tickets-design.md` 4, 5; A816).
 * Before any lock it asks GitHub: the state N (the highest tag that matches a pattern, or the head of the release
 * branch), what came since the last release (`released_sha...N`) and what is still open (`N...base branch`); commits
 * become items by their keys (LinkKeywords, `skip` does not count) and by the PR they name (its links, and the merged
 * children of an epic with its own branch). Then, under the locks (organization shared, the project and its repo row
 * `for update`: one sync of a project at a time, no second ticket), and only when the setting and the state are still
 * the ones it read: a release closes the open ticket (or one made for it) with what was released, named „Release
 * <tag>“ or „Release <date>“; the same tag on another commit syncs the ticket of that release again; the open ticket
 * (made when something is open) relates to what is open. Only relations it made itself are removed. The merged
 * Dependabot PRs without an item a ticket has (WEBU-305) stand in one comment of werkbuch at it (`updates_comment_id`),
 * written anew when they change. The work is the
 * default bot's, quiet, with the reason `release`. A refusal of GitHub or of the item rules changes nothing of the
 * tickets: it is kept as `release_error` and thrown again (the job tries again).
 */
final class SyncReleaseTickets
{
    use AsAction;

    /** The reason of the changes (`meta.reason`, the history says „Release“). */
    public const REASON = 'release';

    /** The permission its token needs: reading tags, branches and commits. */
    public const PERMISSIONS = ['contents' => 'read'];

    /**
     * @return string `skipped` (off, no repo, archived or in deletion), `stale` (the setting or state moved meanwhile: the
     *                sync after that change does the work) or `synced`
     *
     * @throws GitHubUnavailable
     * @throws Problem
     * @throws ValidationException
     */
    public function handle(Actor $actor, string $projectId): string
    {
        $link = ProjectRepository::query()->with(['repository', 'project.identifiers'])->where('project_id', $projectId)->first();
        if ($link === null || $link->release_mode === ReleaseMode::Off->value || $link->project->archived_at !== null || $link->project->deleting_at !== null) {
            return 'skipped';
        }

        try {
            $plan = self::read($link);

            return DB::transaction(fn () => self::write($actor, $link, $plan), 3);
        } catch (GitHubUnavailable|Problem|ValidationException $e) {
            ProjectRepository::query()->whereKey($link->id)->update(['release_error' => mb_substr($e->getMessage(), 0, 500)]);

            throw $e;
        }
    }

    /**
     * Whether a push of a ref counts (spec 5.4): the base branch, the release branch, a tag that matches a pattern (its
     * deletion too).
     */
    public static function counts(ProjectRepository $link, string $ref): bool
    {
        $tag = str_starts_with($ref, 'refs/tags/') ? substr($ref, strlen('refs/tags/')) : null;

        return match ($link->release_mode) {
            ReleaseMode::Tags->value => $ref === 'refs/heads/'.$link->base_branch
                || ($tag !== null && TagPatterns::highest($link->release_tag_patterns ?? TagPatterns::DEFAULT, [$tag]) !== null),
            ReleaseMode::Branches->value => in_array($ref, ['refs/heads/'.$link->base_branch, 'refs/heads/'.$link->release_branch], true),
            default => false,
        };
    }

    /**
     * What GitHub says, before any lock: the new state, the kind of change, the released items and the open ones.
     *
     * @return array{kind: string, sha: string, name: ?string, released: list<string>, open: list<string>, released_updates: list<string>, open_updates: list<string>}
     */
    private static function read(ProjectRepository $link): array
    {
        $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
        $repo = $link->repository->full_name;
        $patterns = $link->release_tag_patterns ?? TagPatterns::DEFAULT;

        if ($link->release_mode === ReleaseMode::Tags->value) {
            $tags = GitHubApi::tags($token, $repo);
            $name = TagPatterns::highest($patterns, array_map('strval', array_keys($tags)));
            $sha = $name === null ? null : $tags[$name];
        } else {
            $name = null;
            $sha = GitHubApi::branchSha($token, $repo, (string) $link->release_branch)
                ?? throw new GitHubUnavailable(GitHubUnavailable::GITHUB, "GitHub knows no release branch {$link->release_branch}.", 404);
        }

        $kind = match (true) {
            $link->released_sha === null => 'take',
            $sha === null => 'none',
            $name !== null && $name === $link->released_name => $sha === $link->released_sha ? 'none' : 'retag',
            // branches: the head of the release branch moved; tags: a higher tag (a lower one, a backport, changes nothing)
            $name === null => $sha === $link->released_sha ? 'none' : 'release',
            $link->released_name === null || TagPatterns::highest($patterns, [$link->released_name, $name]) === $name => 'release',
            default => 'none',
        };

        // without a matching tag yet, the head of the base branch when switched on is the start (spec 5.2)
        $state = match ($kind) {
            'take' => $sha ?? GitHubApi::branchSha($token, $repo, $link->base_branch) ?? throw new GitHubUnavailable(GitHubUnavailable::GITHUB, "GitHub knows no base branch {$link->base_branch}.", 404),
            'none' => (string) $link->released_sha,
            default => (string) $sha,
        };
        $from = $kind === 'release' ? $link->released_sha : ($kind === 'retag' ? $link->released_previous_sha : null);
        $releasedCommits = $from === null ? [] : GitHubApi::compare($token, $repo, $from, $state);
        $openCommits = GitHubApi::compare($token, $repo, $state, $link->base_branch);

        return ['kind' => $kind, 'sha' => $state, 'name' => $kind === 'none' ? $link->released_name : $name,
            'released' => self::itemsOf($link, $releasedCommits), 'open' => self::itemsOf($link, $openCommits),
            'released_updates' => self::updatesOf($link, $releasedCommits), 'open_updates' => self::updatesOf($link, $openCommits)];
    }

    /**
     * The items of the project the commits name (spec 5.3): keys of the project and its former identifiers in the whole
     * message, the items linked with the PR the message names, and for the PR of an epic with its own branch the merged
     * children of its strand; never a release ticket. In the order of their IDs.
     *
     * @param  list<array{sha: string, message: string}>  $commits
     * @return list<string>
     */
    public static function itemsOf(ProjectRepository $link, array $commits): array
    {
        /** @var list<string> $identifiers */
        $identifiers = [$link->project->identifier, ...$link->project->identifiers->pluck('identifier')->all()];
        $numbers = [];
        $pulls = [];
        foreach ($commits as $commit) {
            foreach (LinkKeywords::parse($commit['message'], '', $identifiers) as $hit) {
                if ($hit->kind !== KeywordHit::SKIP) {
                    $numbers[$hit->number] = true;
                }
            }
            $pull = CommitMessages::pullNumber($commit['message']);
            if ($pull !== null) {
                $pulls[$pull] = true;
            }
        }

        $github = $link->repository->github_id;
        $epics = AgentThread::query()->where('project_id', $link->project_id)->where('repository_github_id', $github)->whereIn('pr_number', array_keys($pulls))->pluck('id');

        return array_values(WorkItem::query()->where('project_id', $link->project_id)->whereNotIn('id', ReleaseTicket::query()->select('work_item_id'))
            ->where(fn ($query) => $query->whereIn('number', array_keys($numbers))
                ->orWhereIn('id', WorkItemLink::query()->select('work_item_id')->where('kind', WorkItemLink::PULL_REQUEST)
                    ->where('repository_github_id', $github)->whereIn('number', array_keys($pulls)))
                ->orWhereIn('id', AgentThread::query()->select('work_item_id')->whereIn('parent_thread_id', $epics)->where('status', AgentThread::MERGED)))
            ->orderBy('id')->pluck('id')->all());
    }

    /**
     * The merged Dependabot PRs of the project without an item (WEBU-305) the commits name, as lines of the comment of a
     * ticket: the PR as a link, its title as code (no mention, no reference), in the order of their numbers.
     *
     * @param  list<array{sha: string, message: string}>  $commits
     * @return list<string>
     */
    private static function updatesOf(ProjectRepository $link, array $commits): array
    {
        $pulls = array_values(array_filter(array_map(fn (array $commit) => CommitMessages::pullNumber($commit['message']), $commits)));
        $github = $link->repository->github_id;
        $merged = DependabotPullRequest::query()->where('project_id', $link->project_id)->where('repository_github_id', $github)
            ->whereNull('work_item_id')->where('status', DependabotPullRequest::MERGED)->whereIn('number', $pulls)->select('number');

        return array_values(WorkItemLink::query()->whereNull('work_item_id')->where('repository_github_id', $github)->whereIn('number', $merged)->orderBy('number')->get()
            ->map(fn (WorkItemLink $pr) => "- [{$pr->repository}#{$pr->number}]({$pr->url}): `".str_replace('`', '', $pr->title).'`')->all());
    }

    /**
     * The tickets as GitHub says, under the locks.
     *
     * @param  array{kind: string, sha: string, name: ?string, released: list<string>, open: list<string>, released_updates: list<string>, open_updates: list<string>}  $plan
     */
    private static function write(Actor $actor, ProjectRepository $link, array $plan): string
    {
        $organization = CatalogLock::share();
        $project = ProjectLock::lock($link->project);
        $repo = ProjectRepository::query()->lockForUpdate()->find($link->id);
        $read = ['release_mode', 'release_tag_patterns', 'release_branch', 'base_branch', 'released_sha', 'released_name'];
        if ($project->archived_at !== null || $repo === null || $repo->project_id !== $project->id || $repo->only($read) !== $link->only($read)) {
            return 'stale';
        }

        $workflow = Workflow::query()->with(['states', 'transitions'])->findOrFail($project->workflow_id);
        $open = self::openTicket($repo->release_open_item_id);
        $last = $repo->release_last_item_id;
        $previous = $repo->released_previous_sha;
        // a release by branch is named by the day of the organization
        $name = $plan['kind'] === 'release' && $plan['name'] === null ? now($organization->timezone)->toDateString() : $plan['name'];

        if ($plan['kind'] === 'release' || $plan['kind'] === 'retag') {
            // a release without items (nor updates) closes nothing, the open ticket stays open (spec 4.3)
            $any = $plan['released'] !== [] || $plan['released_updates'] !== [];
            $ticket = $plan['kind'] === 'retag' ? WorkItem::query()->find($last) : ($any ? $open : null);
            $previous = $plan['kind'] === 'release' ? $repo->released_sha : $previous;
            $last = null;

            if ($ticket !== null || $any) {
                $fresh = $ticket === null;
                $ticket ??= self::create($actor, $project, $repo);
                self::relate($actor, $ticket, $plan['released']);
                self::note($actor, $ticket, $plan['released_updates']);
                if ($plan['kind'] === 'release' || $fresh) {
                    self::close($actor, $ticket, $workflow, __('releases.title.release', ['name' => (string) $name], Locale::default()->value));
                }
                $open = $open?->id === $ticket->id ? null : $open;
                $last = $ticket->id;
            }
        }

        if ($open === null && ($plan['open'] !== [] || $plan['open_updates'] !== [])) {
            $open = self::create($actor, $project, $repo);
            self::start($actor, $open, $workflow);
        }
        if ($open !== null) {
            self::relate($actor, $open, $plan['open']);
            self::note($actor, $open, $plan['open_updates']);
        }

        $repo->forceFill([
            'released_sha' => $plan['sha'], 'released_name' => $name, 'released_previous_sha' => $previous,
            'release_open_item_id' => $open?->id, 'release_last_item_id' => $last, 'release_synced_at' => now(), 'release_error' => null,
        ])->save();

        return 'synced';
    }

    /** The open ticket, unless it went (closed, archived or deleted by hand: werkbuch leaves it so, spec 4.3). */
    private static function openTicket(?string $id): ?WorkItem
    {
        $item = $id === null ? null : WorkItem::query()->with('state')->find($id);

        return $item === null || $item->archived_at !== null || $item->state->category->isClosed() ? null : $item;
    }

    /** A new ticket „Nächstes Release“: the default type of the project, the label, the lead (nobody if they can take no work). */
    private static function create(Actor $actor, Project $project, ProjectRepository $repo): WorkItem
    {
        // no text to read: prepare() is cheap under the locks
        $prepared = CreateWorkItem::prepare($actor, ['project_id' => $project->id, 'type_id' => $project->default_type_id,
            'title' => __('releases.title.next', [], Locale::default()->value), 'label_ids' => $repo->release_label_id === null ? [] : [$repo->release_label_id],
            'assignee_id' => Assignable::check(User::query()->findOrFail($project->lead_id), $project) ? $project->lead_id : null]);
        $item = CreateWorkItem::insert($actor, $project, $prepared);
        ReleaseTicket::query()->create(['project_id' => $project->id, 'work_item_id' => $item->id]);

        return $item;
    }

    /** A new ticket goes to the first state of the category Started, if there is one and the workflow lets it. */
    private static function start(Actor $actor, WorkItem $ticket, Workflow $workflow): void
    {
        $started = $workflow->states->sortBy('position')->first(fn (WorkflowState $state) => $state->category === StateCategory::Started);
        if ($started !== null && $started->id !== $ticket->state_id) {
            self::move($actor, $ticket, $workflow, $started->id);
        }
    }

    /** The release: the new title, then the state of the step `merged` (or the first of Completed). */
    private static function close(Actor $actor, WorkItem $ticket, Workflow $workflow, string $title): void
    {
        $locked = ItemLock::take($ticket);
        if ($locked->title !== $title && $locked->archived_at === null) {
            UpdateWorkItem::apply($actor, $locked, ['title' => $title]);
        }
        $target = $workflow->doneState();
        if ($target !== null && ! $locked->state->category->isClosed()) {
            self::move($actor, $locked, $workflow, $target);
        }
    }

    /**
     * Moves a ticket with the check of the transition; a move the workflow refuses leaves the state and says so in a
     * comment of the default bot (spec 4.3). The ticket counts as closed anyway.
     */
    private static function move(Actor $actor, WorkItem $ticket, Workflow $workflow, string $stateId): void
    {
        $locked = ItemLock::take($ticket);
        $from = $locked->state_id;

        try {
            TransitionWorkItem::move($actor, $locked, $stateId, null);
        } catch (Problem|ValidationException) {
            $names = $workflow->states->pluck('name', 'id');
            AddComment::run($actor, $locked, ['body' => __('releases.comment.not_moved', ['from' => $names[$from] ?? '?', 'to' => $names[$stateId] ?? '?'], Locale::default()->value)]);
        }
    }

    /**
     * The one comment of werkbuch at a ticket that names its merged Dependabot PRs without an item (WEBU-305): made once
     * there are some, written anew when they change (one deleted by hand comes back); an archived ticket stays as it is.
     *
     * @param  list<string>  $lines
     */
    private static function note(Actor $actor, WorkItem $ticket, array $lines): void
    {
        $record = ReleaseTicket::query()->where('work_item_id', $ticket->id)->firstOrFail();
        $comment = $record->updates_comment_id === null ? null : Comment::query()->find($record->updates_comment_id);
        if (($lines === [] && $comment === null) || $ticket->archived_at !== null) {
            return;
        }

        $locale = Locale::default()->value;
        $body = __('releases.comment.updates', [], $locale)."\n\n".($lines === [] ? __('releases.comment.updates_none', [], $locale) : implode("\n", $lines));
        if ($comment === null) {
            $record->forceFill(['updates_comment_id' => AddComment::run($actor, $ticket, ['body' => $body])->id])->save();
        } else {
            EditComment::run($actor, $comment, ['body' => $body]);
        }
    }

    /**
     * Relates a ticket to exactly the items given, as far as werkbuch made the relations: a pair related with `relates`
     * already (by hand, by `link_references`) gets no second one, and only relations werkbuch made go when their item
     * is no longer given (spec 4.2). One it made and somebody removed comes back.
     *
     * @param  list<string>  $itemIds
     */
    private static function relate(Actor $actor, WorkItem $ticket, array $itemIds): void
    {
        $relates = RelationType::query()->where('built_in', 'relates')->value('id') ?? throw new RuntimeException('The built-in relation type relates is gone.');
        $record = ReleaseTicket::query()->where('work_item_id', $ticket->id)->firstOrFail();
        $relations = WorkItemRelation::query()->where('type_id', $relates)
            ->where(fn ($query) => $query->where('source_id', $ticket->id)->orWhere('target_id', $ticket->id))->get();
        $own = ReleaseRelation::query()->where('release_ticket_id', $record->id)->pluck('relation_id')->all();
        $other = fn (WorkItemRelation $relation) => $relation->source_id === $ticket->id ? $relation->target_id : $relation->source_id;
        $related = $relations->map($other)->all();

        foreach ($relations as $relation) {
            if (in_array($relation->id, $own, true) && ! in_array($other($relation), $itemIds, true)) {
                try {
                    RemoveRelation::run($actor, $relation);
                } catch (Problem) {
                    // the ticket and the item are archived: the relation stays as it is
                }
            }
        }

        foreach (array_diff($itemIds, $related) as $itemId) {
            try {
                $relation = AddRelation::run($actor, $ticket, ['type_id' => $relates, 'target_id' => $itemId]);
            } catch (Problem|ValidationException) {
                // the item went meanwhile, or the ticket is archived: nothing to relate
                continue;
            }
            ReleaseRelation::query()->create(['release_ticket_id' => $record->id, 'relation_id' => $relation->id]);
        }
    }
}
