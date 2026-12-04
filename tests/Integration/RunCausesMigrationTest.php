<?php

use App\Domain\Agents\RunType;
use App\Models\AgentRun;
use App\Models\AgentThread;
use App\Models\Project;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AgentWorld;

/*
 * The migration 2026_12_04_000400_add_causes_and_light_to_agent_runs, rolled back and run again on the migrations of
 * the test (DatabaseMigrations, K4): every old run gets the cause of its kind and reviews and comments run light
 * (spec Agenten 11, WEBU-115).
 */

const RUN_CAUSES_MIGRATION = 'database/migrations/2026_12_04_000400_add_causes_and_light_to_agent_runs.php';

it('gives every old run the cause of its kind and makes reviews and comments light', function () {
    $project = Project::factory()->create();
    $agent = AgentWorld::agent([$project]);
    $thread = AgentThread::factory()->create(['bot_id' => $agent->id, 'project_id' => $project->id, 'pr_number' => 41]);
    $run = fn (RunType $type, array $attributes = []) => AgentWorld::run($agent, $project, $type, $attributes)->id;
    $runs = [
        'task' => $run(RunType::Task),
        'correction' => $run(RunType::Correction, ['thread_id' => $thread->id, 'head_sha' => 'abc1234', 'context' => ['source' => 'review', 'findings' => 'x']]),
        'old_correction' => $run(RunType::Correction),
        'conflict' => $run(RunType::Conflict, ['thread_id' => $thread->id, 'head_sha' => 'def5678']),
        'comment' => $run(RunType::Comment, ['context' => ['comment_id' => '01kzcomment']]),
        'review' => $run(RunType::Review, ['head_sha' => 'abc1234']),
    ];

    $this->artisan('migrate:rollback', ['--path' => RUN_CAUSES_MIGRATION])->assertSuccessful();
    expect(Schema::hasColumns('agent_runs', ['causes']))->toBeFalse()->and(Schema::hasColumn('agent_runs', 'light'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    $read = fn (string $id) => [json_decode((string) DB::table('agent_runs')->where('id', $id)->value('causes'), true), (bool) DB::table('agent_runs')->where('id', $id)->value('light')];

    expect($read($runs['task']))->toBe([[['kind' => 'assigned']], false])
        ->and(AgentRun::query()->find($runs['correction'])?->causes)->toEqual([['kind' => 'pull_request', 'reason' => 'review', 'pr_number' => 41, 'head_sha' => 'abc1234']])
        ->and(AgentRun::query()->find($runs['old_correction'])?->causes)->toEqual([['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => null, 'head_sha' => null]])
        ->and(AgentRun::query()->find($runs['conflict'])?->causes)->toEqual([['kind' => 'pull_request', 'reason' => 'conflict', 'pr_number' => 41, 'head_sha' => 'def5678']])
        ->and($read($runs['comment']))->toBe([[['kind' => 'comment', 'comment_ids' => ['01kzcomment']]], true])
        ->and($read($runs['review']))->toBe([[], true])
        ->and(DB::selectOne("select is_nullable from information_schema.columns where table_schema = database() and table_name = 'agent_runs' and column_name = 'causes'")->is_nullable)->toBe('NO');
});
