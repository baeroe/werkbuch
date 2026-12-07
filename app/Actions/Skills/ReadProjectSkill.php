<?php

namespace App\Actions\Skills;

use App\Access\Authorize;
use App\Access\RunTokenGuard;
use App\Exceptions\Problem;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\Skill;
use App\Support\Actor;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * The valid text of a skill switched on in a project (WEBU-167, spec Skills 4 and 7): whoever sees the project reads it
 * while it is active and switched on there, an agent through the token of its run (work and review) only in the project
 * of its run. Anything else is 404, as if there were no such skill.
 */
final class ReadProjectSkill
{
    use AsAction;

    /**
     * @throws Problem 403, 404
     */
    public function handle(Actor $actor, Project|string $project, Skill $skill): Skill
    {
        $project = is_string($project) ? (Project::findByReference($project) ?? throw Problem::notFound()) : $project;
        Authorize::check($actor, 'viewSkills', $project);

        $ofRun = RunTokenGuard::isRunToken($actor) ? AgentRun::query()->whereKey($actor->token?->agent_run_id)->value('project_id') : $project->id;
        if ($ofRun !== $project->id || ! Skill::ofRunsIn($project->id)->whereKey($skill->id)->exists()) {
            throw Problem::notFound();
        }
        $skill->with_body = true;

        return $skill;
    }
}
