<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The agent leads an epic (spec Agenten 8, 11, WEBU-121): werkbuch no longer starts its children.
// - An open epic strand on its own branch (`per_child`) whose epic is with its bot gets `wake_epic`: the first sweep
//   after the update wakes its agent once with `epic`, when no child is at work. `epic_waiting` (the note at the epic
//   that it waits) goes.
// - An epic strand by rule A (one strand and one PR for every child) ends: what of it waits is canceled, a run that works
//   ends as it is, the PR stays on GitHub; a person gives the epic again. The way back restores neither.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->boolean('wake_epic')->default(false)->after('parent_thread_id');
            $table->dropColumn('epic_waiting');
        });

        $epics = DB::table('work_items')->join('work_item_types', 'work_item_types.id', '=', 'work_items.type_id')->where('work_item_types.is_epic', true)->select('work_items.id');

        DB::table('agent_threads')->where('per_child', true)->where('status', 'open')->whereNull('ready_requested_at')
            ->whereExists(fn ($epic) => $epic->selectRaw('1')->from('work_items')->whereColumn('work_items.id', 'agent_threads.work_item_id')->whereColumn('work_items.assignee_id', 'agent_threads.bot_id'))
            ->update(['wake_epic' => true]);

        $ruleA = DB::table('agent_threads')->where('per_child', false)->whereIn('status', ['open', 'paused'])->whereIn('work_item_id', $epics)->pluck('id');
        DB::table('agent_runs')->whereIn('thread_id', $ruleA)->whereIn('status', ['queued', 'waiting'])
            ->update(['status' => 'canceled', 'finished_at' => now(), 'updated_at' => now()]);
        DB::table('agent_threads')->whereIn('id', $ruleA)->update(['status' => 'closed', 'pause_reason' => null, 'pending_causes' => null, 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->string('epic_waiting', 64)->nullable()->after('parent_thread_id');
            $table->dropColumn('wake_epic');
        });
    }
};
