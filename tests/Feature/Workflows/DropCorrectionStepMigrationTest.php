<?php

use App\Models\Workflow;
use Illuminate\Support\Facades\DB;

$migration = fn () => require database_path('migrations/2026_12_04_000700_drop_correction_step_from_workflows.php');

it('drops the step correction from every workflow and keeps the others complete (WEBU-126)', function () use ($migration) {
    $old = Workflow::factory()->create();
    $none = Workflow::factory()->create();
    DB::table('workflows')->where('id', $old->id)->update(['agent_states' => json_encode(['working' => 'a', 'review' => 'b', 'correction' => 'c', 'merged' => 'd', 'ready' => 'e'])]);
    DB::table('workflows')->where('id', $none->id)->update(['agent_states' => null]);

    $migration()->up();

    expect(json_decode((string) DB::table('workflows')->where('id', $old->id)->value('agent_states'), true))
        ->toBe(['working' => 'a', 'review' => 'b', 'merged' => 'd', 'ready' => 'e'])
        ->and($old->refresh()->agentStepsComplete())->toBeTrue()
        ->and($none->refresh()->agent_states)->toBeNull();

    expect(fn () => $migration()->down())->toThrow(RuntimeException::class, 'has no way back');
    expect($old->refresh()->agentStates())->not->toHaveKey('correction');
});
