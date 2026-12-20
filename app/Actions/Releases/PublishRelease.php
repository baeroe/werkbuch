<?php

namespace App\Actions\Releases;

use App\Actions\Questions\AskQuestion;
use App\Domain\Releases\ReleaseMode;
use App\Domain\Releases\TagPatterns;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\InstallationTokens;
use App\Jobs\SyncReleaseTicketsJob;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Question;
use App\Models\User;
use App\Support\Actor;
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
 */
final class PublishRelease
{
    use AsAction;

    /** The permission of its token: writing a tag. */
    public const PERMISSIONS = ['contents' => 'write'];

    /** The reason of the question of a failure. */
    public const REASON = 'release';

    /**
     * @return string `tagged`, `failed` (a question asks the lead) or `stale` (the question is gone)
     */
    public function handle(Actor $actor, string $questionId, string $tag): string
    {
        $question = Question::query()->with('workItem.project')->find($questionId);
        if ($question === null) {
            return 'stale';
        }
        $project = $question->workItem->project;

        $error = self::tagError($project, $tag);
        if ($error !== null) {
            // trying the same tag again would fail the same way
            self::ask($actor, $question, $tag, $error, false);

            return 'failed';
        }

        try {
            $link = ProjectRepository::query()->with('repository.installation.app')->where('project_id', $project->id)->firstOrFail();
            $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
            $repo = $link->repository->full_name;
            $head = GitHubApi::branchSha($token, $repo, $link->base_branch)
                ?? throw new RuntimeException("GitHub knows no branch {$link->base_branch}.");
            $tagged = GitHubApi::tags($token, $repo)[$tag] ?? null;
            if ($tagged === null) {
                GitHubApi::createTag($token, $repo, $tag, $head);
            } elseif ($tagged !== $head) {
                throw new RuntimeException("The tag {$tag} is on {$tagged} already.");
            }
        } catch (RuntimeException $e) {
            self::ask($actor, $question, $tag, $e->getMessage(), true);

            return 'failed';
        }

        Log::info("Release {$tag} of {$project->id} tagged at {$head}.");
        SyncReleaseTicketsJob::dispatch($project->id);

        return 'tagged';
    }

    /**
     * Why a tag is no release of the project: it does not release by tag, or the tag (when given) matches none of its
     * patterns; null when it is one.
     */
    public static function tagError(Project $project, ?string $tag): ?string
    {
        $link = ProjectRepository::query()->where('project_id', $project->id)->first();
        if ($link === null || $link->release_mode !== ReleaseMode::Tags->value) {
            return (string) __('field.question.release_off');
        }
        $patterns = $link->release_tag_patterns ?? TagPatterns::DEFAULT;

        return $tag === null || TagPatterns::highest($patterns, [$tag]) !== null ? null
            : (string) __('field.question.release_tag', ['tag' => $tag, 'patterns' => implode(', ', $patterns)]);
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
