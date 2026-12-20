<?php

namespace App\Actions\Releases;

use App\Actions\Agents\ApproveAndMerge;
use App\Actions\Agents\MergeThread;
use App\Actions\Agents\WakeAgent;
use App\Actions\Questions\AskQuestion;
use App\Domain\GitHub\CiState;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\ReleasePrepare;
use App\Domain\Releases\TagPatterns;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Jobs\SyncReleaseTicketsJob;
use App\Models\AgentThread;
use App\Models\GitHubMerge;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Tags an approved release (WEBU-264, spec Zu tun 9), from the job AnswerQuestion leaves after its commit: the tag the
 * answer named goes on the head of the base branch through the GitHub app, then the release tickets sync (the open
 * one closes as released). A tag that is there at that head already is done (a lost answer of GitHub); one elsewhere,
 * a project that no longer releases by tag, a tag that no longer matches the patterns or a refusal of GitHub fail.
 * A failure is a question of werkbuch itself to the lead of the project (else whoever approved) with the error and
 * the options „Erneut versuchen“ (action `release`, the same tag) and „Übernehme ich“. No HTTP under a lock.
 * A project that prepares releases by PR (WEBU-265) merges the release PR first, as any strand, and tags the merge: the
 * PR is the strand of the one item that blocks the release ticket, and the auto-merge holds it until then (`holds`). Did
 * tickets land on the base since the head of that PR, nothing happens: the strand goes back to its agent to update.
 * What a strand waits for (GitHub computing the PR, its CI running, GitHub without an answer) is no failure before the
 * last attempt of the job (`$last` false): the job comes again as MergeAgentPullRequest does.
 */
final class PublishRelease
{
    use AsAction;

    /** The permission of its token: writing a tag. */
    public const PERMISSIONS = ['contents' => 'write'];

    /** The reason of the question of a failure. */
    public const REASON = 'release';

    /**
     * @return string `tagged`, `failed` (a question asks the lead), `outdated` (the release PR goes back to its agent),
     *                `pending` (GitHub computes the PR), `ci` (its CI decides) or `stale` (the question is gone)
     *
     * @throws GitHubUnavailable when GitHub does not answer before the last attempt (the job tries again)
     */
    public function handle(Actor $actor, string $questionId, string $tag, bool $last = true): string
    {
        $question = Question::query()->with('workItem.project')->find($questionId);
        if ($question === null) {
            return 'stale';
        }
        $project = $question->workItem->project;

        $error = self::tagError($project, $tag, $question->option_id === null);
        if ($error !== null) {
            // trying the same tag again would fail the same way
            self::ask($actor, $question, $tag, $error, false);

            return 'failed';
        }

        try {
            $link = ProjectRepository::query()->with('repository.installation.app')->where('project_id', $project->id)->firstOrFail();
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            $repo = $link->repository->full_name;
            [$state, $head] = $link->release_prepare === ReleasePrepare::PullRequest->value ? self::merge($question->workItem, $link, $token, $last)
                : ['merged', GitHubApi::branchSha($token, $repo, $link->base_branch) ?? throw new RuntimeException("GitHub knows no branch {$link->base_branch}.")];
            if ($head === null) {
                return $state;
            }
            $tagged = GitHubApi::tags($token, $repo)[$tag] ?? null;
            if ($tagged === null) {
                GitHubApi::createTag($token, $repo, $tag, $head);
            } elseif ($tagged !== $head) {
                throw new RuntimeException("The tag {$tag} is on {$tagged} already.");
            }
        } catch (RuntimeException $e) {
            if (! $last && $e instanceof GitHubUnavailable && $e->transient()) {
                throw $e;
            }
            self::ask($actor, $question, $tag, $e->getMessage(), true);

            return 'failed';
        }

        Log::info("Release {$tag} of {$project->id} tagged at {$head}.");
        SyncReleaseTicketsJob::dispatch($project->id);

        return 'tagged';
    }

    /**
     * Why a tag is no release of the project: it does not release by tag, a typed tag where the release PR carries the
     * version (WEBU-289), or the tag (when given) matches none of its patterns; null when it is one.
     */
    public static function tagError(Project $project, ?string $tag, bool $typed = false): ?string
    {
        $link = ProjectRepository::query()->where('project_id', $project->id)->first();
        if ($link === null || $link->release_mode !== ReleaseMode::Tags->value) {
            return (string) __('field.question.release_off');
        }
        if ($typed && $link->release_prepare === ReleasePrepare::PullRequest->value) {
            return (string) __('field.question.release_typed');
        }
        $patterns = $link->release_tag_patterns ?? TagPatterns::DEFAULT;

        return $tag === null || TagPatterns::highest($patterns, [$tag]) !== null ? null
            : (string) __('field.question.release_tag', ['tag' => $tag, 'patterns' => implode(', ', $patterns)]);
    }

    /**
     * Whether a strand waits for the approval of a release (WEBU-265): its item blocks the open release ticket of a project
     * that prepares releases by PR. No auto-merge then (ApproveAndMerge), the approval merges it.
     */
    public static function holds(AgentThread $thread): bool
    {
        $link = ProjectRepository::query()->where('project_id', $thread->project_id)->first();

        return $link !== null && $link->release_open_item_id !== null && $link->release_mode === ReleaseMode::Tags->value
            && $link->release_prepare === ReleasePrepare::PullRequest->value
            && AgentFlow::blockersOf($link->release_open_item_id)->whereKey($thread->work_item_id)->exists();
    }

    /**
     * Merges the release PR as any strand and answers `merged` with the commit of the merge: the strand of the one item with
     * a PR that blocks the release ticket. A strand merged before (the tag failed then) answers its merge. Tickets on the
     * base since the head of the PR (the PR itself aside) wake its agent to update (`outdated`); before the last attempt
     * GitHub computing the PR is `pending`, a CI still to decide (also of the base merged into the branch, WEBU-211) `ci`.
     *
     * @return array{string, string|null}
     */
    private static function merge(WorkItem $ticket, ProjectRepository $link, string $token, bool $last): array
    {
        $threads = AgentThread::query()->whereIn('work_item_id', AgentFlow::blockersOf($ticket->id)->select('id'))->whereNotNull('pr_number')
            ->whereIn('status', [AgentThread::OPEN, AgentThread::PAUSED, AgentThread::MERGED])->orderByDesc('id')->get()->unique('work_item_id');
        if ($threads->count() !== 1) {
            throw new RuntimeException("The release ticket needs exactly one item with a pull request that blocks it, it has {$threads->count()}.");
        }
        /** @var AgentThread $thread */
        $thread = $threads->first();
        $actor = Actor::system(User::defaultBot(), 'agents');

        if ($thread->status !== AgentThread::MERGED) {
            $head = (string) $thread->head_sha;
            $landed = array_values(array_diff(SyncReleaseTickets::itemsOf($link, GitHubApi::compare($token, $link->repository->full_name, $head, $link->base_branch)), [$thread->work_item_id]));
            if ($landed !== []) {
                $keys = WorkItem::query()->whereIn('id', $landed)->orderBy('number')->get()->map(fn (WorkItem $item) => $item->key)->implode(', ');
                $said = ['pr' => '#'.$thread->pr_number, 'base' => $link->base_branch, 'keys' => $keys];
                WakeAgent::pullRequest($actor, $thread, self::REASON, __('releases.outdated.findings', $said, AgentFlow::locale()));
                AgentFlow::comment(User::defaultBot(), $ticket, __('releases.outdated.comment', $said, AgentFlow::locale()));

                return ['outdated', null];
            }

            $decided = ApproveAndMerge::run($actor, $thread, true);
            $outcome = 'failed';
            try {
                $outcome = $decided ? MergeThread::run($actor, $thread->id, $head) : (self::checking($thread) ? 'ci_pending' : 'not_ready');
            } finally {
                if ($decided && $outcome !== 'merged') {
                    // the decision of this try does not stand (`pending`, GitHub without an answer); one a killed try left is decided over
                    AgentThread::query()->whereKey($thread->id)->where('merge_sha', $head)->update(['merge_sha' => null]);
                }
            }
            $wait = match ($outcome) {
                'pending' => 'pending',
                'ci_pending', 'ci_failure', 'ci_cancelled', 'updated' => 'ci',
                default => null,
            };
            if ($wait !== null && ! $last) {
                return [$wait, null];
            }
            if ($outcome !== 'merged') {
                throw new RuntimeException("The release pull request #{$thread->pr_number} did not merge ({$outcome}).");
            }
        }

        return ['merged', GitHubMerge::query()->where('repository_id', $link->repository_id)->where('pr_number', $thread->pr_number)->whereNotNull('merge_sha')
            ->orderByDesc('started_at')->value('merge_sha') ?? throw new RuntimeException("werkbuch knows no merge commit of the release pull request #{$thread->pr_number}.")];
    }

    /**
     * Whether the strand's PR is still on its way to a merge: its checks run or have not come, or the approve went on to a
     * commit GitHub has not told of as the head yet (the base merged into it, WEBU-211).
     */
    private static function checking(AgentThread $thread): bool
    {
        $fresh = $thread->fresh() ?? $thread;
        $link = AgentFlow::linkOf($fresh);

        return $link !== null && (in_array(AgentFlow::ci($link), [CiState::PENDING, CiState::NONE], true)
            || ($fresh->review_verdict === 'approve' && $fresh->review_sha !== $fresh->head_sha));
    }

    /** The job gave up (killed, timed out at its last attempt): the lead is asked as after a failure, with „Erneut versuchen“. */
    public static function abandon(Actor $actor, string $questionId, string $tag, string $error): void
    {
        $question = Question::query()->with('workItem.project')->find($questionId);
        if ($question !== null) {
            self::ask($actor, $question, $tag, $error, true);
        }
    }

    /** The question of werkbuch after a failure; at an item that takes none (closed meanwhile) it is reported. */
    private static function ask(Actor $actor, Question $question, string $tag, string $error, bool $retry): void
    {
        $item = $question->workItem;
        $addressee = collect([$item->project->lead_id, $question->answered_by])
            ->map(fn (?string $id) => $id === null ? null : User::query()->find($id))
            ->first(fn (?User $user) => $user !== null && AskQuestion::addressable($user, $item));
        $locale = $addressee?->preferredLocale();

        try {
            AskQuestion::run($actor, $item, [
                'addressee_id' => $addressee->id ?? '',
                'summary' => mb_substr(__('questions.release.failed', ['tag' => $tag, 'error' => $error], $locale), 0, AskQuestion::SUMMARY_MAX),
                'options' => [
                    ...($retry ? [['id' => 'retry', 'label' => __('questions.release.retry', [], $locale), 'action' => AskQuestion::RELEASE, 'tag' => $tag]] : []),
                    ['id' => 'mine', 'label' => __('questions.release.mine', [], $locale)],
                ],
            ]);
        } catch (Problem|ValidationException $e) {
            report($e);
        }
    }
}
