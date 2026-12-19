<?php

namespace App\Http\Resources;

use App\Actions\Todo\ListTodo;
use App\RichText\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One entry of „Zu tun“ as ListTodo built it (WEBU-248): its kind, the item in short with its project, for a question the
 * question as QuestionResource gives it (situation, form of the answer, ID), for a returned item the reason as Markdown
 * and as stored Tiptap JSON (`reason_json`, the dashboard renders it, WEBU-249; the last comment of the agent, `null` without one), and since when it waits. It asks the database nothing (K5).
 *
 * @phpstan-import-type TodoEntry from ListTodo
 */
final class TodoEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TodoEntry $entry */
        $entry = $this->resource;
        $item = $entry['item'];
        $reason = $entry['reason'];

        return [
            'kind' => $entry['kind'],
            'item' => ['id' => $item->id, 'key' => $item->key, 'title' => $item->title],
            'project' => ['id' => $item->project->id, 'identifier' => $item->project->identifier, 'name' => $item->project->name],
            'question' => $entry['question'] === null ? null : new QuestionResource($entry['question']),
            'reason' => $reason === null ? null : Document::fromJson($reason->body)->toMarkdown($reason->rich_names),
            'reason_json' => $reason?->body,
            'since' => $entry['since']?->toJSON(),
        ];
    }
}
