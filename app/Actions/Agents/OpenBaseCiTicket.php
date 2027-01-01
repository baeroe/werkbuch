<?php

namespace App\Actions\Agents;

use App\Actions\Comments\AddComment;
use App\Actions\Links\LoadChecks;
use App\Actions\WorkItems\CreateWorkItem;
use App\Domain\GitHub\BaseCi;
use App\Domain\Workflow\AgentStep;
use App\Enums\Locale;
use App\Exceptions\Problem;
use App\GitHub\GitHubApi;
use App\GitHub\GitHubUnavailable;
use App\GitHub\InstallationTokens;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\BaseCiFailure;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkItem;
use App\Models\WorkItemLink;
use App\Support\Actor;
use App\Support\AgentFlow;
use App\Support\CatalogLock;
use App\Support\ProjectLock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

/**
 * Red CI on the base branch becomes a ticket (WEBU-221): with `ticket_base_ci` on, a commit that is still the head of
 * the base branch and whose CI ended red (BaseCi) gets a ticket of the type Bug (else the default type), priority high,
 * in the step `ready`, made by the default bot (a type Bug that cannot take it, for a required property, gives way to the default type). It goes to the one agent switched on in the project (with several the
 * review agent does not count) and wakes it; else, and when the commit is the merge of the fix of such a ticket (it
 * names that one), to the lead. While such a ticket is open a red commit only comments at it. Once per commit
 * (BaseCiFailure, under the lock of the project) while its ticket is open; once it closed, only red that ended after
 * that counts again (WEBU-338: a scheduled audit finds a new advisory at the same commit), and the row takes the new
 * ticket. No HTTP under a lock. Answers `off`, `outdated` (a newer commit or no
 * branch), `pending`, `green`, `known` (worked before), `commented`, `created`, or `refused` when the item could not be
 * made.
 */
final class OpenBaseCiTicket
{
    use AsAction;

    /** The reason of the changes of werkbuch here (the activity names it). */
    public const REASON = 'base_ci';

    public const PERMISSIONS = [...LoadChecks::PERMISSIONS, 'contents' => 'read', 'pull_requests' => 'read'];

    /**
     * @throws GitHubUnavailable when GitHub does not answer (the job tries again)
     */
    public function handle(Actor $actor, int $repositoryGithubId, string $sha): string
    {
        $link = ProjectRepository::query()->with('project', 'repository.installation.app')->whereHas('repository', fn ($query) => $query->where('github_id', $repositoryGithubId))->first();
        if ($link === null || $link->project->archived_at !== null || $link->project->deleting_at !== null || ! AgentProjectSettings::of($link->project_id)->ticket_base_ci) {
            return 'off';
        }

        $token = InstallationTokens::forLink($link, self::PERMISSIONS)['token'];
        $name = $link->repository->full_name;
        if (GitHubApi::branchSha($token, $name, $link->base_branch) !== $sha) {
            return 'outdated';
        }
        $failed = BaseCi::failed($link->base_branch, GitHubApi::workflowRuns($token, $name, $sha), GitHubApi::checkRuns($token, $name, $sha));
        if ($failed === null || $failed === []) {
            return $failed === null ? 'pending' : 'green';
        }
        if (self::known($link->project_id, $sha, $failed)) {
            return 'known';
        }

        $pull = GitHubApi::mergedPullOf($token, $name, $sha);
        $project = $link->project;
        $before = $pull === null ? null : BaseCiFailure::query()->where('project_id', $project->id)
            ->whereIn('work_item_id', WorkItemLink::query()->select('work_item_id')->where('repository_github_id', $repositoryGithubId)->where('number', $pull['number']))
            ->with('item')->orderByDesc('id')->first();
        $agent = $before === null ? self::agent($project) : null;

        $locale = Locale::default()->value;
        $short = substr($sha, 0, 7);
        $facts = __('agents.base_ci.facts', [
            'branch' => $link->base_branch, 'commit' => "[{$short}]({$link->repository->html_url}/commit/{$sha})",
        ], $locale)
            .($pull === null ? '' : "\n\n".__('agents.base_ci.pull', ['pr' => "[{$name}#{$pull['number']}]({$pull['url']})"], $locale))
            ."\n\n".__('agents.base_ci.checks', [], $locale)."\n\n"
            .implode("\n", array_map(fn (array $check) => '- '.($check['url'] === null ? $check['name'] : "[{$check['name']}]({$check['url']})").": {$check['conclusion']}", $failed));
        $description = $facts."\n\n".__('agents.base_ci.task', ['branch' => $link->base_branch], $locale)
            .($before === null ? '' : "\n\n".__('agents.base_ci.loop', ['key' => $before->item->key], $locale));

        $creator = Actor::automation(self::REASON);
        $input = [
            'project_id' => $project->id, 'priority' => 'high', 'state_id' => Workflow::query()->find($project->workflow_id)?->agentState(AgentStep::Ready),
            'assignee_id' => $agent->id ?? $project->lead_id,
            'title' => __('agents.base_ci.title', ['branch' => $link->base_branch, 'sha' => $short], $locale), 'description' => $description,
        ];
        $bug = self::bugType($project);
        try {
            try {
                $item = self::file($creator, [...$input, 'type_id' => $bug], $agent, $repositoryGithubId, $sha, $facts, $failed);
            } catch (Problem|ValidationException $e) {
                // the type Bug may require a property werkbuch cannot fill: then the default type
                $item = $bug === null ? throw $e : self::file($creator, $input, $agent, $repositoryGithubId, $sha, $facts, $failed);
            }
        } catch (Problem|ValidationException $e) {
            // a default type that requires a property without a default, a lead who may not take items: no ticket
            report(new RuntimeException("Red CI at {$sha} of repo {$repositoryGithubId} could not become an item.", 0, $e));

            return 'refused';
        }

        return is_string($item) ? $item : 'created';
    }

    /**
     * The ticket, or the comment at the open one, under the lock of the project: `known` when another look took the
     * commit meanwhile, `commented`, or the new item, whose agent wakes in the same transaction (a failed wake leaves
     * no ticket without its run; the job tries again).
     *
     * @param  array<string, mixed>  $input  the body of the new item
     * @param  list<array{name: string, conclusion: string, url: ?string, ended: ?string}>  $failed  what failed (BaseCi)
     *
     * @throws Problem
     * @throws ValidationException
     */
    private static function file(Actor $creator, array $input, ?User $agent, int $repositoryGithubId, string $sha, string $facts, array $failed): WorkItem|string
    {
        $prepared = CreateWorkItem::prepare($creator, $input);

        return DB::transaction(function () use ($creator, $agent, $repositoryGithubId, $sha, $prepared, $facts, $failed): WorkItem|string {
            CatalogLock::share();
            $locked = ProjectLock::lock($prepared['project']);
            if (self::known($locked->id, $sha, $failed)) {
                return 'known';
            }

            $open = BaseCiFailure::query()->where('project_id', $locked->id)
                ->whereHas('item', fn ($items) => $items->whereNull('closed_at')->whereNull('archived_at'))->with('item')->orderByDesc('id')->first();
            $item = $open === null ? CreateWorkItem::insert($creator, $locked, $prepared) : $open->item;
            BaseCiFailure::query()->updateOrCreate(['project_id' => $locked->id, 'sha' => $sha], ['work_item_id' => $item->id, 'repository_github_id' => $repositoryGithubId]);
            if ($open !== null) {
                AddComment::run($creator, $item, ['body' => __('agents.base_ci.again', [], Locale::default()->value)."\n\n".$facts]);

                return 'commented';
            }
            if ($agent !== null) {
                WakeAgent::run($creator, $item, $agent, ['kind' => 'assigned']);
            }

            return $item;
        }, 3);
    }

    /**
     * Whether the commit has its ticket: an open one, or a closed one when nothing of what failed ended after it closed
     * (a check GitHub gives no end counts as new).
     *
     * @param  list<array{name: string, conclusion: string, url: ?string, ended: ?string}>  $failed
     */
    private static function known(string $projectId, string $sha, array $failed): bool
    {
        $row = BaseCiFailure::query()->where('project_id', $projectId)->where('sha', $sha)->with('item')->first();
        $closed = $row?->item->closed_at;

        return $row !== null && ($closed === null || array_filter($failed, fn (array $check) => $check['ended'] === null || Carbon::parse($check['ended'])->greaterThan($closed)) === []);
    }

    /** The one agent that works in the project; with several the review agent does not count. Null for none or several. */
    private static function agent(Project $project): ?User
    {
        $agents = User::query()->whereIn('id', AgentConfig::query()->select('bot_id')->where('enabled', true))->orderBy('id')->get()
            ->filter(fn (User $bot) => AgentFlow::refusal($bot, $project) === null);
        if ($agents->count() > 1) {
            $agents = $agents->where('id', '!=', AgentProjectSettings::of($project->id)->review_bot_id);
        }

        return $agents->count() === 1 ? $agents->first() : null;
    }

    /** The type Bug switched on in the project, else null for its default type. */
    private static function bugType(Project $project): ?string
    {
        $type = $project->types()->where('name', 'Bug')->where('is_epic', false)->whereNull('archived_at')->value('work_item_types.id');

        return is_string($type) ? $type : null;
    }
}
