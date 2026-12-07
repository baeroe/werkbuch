<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\Skill;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The skills of a project (WEBU-167, spec Skills 6), for its admins: every active skill and every one switched on in the
 * project, by name, each with `enabled` (switched on here), without the text.
 */
final class ListProjectSkills
{
    use AsAction;

    /**
     * @return Collection<int, Skill>
     *
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Project|string $project): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'manageAgentSettings', $project);

        $here = fn (Builder $query) => $query->where('projects.id', $project->id);

        return Skill::query()
            ->withExists(['projects as enabled' => $here])
            ->where(fn (Builder $query) => $query->where('active', true)->orWhereHas('projects', $here))
            ->orderBy('name')
            ->get();
    }
}
