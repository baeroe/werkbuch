<?php

use App\Models\AgentThread;
use Illuminate\Support\Facades\DB;

/*
 * The migration 2026_12_04_000800_turn_pending_findings_into_pending_causes, run again on the migrations of the test
 * (DatabaseMigrations, K4) over data of before: the findings of CI or a review that waited at a strand become one
 * cause `pull_request` of `pending_causes` (spec Agenten 4.2, 11; WEBU-120).
 */

const PENDING_CAUSES_MIGRATION = 'database/migrations/2026_12_04_000800_turn_pending_findings_into_pending_causes.php';

it('turns the findings that waited at a strand into a cause that waits', function () {
    $waits = AgentThread::factory()->create(['pr_number' => 12]);
    $calm = AgentThread::factory()->create();

    $this->artisan('migrate:rollback', ['--path' => PENDING_CAUSES_MIGRATION])->assertSuccessful();
    DB::table('agent_threads')->where('id', $waits->id)->update(['pending_findings' => json_encode(['source' => 'review', 'head' => 'abc', 'text' => 'Important: no test.'])]);
    $this->artisan('migrate')->assertSuccessful();

    expect($waits->fresh()->pending_causes)->toBe([[
        'cause' => ['kind' => 'pull_request', 'reason' => 'review', 'pr_number' => 12, 'head_sha' => 'abc'],
        'context' => ['head_sha' => 'abc', 'source' => 'review', 'findings' => 'Important: no test.'],
        'by' => 'werkbuch',
    ]])->and($calm->fresh()->pending_causes)->toBeNull();
});
