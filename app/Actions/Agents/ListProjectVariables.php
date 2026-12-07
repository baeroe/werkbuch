<?php

namespace App\Actions\Agents;

use App\Access\Authorize;
use App\Exceptions\Problem;
use App\Models\Project;
use App\Models\ProjectVariable;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Collection;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The variables of a project by name (WEBU-176, spec Projekt-Variablen 4): whoever sees the project, never through the
 * token of a run (`viewVariables`). Read as the models: who shows them names the variable, never its value.
 */
final class ListProjectVariables
{
    use AsAction;

    /**
     * @return Collection<int, ProjectVariable>
     *
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Project|string $project): Collection
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'viewVariables', $project);

        return ProjectVariable::query()->where('project_id', $project->id)->orderBy('name')->get();
    }
}
