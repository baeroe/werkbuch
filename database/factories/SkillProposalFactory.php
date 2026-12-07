<?php

namespace Database\Factories;

use App\Models\AgentRun;
use App\Models\SkillProposal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An open proposal of a new skill from a run of the kind work: item, project and proposer are those of the run.
 *
 * @extends Factory<SkillProposal>
 */
class SkillProposalFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $run = fn (array $attributes): AgentRun => AgentRun::query()->findOrFail((string) $attributes['agent_run_id']);

        return [
            'skill_id' => null,
            'name' => 'deploy-check-'.fake()->unique()->numberBetween(1, 999_999),
            'description' => 'Before a pull request changes the deployment.',
            'body' => "1. Read `docs/en/deploy.md`.\n2. Run the smoke test.",
            'reason' => 'I checked the deployment by hand twice.',
            'status' => SkillProposal::OPEN,
            'agent_run_id' => AgentRun::factory(),
            'work_item_id' => fn (array $attributes) => $run($attributes)->work_item_id,
            'project_id' => fn (array $attributes) => $run($attributes)->project_id,
            'proposed_by' => fn (array $attributes) => $run($attributes)->bot_id,
        ];
    }
}
