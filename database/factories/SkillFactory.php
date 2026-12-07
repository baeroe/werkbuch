<?php

namespace Database\Factories;

use App\Models\Skill;
use App\Models\SkillVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An active skill of a fictive release check with its first version, created by a new org admin. No events.
 *
 * @extends Factory<Skill>
 */
class SkillFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'release-check-'.fake()->unique()->numberBetween(1, 999_999),
            'description' => 'Before a pull request touches the release notes.',
            'body' => "1. Read `docs/en/upgrading.md`.\n2. Name the version in both languages.",
            'active' => true,
            'version' => 1,
            'created_by' => User::factory()->admin(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Skill $skill) => SkillVersion::query()->create([
            'skill_id' => $skill->id, 'version' => $skill->version, 'description' => $skill->description, 'body' => $skill->body,
            'author_id' => $skill->created_by, 'created_at' => $skill->updated_at,
        ]));
    }
}
