<?php

namespace App\Actions\Agents;

use App\Models\AgentRun;
use App\Support\Actor;
use App\Support\AgentFlow;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A runner took a run (spec Agenten 7.1): werkbuch moves no state, the agent sets it itself. Only a child of an epic
 * nobody has is given to the bot first (it takes the child itself, as the agent: that sets off nothing, until Agenten 8).
 */
final class HandleRunStarted
{
    use AsAction;

    public function handle(Actor $actor, AgentRun $run): void
    {
        $item = $run->workItem;
        $thread = $run->thread;
        if ($run->light || $item === null || $thread === null || $item->assignee_id !== null || ($thread->work_item_id === $item->id && $thread->parent_thread_id === null)) {
            return;
        }

        DB::transaction(fn () => AgentFlow::assign($run->bot, $item, $run->bot_id), 3);
    }
}
