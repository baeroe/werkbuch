<?php

use App\Models\Workflow;
use Illuminate\Support\Facades\DB;

$migration = fn () => require database_path('migrations/2026_12_04_000200_separate_blocked_from_review.php');

it('drops the step blocked where it lies on the state of review and leaves every other workflow (WEBU-112)', function () use ($migration) {
    $shared = Workflow::factory()->create();
    $own = Workflow::factory()->create();
    $none = Workflow::factory()->create();
    DB::table('workflows')->where('id', $shared->id)->update(['agent_states' => json_encode(['working' => 'a', 'review' => 'b', 'blocked' => 'b'])]);
    DB::table('workflows')->where('id', $own->id)->update(['agent_states' => json_encode(['working' => 'a', 'review' => 'b', 'blocked' => 'c'])]);
    DB::table('workflows')->where('id', $none->id)->update(['agent_states' => null]);

    $migration()->up();

    expect($shared->refresh()->agentStates())->toMatchArray(['review' => 'b', 'blocked' => null])
        ->and($own->refresh()->agentStates())->toMatchArray(['review' => 'b', 'blocked' => 'c'])
        ->and($none->refresh()->agent_states)->toBeNull();

    expect(fn () => $migration()->down())->toThrow(RuntimeException::class, 'has no way back');
    expect($shared->refresh()->agentStates())->toMatchArray(['blocked' => null]);
});
