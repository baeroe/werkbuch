<?php

use App\Domain\Agents\RunStatus;
use App\Domain\Agents\RunType;
use App\Models\AgentConfig;
use App\Models\AgentProjectSettings;
use App\Models\AgentRule;
use App\Models\AgentRun;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AgentWorld;

/*
 * The migration 2026_12_04_000500_merge_run_types_into_work, run again on the migrations of the test (DatabaseMigrations,
 * K4) over data of before: runs of `task`, `correction`, `conflict` and `comment` become `work`, own rules are kept, the
 * models and efforts keep `task` as `work` and `review` (spec Agenten 6.1, 6.5, 11; WEBU-116).
 */

const RUN_TYPES_MIGRATION = 'database/migrations/2026_12_04_000500_merge_run_types_into_work.php';

it('turns old runs, own rules, models and efforts into work and review, and takes the result of a run that ran on', function () {
    $project = Project::factory()->create();
    $agent = AgentWorld::agent([$project]);
    [$runner, $token] = AgentWorld::runner();
    $admin = User::factory()->admin()->create();
    $old = function (string $type, array $attributes = []) use ($agent, $project): string {
        $id = AgentWorld::run($agent, $project, $type, $attributes)->id;
        DB::table('agent_runs')->where('id', $id)->update(['type' => $type]);

        return $id;
    };
    $running = $old('task', ['status' => RunStatus::Running, 'runner_id' => $runner->id, 'started_at' => now(), 'lease_expires_at' => now()->addMinute(), 'thread_id' => null]);
    $waiting = $old('correction', ['thread_id' => null]);
    $answer = $old('comment');
    $review = $old('review');
    foreach (['task' => 'My task.', 'conflict' => 'My conflicts.', 'comment' => 'My answers.', 'review' => 'My review.'] as $type => $body) {
        DB::table('agent_rules')->insert(['id' => strtolower((string) Str::ulid()), 'type' => $type, 'body' => $body, 'updated_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('agent_configs')->where('bot_id', $agent->id)->update([
        'models' => json_encode(['task' => 'opus', 'correction' => 'haiku', 'review' => 'sonnet']), 'efforts' => json_encode(['comment' => 'low']),
    ]);
    $settings = AgentProjectSettings::factory()->create(['project_id' => $project->id]);
    DB::table('agent_project_settings')->where('id', $settings->id)->update(['models' => json_encode(['conflict' => 'claude:haiku']), 'efforts' => null]);

    $this->artisan('migrate:rollback', ['--path' => RUN_TYPES_MIGRATION])->assertSuccessful();
    $this->artisan('migrate')->assertSuccessful();

    expect(DB::table('agent_runs')->whereIn('id', [$running, $waiting, $answer])->pluck('type')->unique()->all())->toBe(['work'])
        ->and(AgentRun::query()->findOrFail($review)->type)->toBe(RunType::Review)
        ->and(AgentRun::query()->findOrFail($waiting)->only(['status', 'light']))->toBe(['status' => RunStatus::Queued, 'light' => false])
        ->and(AgentWorld::step(AgentRun::query()->findOrFail($waiting)))->toBe('correction')
        ->and(AgentRule::query()->orderBy('type')->pluck('body', 'type')->all())->toBe([
            'review' => 'My review.',
            'work' => "My task.\n\n## Resolving conflicts\n\nMy conflicts.\n\n## Answering a question\n\nMy answers.",
        ])
        ->and(AgentRule::query()->where('type', 'work')->value('updated_by'))->toBe($admin->id)
        ->and(AgentConfig::query()->where('bot_id', $agent->id)->sole()->only(['models', 'efforts']))->toBe(['models' => ['work' => 'opus', 'review' => 'sonnet'], 'efforts' => []])
        ->and(AgentProjectSettings::query()->findOrFail($settings->id)->only(['models', 'efforts']))->toBe(['models' => [], 'efforts' => null]);

    // the run that ran on ends: an `outcome` of a runner of before is passed over, never a 422 (spec Agenten 11)
    $this->postJson("/api/runner/runs/{$running}/result", ['attempt' => 1, 'status' => 'succeeded', 'outcome' => 'no_code', 'text' => 'Outcome: no_code'], AgentWorld::headers($token))->assertOk();
    expect(AgentRun::query()->findOrFail($running)->only(['status', 'result']))->toBe(['status' => RunStatus::Succeeded, 'result' => ['text' => 'Outcome: no_code']]);
});

it('leaves the rules alone when nobody changed one of the merged kinds, and gives the new standard under own texts of the others', function () {
    $admin = User::factory()->admin()->create();
    $this->artisan('migrate:rollback', ['--path' => RUN_TYPES_MIGRATION])->assertSuccessful();
    $this->artisan('migrate')->assertSuccessful();
    expect(AgentRule::query()->count())->toBe(0);

    DB::table('organization')->update(['locale' => 'de']);
    DB::table('agent_rules')->insert(['id' => strtolower((string) Str::ulid()), 'type' => 'correction', 'body' => 'Meine Befunde.', 'updated_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('migrate:rollback', ['--path' => RUN_TYPES_MIGRATION])->assertSuccessful();
    $this->artisan('migrate')->assertSuccessful();

    expect(AgentRule::query()->sole()->body)->toBe(trim((string) file_get_contents(resource_path('agents/rules/de/work.md')))."\n\n## Befunde abarbeiten\n\nMeine Befunde.");
});
