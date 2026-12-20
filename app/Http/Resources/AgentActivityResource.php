<?php

namespace App\Http\Resources;

use App\Actions\Agents\ListAgentActivity;
use App\Models\AgentRun;
use App\Models\WorkItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a bot does right now as ListAgentActivity built it (WEBU-249), for the dashboard only (no API): the bot, its
 * runs on a runner with their item in short, how many wait, and the strands whose PR waits for the CI or the merge;
 * for the manager its round or the next one and what rounds did today (WEBU-261), else `manager` null.
 *
 * @phpstan-import-type BotActivity from ListAgentActivity
 */
final class AgentActivityResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var BotActivity $activity */
        $activity = $this->resource;
        $manager = $activity['manager'];
        $item = fn (?WorkItem $item) => $item === null ? null : ['id' => $item->id, 'key' => $item->key, 'title' => $item->title];

        return [
            'bot' => ['id' => $activity['bot']->id, 'name' => $activity['bot']->name],
            'running' => array_map(fn (AgentRun $run) => ['run' => (new AgentRunResource($run))->resolve($request), 'item' => $item($run->workItem)], $activity['running']),
            'waiting' => $activity['waiting'],
            'strands' => array_map(fn (array $strand) => ['item' => $item($strand['item']), 'pr_number' => $strand['pr_number'], 'waits' => $strand['waits']], $activity['strands']),
            'manager' => $manager === null ? null : [
                'round' => $manager['round'] === null ? null : (new AgentRunResource($manager['round']))->resolve($request),
                'next_at' => $manager['next_at']?->toJSON(),
                'nudges' => $manager['nudges'],
                'nudged' => array_map($item, $manager['nudged']),
                'created' => array_map($item, $manager['created']),
                'assigned' => array_map($item, $manager['assigned']),
            ],
        ];
    }
}
