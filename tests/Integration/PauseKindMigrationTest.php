<?php

use App\Models\AgentThread;
use App\Models\User;
use App\Models\WorkItem;

/*
 * The migration 2026_12_19_000100_add_pause_kind_to_agent_threads, rolled back and run again on the migrations of the
 * test (FreshMigrations): a strand held for a person before the update whose item is with the responsible person of the
 * bot becomes `person`, so it stays in „Zu tun“; every other strand keeps no kind; each held for a person gets its
 * `updated_at` as `paused_at` (WEBU-248).
 */

const PAUSE_KIND_MIGRATION = 'database/migrations/2026_12_19_000100_add_pause_kind_to_agent_threads.php';

it('gives the strands held for the responsible person the kind person', function () {
    $mara = User::factory()->create();
    $kira = User::factory()->bot($mara)->create();
    $held = fn (string $assignee, array $thread = []) => AgentThread::factory()->create([
        'bot_id' => $kira->id, 'work_item_id' => WorkItem::factory()->create(['assignee_id' => $assignee])->id,
        'status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person', ...$thread,
    ]);
    $this->artisan('migrate:rollback', ['--path' => PAUSE_KIND_MIGRATION])->assertSuccessful();

    $returned = $held($mara->id);
    $others = [
        $held($kira->id), // stopped: the item stays with the agent
        $held(User::factory()->create()->id), // given to someone else
        $held($mara->id, ['pause_reason' => 'guard']),
        $held($mara->id, ['status' => AgentThread::OPEN, 'pause_reason' => null]),
    ];
    $this->artisan('migrate')->assertSuccessful();

    expect($returned->fresh()->only(['pause_kind', 'paused_at']))->toEqual(['pause_kind' => 'person', 'paused_at' => $returned->updated_at])
        ->and(array_map(fn (AgentThread $thread) => $thread->fresh()->pause_kind, $others))->toBe([null, null, null, null])
        // the moment of every strand held for a person, the kind or not; other strands keep none
        ->and(array_map(fn (AgentThread $thread) => $thread->fresh()->paused_at !== null, $others))->toBe([true, true, false, false]);
});
