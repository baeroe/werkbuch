<?php

namespace App\Actions\Agents;

use App\Access\Visibility;
use App\Domain\Agents\RunStatus;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * What the agents do right now, per bot (WEBU-249, spec Zu tun 7.2), for the block „Agenten“ of the dashboard: the runs
 * on a runner (with their item), how many wait for one, and the strands that wait without a run: for an answer to a
 * question of the agent (AwaitAnswer, its PR if it has one), or with their PR on the step `review` with the bot
 * (AgentFlow::onReview), for the merge once the head has a review without findings, else for the CI. A strand werkbuch
 * gave back to a person is not here: it stands in „Zu tun“. Only what the reader sees (the projects of Visibility); bots
 * in name order, a bot without any of it is left out.
 *
 * @phpstan-type Strand array{item: WorkItem, pr_number: ?int, waits: 'answer'|'ci'|'merge'}
 * @phpstan-type BotActivity array{bot: User, running: list<AgentRun>, waiting: int, strands: list<Strand>}
 */
final class ListAgentActivity
{
    use AsAction;

    private const ACTIVE = [RunStatus::Queued->value, RunStatus::Waiting->value, RunStatus::Running->value, RunStatus::Canceling->value];

    /**
     * @return list<BotActivity>
     */
    public function handle(Actor $actor): array
    {
        $runs = AgentRun::query()->visibleTo($actor->user)->whereIn('status', self::ACTIVE)->with(['runner', 'workItem'])
            ->orderBy('started_at')->orderBy('id')->get();

        $threads = AgentThread::query()
            ->where(fn ($query) => $query->where(fn ($open) => $open->where('status', AgentThread::OPEN)->whereNotNull('pr_number'))
                ->orWhere(fn ($asks) => $asks->where('status', AgentThread::PAUSED)->where('pause_reason', AwaitAnswer::REASON)))
            ->whereIn('project_id', Visibility::projectIds($actor->user))
            ->whereNotIn('id', AgentRun::query()->select('thread_id')->whereNotNull('thread_id')->whereIn('status', self::ACTIVE))
            ->orderBy('id')->get();
        $items = WorkItem::query()->with('project.workflow')->whereNull('archived_at')->findMany($threads->pluck('work_item_id')->filter())->keyBy('id');

        $strands = [];
        foreach ($threads as $thread) {
            $item = $items->get((string) $thread->work_item_id);
            if ($item !== null && $thread->status === AgentThread::PAUSED) {
                $strands[$thread->bot_id][] = ['item' => $item, 'pr_number' => $thread->pr_number, 'waits' => 'answer'];
            } elseif ($item !== null && AgentFlow::onReview($thread, $item)) {
                $merge = $thread->review_sha === $thread->head_sha && $thread->review_verdict === 'approve';
                $strands[$thread->bot_id][] = ['item' => $item, 'pr_number' => (int) $thread->pr_number, 'waits' => $merge ? 'merge' : 'ci'];
            }
        }

        $ids = $runs->pluck('bot_id')->merge(array_keys($strands))->unique();
        $activity = [];
        foreach (User::query()->whereKey($ids)->orderBy('name')->orderBy('id')->get() as $bot) {
            $own = $runs->where('bot_id', $bot->id);
            $activity[] = [
                'bot' => $bot,
                'running' => array_values($own->filter(fn (AgentRun $run) => $run->status->busy())->all()),
                'waiting' => $own->filter(fn (AgentRun $run) => $run->status->pending())->count(),
                'strands' => $strands[$bot->id] ?? [],
            ];
        }

        return $activity;
    }
}
