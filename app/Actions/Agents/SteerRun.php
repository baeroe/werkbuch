<?php

namespace App\Actions\Agents;

use App\Access\Permission;
use App\Access\Visibility;
use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Models\AgentRun;
use App\Models\Comment;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\AgentFlow;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A new comment of a person at an item whose code run (`task`, `correction`, `conflict`) is running steers that run
 * (WEBU-95, A808): the comment is handed to the run once (`steer_run_id`), the heartbeat brings it to the runner, which
 * writes it into the session of the CLI and confirms it with its next heartbeat (RecordHeartbeat). A comment the run
 * ended without confirming becomes a correction (HandleRunResult). Only an author who may edit items of the project
 * steers (A603); light runs are never steered. With `$bot` only a run of that bot (a mention of the bot of the strand).
 * Answers the run, null when nothing runs that could be steered.
 */
final class SteerRun
{
    use AsAction;

    public function handle(Actor $actor, WorkItem $item, Comment $comment, ?User $bot = null): ?AgentRun
    {
        if (! Visibility::can($comment->author, Permission::ItemEdit, $item->project)) {
            return null;
        }

        return DB::transaction(function () use ($item, $comment, $bot): ?AgentRun {
            $run = AgentRun::query()->lockForUpdate()->where('work_item_id', $item->id)->where('status', RunStatus::Running->value)
                ->whereIn('type', array_map(fn (RunType $type) => $type->value, AgentFlow::CODE))
                ->when($bot !== null, fn ($query) => $query->where('bot_id', $bot?->id))
                ->orderByDesc('id')->first();
            if ($run === null) {
                return null;
            }

            // once for each comment; the mark only (the comment keeps its own stamps)
            Comment::query()->whereKey($comment->id)->whereNull('steer_run_id')->toBase()->update(['steer_run_id' => $run->id]);

            return $run;
        }, 3);
    }
}
