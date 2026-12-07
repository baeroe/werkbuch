<?php

use App\Models\AgentRun;
use App\Models\AgentThread;

$migration = fn () => require database_path('migrations/2026_12_04_000600_fold_pause_reasons_into_needs_person.php');

it('folds the old pause reasons into needs_person, the strands stay paused and nothing starts (WEBU-125)', function () use ($migration) {
    $old = collect(['brake', 'no_change', 'reassigned', 'canceled'])->map(fn (string $reason) => AgentThread::factory()->create(['status' => AgentThread::PAUSED, 'pause_reason' => $reason]));
    $kept = collect(['guard', 'github', 'needs_person'])->map(fn (string $reason) => AgentThread::factory()->create(['status' => AgentThread::PAUSED, 'pause_reason' => $reason]));
    $open = AgentThread::factory()->create(['status' => AgentThread::OPEN, 'pause_reason' => null]);

    $migration()->up();

    expect($old->map(fn (AgentThread $thread) => $thread->fresh()->only(['status', 'pause_reason']))->unique()->values()->all())
        ->toBe([['status' => 'paused', 'pause_reason' => 'needs_person']])
        ->and($kept->map(fn (AgentThread $thread) => $thread->fresh()->pause_reason)->all())->toBe(['guard', 'github', 'needs_person'])
        ->and($open->fresh()->only(['status', 'pause_reason']))->toBe(['status' => 'open', 'pause_reason' => null])
        ->and(AgentRun::query()->count())->toBe(0);

    expect(fn () => $migration()->down())->toThrow(RuntimeException::class, 'has no way back');
    expect($old->first()->fresh()->pause_reason)->toBe('needs_person');
});
