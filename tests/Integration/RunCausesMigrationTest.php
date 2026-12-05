<?php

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
    // the kinds of before WEBU-116, written past the model: the later migration to `work` stays done
    $run = function (string $type, array $attributes = []) use ($agent, $project): string {
        $id = AgentWorld::run($agent, $project, $type, $attributes)->id;
        DB::table('agent_runs')->where('id', $id)->update(['type' => $type]);

        return $id;
    };
    $runs = [
        'task' => $run('task'),
        'correction' => $run('correction', ['thread_id' => $thread->id, 'head_sha' => 'abc1234', 'context' => ['source' => 'review', 'findings' => 'x']]),
        'old_correction' => $run('correction'),
        'conflict' => $run('conflict', ['thread_id' => $thread->id, 'head_sha' => 'def5678']),
        'comment' => $run('comment', ['context' => ['comment_id' => '01kzcomment']]),
        'review' => $run('review', ['head_sha' => 'abc1234']),
    ];

    $this->artisan('migrate:rollback', ['--path' => RUN_CAUSES_MIGRATION])->assertSuccessful();
    expect(Schema::hasColumns('agent_runs', ['causes']))->toBeFalse()->and(Schema::hasColumn('agent_runs', 'light'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    $read = fn (string $id) => [json_decode((string) DB::table('agent_runs')->where('id', $id)->value('causes'), true), (bool) DB::table('agent_runs')->where('id', $id)->value('light')];

    expect($read($runs['task']))->toBe([[['kind' => 'assigned']], false])
        ->and($read($runs['correction'])[0])->toEqual([['kind' => 'pull_request', 'reason' => 'review', 'pr_number' => 41, 'head_sha' => 'abc1234']])
        ->and($read($runs['old_correction'])[0])->toEqual([['kind' => 'pull_request', 'reason' => 'ci', 'pr_number' => null, 'head_sha' => null]])
        ->and($read($runs['conflict'])[0])->toEqual([['kind' => 'pull_request', 'reason' => 'conflict', 'pr_number' => 41, 'head_sha' => 'def5678']])
        ->and($read($runs['comment']))->toBe([[['kind' => 'comment', 'comment_ids' => ['01kzcomment']]], true])
        ->and($read($runs['review']))->toBe([[], true])
        ->and(DB::selectOne("select is_nullable from information_schema.columns where table_schema = database() and table_name = 'agent_runs' and column_name = 'causes'")->is_nullable)->toBe('NO');
});
