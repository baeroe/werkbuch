<?php

namespace App\Actions\Questions;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Question;
use App\Models\WorkItem;
use App\Support\Actor;
use App\Support\ListQuery;
use App\Support\ListResult;
use App\Support\ListSpec;
use App\Support\PageArgs;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The questions of a work item (`GET /api/v1/work-items/{item}/questions`, WEBU-244), open, answered and withdrawn,
 * oldest first, a page at a time, for everybody who sees the item.
 */
final class ListQuestions
{
    use AsAction;

    /** A fixed list (A386, K12): no filter, sort or include. */
    public static function spec(): ListSpec
    {
        return ListSpec::fixed();
    }

    /**
     * @param  array<array-key, mixed>  $query  `cursor`, `per_page`
     * @return ListResult<Question>
     *
     * @throws Problem 404 when the account does not see the item
     * @throws ValidationException at `cursor` or `per_page`
     */
    public function handle(Actor $actor, WorkItem $item, array $query): ListResult
    {
        Authorize::check($actor, 'view', $item);
        $args = PageArgs::from($query);

        $questions = Question::query()
            // the stamp as the database has it for the cursor: the cast would lose the microseconds (Carbon as text)
            ->select('questions.*')->addSelect('questions.created_at as created_cursor')
            ->where('work_item_id', $item->id)
            ->orderBy('created_cursor')->orderBy('id');

        [$questions, $signature] = ListQuery::apply($questions, $query, self::spec());
        $result = ListResult::of($questions, $args, $signature);
        GetQuestion::loaded(new Collection($result->page->items()), $actor->user);

        return $result;
    }
}
