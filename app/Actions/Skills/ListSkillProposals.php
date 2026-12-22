<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Exceptions\Problem;
use App\Models\Organization;
use App\Models\SkillProposal;
use App\Support\Actor;
use App\Support\ListFilter;
use App\Support\ListQuery;
use App\Support\ListResult;
use App\Support\ListSpec;
use App\Support\PageArgs;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The proposals of agents (WEBU-168, org admins), newest first, without their text; `filter[status]=open` the ones
 * waiting. The token of any run lists them only by name, skill and status (WEBU-310), so it proposes nothing twice:
 * description, reason and decision are approved by nobody either (spec Skills 2, anti-goal).
 */
final class ListSkillProposals
{
    use AsAction;

    /** The columns of a listed proposal: everything but the text. */
    private const COLUMNS = ['id', 'skill_id', 'name', 'description', 'reason', 'status', 'agent_run_id', 'work_item_id', 'project_id', 'proposed_by', 'decided_by', 'decided_at', 'decision_reason', 'created_at', 'updated_at'];

    /** The rules of the list (A386). */
    public static function spec(): ListSpec
    {
        return new ListSpec(
            filters: [ListFilter::exact('status', 'skill_proposals.status', SkillProposal::STATUSES)],
            sorts: ['created_at' => 'skill_proposals.id'],
            default: ['-created_at'],
        );
    }

    /**
     * @param  array<array-key, mixed>  $input  `filter[status]`, `sort`, `cursor`, `per_page`
     * @return ListResult<SkillProposal>
     *
     * @throws Problem 403
     * @throws ValidationException
     */
    public function handle(Actor $actor, array $input): ListResult
    {
        $namesOnly = RunTokenGuard::isRunToken($actor);
        if (! $namesOnly) {
            Authorize::check($actor, 'manageSkills', Organization::class);
        }

        $proposals = SkillProposal::query()->select(array_map(fn (string $column) => "skill_proposals.{$column}", self::COLUMNS));
        [$query, $signature] = ListQuery::apply($proposals, $input, self::spec());

        $result = ListResult::of($query, PageArgs::from($input), $signature);
        foreach ($result->page->items() as $proposal) {
            $proposal->names_only = $namesOnly;
        }

        return $result;
    }
}
