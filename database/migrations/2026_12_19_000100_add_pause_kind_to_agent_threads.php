<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// How and since when PauseThread held a strand for a person (WEBU-248, App\Domain\Agents\Pause): „Zu tun“ shows only
// `person` as returned, oldest first by `paused_at` (`updated_at` moves with a push to the PR of a held strand). The
// strands held before carry no kind; those whose item is with the responsible person of the bot become `person`, as
// PauseThread with `person` leaves them, so no returned item drops out of „Zu tun“ with the update; their `updated_at`
// is the best guess of the moment.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->string('pause_kind', 16)->nullable()->after('pause_reason');
            $table->timestamp('paused_at')->nullable()->after('pause_kind');
        });

        DB::table('agent_threads')->where('status', 'paused')->where('pause_reason', 'needs_person')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('work_items')->join('users', 'users.id', '=', 'agent_threads.bot_id')
                ->whereColumn('work_items.id', 'agent_threads.work_item_id')->whereColumn('work_items.assignee_id', 'users.owner_id'))
            ->update(['pause_kind' => 'person']);
        DB::table('agent_threads')->where('status', 'paused')->where('pause_reason', 'needs_person')->update(['paused_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('agent_threads', function (Blueprint $table) {
            $table->dropColumn(['pause_kind', 'paused_at']);
        });
    }
};
