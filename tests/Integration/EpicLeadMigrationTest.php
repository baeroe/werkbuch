<?php

use App\Domain\Agents\RunStatus;
use App\Models\AgentThread;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AgentWorld;

/*
 * The migration 2026_12_04_000900_let_agents_lead_epics, run again on the migrations of the test (DatabaseMigrations,
 * K4) over data of before (spec Agenten 11, WEBU-121): an open epic strand on its own branch stays open, an epic strand
 * by rule A ends and what of it waits is canceled. The migration after it takes the mark of the sweep away again (WEBU-182).
 */

const EPIC_LEAD_MIGRATIONS = ['database/migrations/2026_12_04_000900_let_agents_lead_epics.php', 'database/migrations/2026_12_09_000100_drop_wake_epic_from_agent_threads.php'];

it('keeps the epic strands of the agents open and ends the ones by rule A', function () {
    $kira = AgentWorld::agent();
    $mara = User::factory()->create();
    $epic = fn (?User $to) => WorkItem::factory()->epic()->create(['assignee_id' => $to?->id]);
    $strand = fn (WorkItem $at, array $more = []) => AgentThread::factory()->create(['bot_id' => $kira->id, 'project_id' => $at->project_id, 'work_item_id' => $at->id, ...$more]);

    $led = $strand($epic($kira), ['per_child' => true]);
    $ready = $strand($epic($kira), ['per_child' => true, 'ready_requested_at' => now()]);
    $person = $strand($epic($mara), ['per_child' => true]);
    $ruleA = $strand($ruleEpic = $epic($kira), ['per_child' => false]);
    $child = WorkItem::factory()->childOf($ruleEpic)->create(['project_id' => $ruleEpic->project_id]);
    $waits = AgentWorld::run($kira, $child, attributes: ['thread_id' => $ruleA->id, 'status' => RunStatus::Queued]);
    $works = AgentWorld::run($kira, $child, attributes: ['thread_id' => $ruleA->id, 'status' => RunStatus::Running]);
    $held = $strand($epic($kira), ['per_child' => false, 'status' => AgentThread::PAUSED, 'pause_reason' => 'needs_person']);
    $item = $strand(WorkItem::factory()->create(['assignee_id' => $kira->id]));

    $this->artisan('migrate:rollback', ['--path' => EPIC_LEAD_MIGRATIONS])->assertSuccessful();
    expect(Schema::hasColumn('agent_threads', 'epic_waiting'))->toBeTrue();
    $this->artisan('migrate')->assertSuccessful();

    expect(collect([$led, $ready, $person, $item])->map(fn (AgentThread $thread) => $thread->fresh()->status)->unique()->all())->toBe([AgentThread::OPEN])
        ->and([$ruleA->fresh()->status, $held->fresh()->only(['status', 'pause_reason'])])->toBe([AgentThread::CLOSED, ['status' => AgentThread::CLOSED, 'pause_reason' => null]])
        ->and([$waits->fresh()->status, $works->fresh()->status])->toBe([RunStatus::Canceled, RunStatus::Running])
        ->and(Schema::hasColumn('agent_threads', 'epic_waiting'))->toBeFalse();
});
