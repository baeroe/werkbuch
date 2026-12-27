<?php

namespace App\Support;

use App\Access\RunTokenGuard;
use App\Domain\Agents\Brakes;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Domain\GitHub\RepoPermissions;
use App\Domain\Workflow\StateCategory;
use App\Events\EventType;
use App\Exceptions\Problem;
use App\GitHub\InstallationTokens;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Event;
use App\Models\Organization;
use App\Models\ProjectRepository;
use App\Models\User;
use App\Models\WorkItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * The rounds of the manager (spec Klaus 8.2, 8.3): whether one is due, when the next one comes, which repos it reads,
 * and the nudges it made today, the count of its brake. A nudge is an event of the token of a round at an item: a run
 * queued (starting a run again, resuming a strand) or failed CI jobs run again (`meta.item_ids`).
 */
final class ManagerRounds
{
    /** The installation token a round reads a repo with. */
    public const READ = RepoPermissions::READ;

    /** The round waiting or running, or null. */
    public static function current(): ?AgentRun
    {
        return AgentRun::query()->where('type', RunType::Manage->value)
            ->whereIn('status', [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value])
            ->orderByDesc('id')->first();
    }

    /**
     * When the next round is queued: the last one plus the interval of the organization, now when there was none;
     * null without a manager or while a round waits or runs.
     */
    public static function nextAt(): ?CarbonImmutable
    {
        if (AgentConfig::manager() === null || self::current() !== null) {
            return null;
        }

        $last = AgentRun::query()->where('type', RunType::Manage->value)->orderByDesc('id')->value('created_at');

        return $last === null ? CarbonImmutable::now() : CarbonImmutable::parse($last)->addMinutes(Organization::current()->manager_interval);
    }

    /**
     * The repos a round reads (spec Klaus 8.2): of every project not archived with a repo where a strand of an agent is
     * open or paused or where the manager keeps the backlog, each with a reading token of its installation. A repo the
     * app does not reach is left out and reported; the round goes on without it.
     *
     * @return list<array{project: array{id: string, identifier: string}, full_name: string, repo_url: string, default_branch: string, token: string, expires_at: string}>
     */
    public static function repositories(): array
    {
        $working = AgentThread::query()->whereIn('status', [AgentThread::OPEN, AgentThread::PAUSED])->distinct()->pluck('project_id')->all();
        $backlog = AgentProjectSettings::query()->where('manager_backlog', true)->pluck('project_id')->all();
        $links = ProjectRepository::query()->with(['project', 'repository.installation.app'])
            ->whereIn('project_id', array_values(array_unique([...$working, ...$backlog])))
            ->whereHas('project', fn (Builder $project) => $project->whereNull('archived_at')->whereNull('deleting_at'))
            ->orderBy('project_id')->get();

        $out = [];
        foreach ($links as $link) {
            try {
                $token = InstallationTokens::forLink($link, self::READ);
            } catch (Throwable $e) {
                report($e);

                continue;
            }
            $out[] = [
                'project' => ['id' => $link->project->id, 'identifier' => $link->project->identifier],
                'full_name' => $link->repository->full_name,
                'repo_url' => $link->repository->cloneUrl(),
                'default_branch' => $link->repository->default_branch,
                ...$token,
            ];
        }

        return $out;
    }

    /**
     * How often rounds nudged the item today (the day of the organization), or all items together; the count of the
     * brake and of the dashboard. A nudge is a run queued by the token of a round (starting a run again, resuming) or
     * queued for a change the round made (an assignment or a move that wakes the agent, its `trigger_event_id`), and
     * failed CI jobs a round ran again. A comment of a round wakes no agent (FollowEvent) and is none.
     */
    public static function nudges(?string $itemId = null): int
    {
        return self::nudgeEvents($itemId)->count();
    }

    /**
     * What rounds did today for the dashboard (WEBU-261): the nudges as the brake counts them with the items they
     * touched, the items they created (the bugs) and the items they assigned to someone (the ones they handed out).
     *
     * @return array{nudges: int, nudged: list<string>, created: list<string>, assigned: list<string>}
     */
    public static function today(): array
    {
        $nudges = self::nudgeEvents()->orderBy('occurred_at')->orderBy('id')->get(['meta']);
        $byRound = fn (EventType $type) => Event::query()->where('type', $type->value)->where('occurred_at', '>=', self::since())->whereIn('meta->run_id', self::rounds());
        $ids = fn ($list) => array_values(array_unique(array_map('strval', $list)));

        return [
            'nudges' => $nudges->count(),
            'nudged' => $ids($nudges->flatMap(fn (Event $event) => (array) ($event->meta['item_ids'] ?? $event->meta['item_id'] ?? []))->all()),
            'created' => $ids($byRound(EventType::WorkItemCreated)->orderBy('occurred_at')->pluck('subject_id')->all()),
            'assigned' => $ids($byRound(EventType::WorkItemAssigned)->whereNotNull('changes->assignee_id->new')->orderBy('occurred_at')->pluck('subject_id')->all()),
        ];
    }

    /** The start of today in the time zone of the organization, in UTC. */
    private static function since(): CarbonImmutable
    {
        return CarbonImmutable::now(Organization::current()->timezone)->startOfDay()->utc();
    }

    /** @return Builder<AgentRun> */
    private static function rounds(): Builder
    {
        return AgentRun::query()->select('id')->where('type', RunType::Manage->value);
    }

    /** @return Builder<Event> */
    private static function nudgeEvents(?string $itemId = null): Builder
    {
        $since = self::since();
        $rounds = self::rounds();
        $byRound = Event::query()->select('id')->where('occurred_at', '>=', $since)->whereIn('meta->run_id', $rounds);
        $woken = AgentRun::query()->select('id')->whereIn('trigger_event_id', $byRound);

        return Event::query()->where('occurred_at', '>=', $since)
            ->where(fn (Builder $nudge) => $nudge
                ->where(fn (Builder $queued) => $queued->where('type', EventType::AgentRunQueued->value)
                    ->where(fn (Builder $how) => $how->whereIn('meta->run_id', $rounds)->orWhereIn('subject_id', $woken))
                    ->when($itemId === null, fn (Builder $any) => $any->whereNotNull('meta->item_id'), fn (Builder $one) => $one->where('meta->item_id', $itemId)))
                ->orWhere(fn (Builder $ci) => $ci->where('type', EventType::GitHubCiRerun->value)->whereIn('meta->run_id', $rounds)
                    ->when($itemId !== null, fn (Builder $one) => $one->whereJsonContains('meta->item_ids', $itemId))));
    }

    /**
     * The brake of the manager (spec Klaus 8.3): a round that nudged one of the items `Brakes::MANAGER_NUDGES` times
     * today is refused with 409 `manager_brake`; it asks the person instead. Everybody else passes.
     *
     * @param  list<string>  $itemIds
     *
     * @throws Problem
     */
    public static function brake(Actor $actor, array $itemIds): void
    {
        if ($itemIds === [] || ! RunTokenGuard::isRound($actor)) {
            return;
        }

        foreach ($itemIds as $id) {
            if (self::nudges($id) >= Brakes::MANAGER_NUDGES) {
                $key = WorkItem::query()->with('project')->whereKey($id)->first()->key ?? $id;

                throw Problem::conflict('manager_brake', [], __('problem.detail.manager_brake', ['key' => $key, 'max' => Brakes::MANAGER_NUDGES]));
            }
        }
    }

    /**
     * The limit of waiting items (spec Klaus 8.5): a round that gives a bot an item while the bot already waits with
     * `manager_max_waiting` items of the project not yet begun (assigned, open, on a state of the category `backlog` or
     * `unstarted`; the item itself not counted) is refused with 409 `manager_max_waiting`, and the item stays in the
     * backlog until the next round. People, other tokens and an assignment to a person pass. It locks the row of the bot
     * before it counts (after the item: nothing locks a person or bot before an item), so two assignments of a round to
     * the same bot at once wait for each other and the second one counts the first.
     *
     * @throws Problem
     */
    public static function limit(Actor $actor, string $projectId, ?string $assigneeId, ?string $itemId = null): void
    {
        if ($assigneeId === null || ! RunTokenGuard::isRound($actor) || ! app(BotIds::class)->isBot($assigneeId)) {
            return;
        }

        User::query()->whereKey($assigneeId)->lockForUpdate()->first();
        $max = AgentProjectSettings::of($projectId)->manager_max_waiting;
        $waiting = WorkItem::query()->where('project_id', $projectId)->where('assignee_id', $assigneeId)
            ->when($itemId !== null, fn (Builder $other) => $other->whereKeyNot($itemId))
            ->whereNull('closed_at')->whereNull('archived_at')
            ->whereHas('state', fn (Builder $state) => $state->whereIn('category', [StateCategory::Backlog->value, StateCategory::Unstarted->value]))
            ->count();
        if ($waiting >= $max) {
            throw Problem::conflict('manager_max_waiting', [], __('problem.detail.manager_max_waiting', [
                'name' => User::query()->whereKey($assigneeId)->value('name'), 'count' => $waiting, 'max' => $max,
            ]));
        }
    }
}
