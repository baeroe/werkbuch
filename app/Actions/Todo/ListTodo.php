<?php

namespace App\Actions\Todo;

use App\Access\Visibility;
use App\Actions\Agents\PauseThread;
use App\Actions\Questions\GetQuestion;
use App\Domain\Agents\Pause;
use App\Models\AgentConfig;
use App\Models\AgentThread;
use App\Models\Comment;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ReaderNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * „Zu tun“ of the reader (WEBU-248, spec Zu tun 7.1, 7.4): where a person holds things up right now, derived, never
 * stored. Two kinds: `question`, an open question to them; `returned`, an open item assigned to them whose strand an
 * agent gave back (PauseThread with `person`, not one a person stopped or took over), the reason the last comment of
 * that bot at the item; with a manager none, its rounds take them first (spec Klaus 8.3). A strand waiting for an answer (`question`, WEBU-246) is not returned: its question stands
 * here itself. Only items in projects the reader sees and that are not archived. Questions first, then the
 * returned items, each oldest first. A bot has none.
 *
 * @phpstan-type TodoEntry array{kind: 'question'|'returned', item: WorkItem, question: ?Question, reason: ?Comment, since: ?Carbon}
 */
final class ListTodo
{
    use AsAction;

    /**
     * @return list<TodoEntry>
     */
    public function handle(Actor $actor): array
    {
        $user = $actor->user;
        if (! $user->isPerson()) {
            return [];
        }

        $projects = Project::query()->whereKey(Visibility::projectIds($user))->whereNull('archived_at')->select('id');

        return [...self::questions($user, $projects), ...(AgentConfig::manager() === null ? self::returned($user, $projects) : [])];
    }

    /**
     * @param  Builder<Project>  $projects
     * @return list<TodoEntry>
     */
    private static function questions(User $user, Builder $projects): array
    {
        $questions = Question::query()->openFor($user)->with('workItem.project')
            ->whereIn('work_item_id', WorkItem::query()->select('id')->whereIn('project_id', $projects))->get();
        GetQuestion::loaded($questions, $user);

        $entries = [];
        foreach ($questions as $question) {
            $entries[] = ['kind' => 'question', 'item' => $question->workItem, 'question' => $question, 'reason' => null, 'since' => $question->created_at];
        }

        return $entries;
    }

    /**
     * @param  Builder<Project>  $projects
     * @return list<TodoEntry>
     */
    private static function returned(User $user, Builder $projects): array
    {
        $threads = AgentThread::query()->where('status', AgentThread::PAUSED)->where('pause_reason', PauseThread::REASON)
            ->where('pause_kind', Pause::Person->value)
            ->whereIn('work_item_id', WorkItem::query()->select('id')->where('assignee_id', $user->id)
                ->whereNull('closed_at')->whereNull('archived_at')->whereIn('project_id', $projects))
            ->orderBy('paused_at')->orderBy('id')->get()
            ->unique('work_item_id'); // the oldest held strand of an item, if two bots hold one

        $items = WorkItem::query()->with('project')->findMany($threads->pluck('work_item_id'));
        $comments = Comment::query()->whereIn('work_item_id', $items->modelKeys())->whereIn('author_id', $threads->pluck('bot_id')->unique())
            ->orderByDesc('created_at')->orderByDesc('id')->get();

        $entries = [];
        foreach ($threads as $thread) {
            $reason = $comments->first(fn (Comment $comment) => $comment->work_item_id === $thread->work_item_id && $comment->author_id === $thread->bot_id);
            $entries[] = ['kind' => 'returned', 'item' => $items->firstOrFail('id', $thread->work_item_id), 'question' => null, 'reason' => $reason, 'since' => $thread->paused_at];
        }

        $reasons = array_filter(array_column($entries, 'reason'));
        $names = ReaderNames::of(array_map(fn (Comment $comment) => $comment->body, $reasons), $user);
        foreach ($reasons as $reason) {
            $reason->rich_names = $names;
        }

        return $entries;
    }
}
